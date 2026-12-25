<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Controller;

use AndiMb\ContaoClaudeMcpBundle\Mcp\Config;
use AndiMb\ContaoClaudeMcpBundle\Mcp\ContentService;
use AndiMb\ContaoClaudeMcpBundle\Mcp\Throttle;
use AndiMb\ContaoClaudeMcpBundle\Mcp\ToolError;
use AndiMb\ContaoClaudeMcpBundle\Mcp\TokenStore;
use Contao\BackendUser;
use Contao\CoreBundle\Csrf\ContaoCsrfTokenManager;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Anmeldung der Claude-Apps (OAuth 2.1, Authorization Code + PKCE S256).
 * Die Zustimmungsseite liegt unter /contao und damit hinter der normalen Contao-Anmeldung.
 */
final class ClaudeOAuthController
{
    public function __construct(
        private readonly Config $config,
        private readonly TokenStore $tokens,
        private readonly Throttle $throttle,
        private readonly ContentService $content,
        private readonly Security $security,
        private readonly ContaoCsrfTokenManager $csrf,
        #[Autowire('%contao.csrf_token_name%')]
        private readonly string $csrfName,
        private readonly LoggerInterface $contaoAccessLogger,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%contao_claude_mcp.blocked_folders%')]
        private readonly array $blockedFolders,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/.well-known/oauth-protected-resource/claude-mcp', name: 'claude_mcp_resource', methods: ['GET'], priority: 100)]
    public function resourceMetadata(Request $request): JsonResponse
    {
        $this->assertAvailable($request);

        return new JsonResponse([
            'resource' => $this->config->resource(),
            'authorization_servers' => [$this->config->resource()],
            'scopes_supported' => [Config::READ, Config::WRITE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => $this->config->siteName(),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/.well-known/oauth-authorization-server/claude-mcp', name: 'claude_mcp_issuer', methods: ['GET'], priority: 100)]
    public function serverMetadata(Request $request): JsonResponse
    {
        $this->assertAvailable($request);

        return new JsonResponse([
            'issuer' => $this->config->resource(),
            'authorization_endpoint' => $this->config->baseUrl().$this->urls->generate('claude_mcp_authorize', [], UrlGeneratorInterface::ABSOLUTE_PATH),
            'token_endpoint' => $this->config->resource().'/token',
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => [Config::READ, Config::WRITE],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('%contao.backend.route_prefix%/claude-mcp/authorize', name: 'claude_mcp_authorize', defaults: ['_scope' => 'backend'], methods: ['GET', 'POST'], priority: 100)]
    public function authorize(Request $request): Response
    {
        $this->assertAvailable($request);
        $user = $this->requireAdmin();

        $q = $request->query;
        $client = $q->getString('client_id');
        $redirect = $q->getString('redirect_uri');

        // Vor dieser Prüfung wird nie weitergeleitet.
        if (!isset(Config::CLIENTS[$client]) || !Config::isAllowedRedirect($client, $redirect)) {
            return $this->page($this->t('denied.title'), '<p>'.$this->t('denied.text').'</p>', 400);
        }

        $state = $q->getString('state');
        $challenge = $q->getString('code_challenge');
        $error = match (true) {
            'code' !== $q->getString('response_type') => 'unsupported_response_type',
            'S256' !== $q->getString('code_challenge_method'), 1 !== preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge) => 'invalid_request',
            $q->has('resource') && rtrim($q->getString('resource'), '/') !== $this->config->resource() => 'invalid_target',
            default => null,
        };

        if ($error) {
            return $this->back($redirect, ['error' => $error, 'state' => $state]);
        }

        if ($this->config->require2fa && !$user->useTwoFactor) {
            return $this->page($this->t('2fa.title'), \sprintf('<p>%s</p><p><a class="btn" href="%s">%s</a></p><p>%s</p>',
                $this->t('2fa.text'), $this->e($this->urls->generate('contao_backend', ['do' => 'security'])), $this->t('2fa.button'), $this->t('2fa.after')), 403);
        }

        if (!$request->isMethod('POST')) {
            $local = str_starts_with($redirect, 'http://');
            $host = parse_url($redirect, PHP_URL_HOST);

            return $this->page($this->t('consent.title'), \sprintf(
                '<p>%s</p>
                <dl><dt>%s</dt><dd>%s</dd><dt>%s</dt><dd><strong>%s</strong></dd><dt>%s</dt><dd>%s</dd></dl>%s
                <form method="post"><input type="hidden" name="REQUEST_TOKEN" value="%s">
                <label><input type="radio" name="scope" value="write" checked> <span><strong>%s</strong><br>%s</span></label>
                <label><input type="radio" name="scope" value="read"> <span><strong>%s</strong></span></label>
                <p class="muted">%s</p>
                <button class="btn" name="decision" value="allow">%s</button> <button class="btn ghost" name="decision" value="deny">%s</button></form>',
                $this->t('consent.wants', ['%client%' => Config::CLIENTS[$client]['name'], '%site%' => $this->config->siteName()]),
                $this->t('consent.id'), $this->e($client), $this->t('consent.redirect'), $this->e((string) $host), $this->t('consent.user'), $this->e($user->username),
                '<p class="warn">'.$this->t($local ? 'consent.local' : 'consent.self').'</p>',
                $this->e($this->csrf->getDefaultTokenValue()),
                $this->t('scope.write'), $this->t('scope.write_help'), $this->t('scope.read'), $this->t('consent.never'), $this->t('consent.allow'), $this->t('consent.deny'),
            ), 200, $redirect);
        }

        $this->assertCsrf($request);

        if ('allow' !== $request->request->get('decision')) {
            return $this->back($redirect, ['error' => 'access_denied', 'state' => $state]);
        }

        $this->tokens->purge();
        $code = $this->tokens->issue('ac', time() + Config::CODE_TTL, [
            'user' => (int) $user->id,
            'client' => $client,
            'scope' => 'write' === $request->request->get('scope') ? Config::READ.' '.Config::WRITE : Config::READ,
            'data' => ['redirect' => $redirect, 'challenge' => $challenge, 'cred' => $this->config->credentials($user)],
        ]);
        $this->contaoAccessLogger->info(\sprintf('Claude-Zugang: "%s" hat %s verbunden', $user->username, Config::CLIENTS[$client]['name']));

        return $this->back($redirect, ['code' => $code, 'state' => $state]);
    }

    #[Route('/claude-mcp/token', name: 'claude_mcp_token', defaults: ['_token_check' => false], methods: ['POST'], priority: 100)]
    public function token(Request $request): JsonResponse
    {
        $this->assertAvailable($request);
        $response = $this->grant($request);

        // Nur Fehlversuche zählen, sonst könnten Fremde hinter demselben Proxy die Erneuerung blockieren
        if (!$response->isOk()) {
            $this->throttle->hit('token', (string) $request->getClientIp(), 60);
        }

        return $response;
    }

    private function grant(Request $request): JsonResponse
    {
        $p = $request->request;
        $client = $p->getString('client_id');

        if (!isset(Config::CLIENTS[$client])) {
            return $this->tokenError('invalid_client', 401);
        }

        if ($p->has('resource') && rtrim($p->getString('resource'), '/') !== $this->config->resource()) {
            return $this->tokenError('invalid_target');
        }

        return match ($p->getString('grant_type')) {
            'authorization_code' => $this->exchangeCode($request, $client),
            'refresh_token' => $this->refresh($request, $client),
            default => $this->tokenError('unsupported_grant_type'),
        };
    }

    #[Route('%contao.backend.route_prefix%/claude-mcp', name: 'claude_mcp_manage', defaults: ['_scope' => 'backend'], methods: ['GET', 'POST'], priority: 100)]
    public function manage(Request $request): Response
    {
        $user = $this->requireAdmin();

        if ($request->isMethod('POST')) {
            $this->assertCsrf($request);
            $action = $request->request->getString('action');

            match (true) {
                'off' === $action => $this->config->setEnabled(false),
                'on' === $action => $this->config->setEnabled(true),
                'all' === $action => $this->tokens->revokeAll(),
                1 === preg_match('/^[0-9a-f]{32}$/D', $action) => $this->tokens->revokeFamily($action),
                default => null,
            };
            $this->contaoAccessLogger->info(\sprintf('Claude-Zugang: "%s" Aktion "%s"', $user->username, $action));

            return new RedirectResponse($request->getPathInfo(), 303);
        }

        $rows = '';

        foreach ($this->tokens->connections() as $c) {
            $rows .= \sprintf('<li><strong>%s</strong><br>%s · %s<br><button class="btn ghost" name="action" value="%s">%s</button></li>',
                $this->e(Config::CLIENTS[$c['client']]['name'] ?? $c['client']), $this->t(str_contains($c['scope'], Config::WRITE) ? 'scope.write' : 'scope.read'),
                $this->t('manage.since', ['%date%' => date('Y-m-d H:i', (int) $c['started']), '%user%' => (string) $c['username'], '%renewed%' => date('Y-m-d H:i', (int) $c['renewed'])]),
                $this->e($c['family']), $this->t('manage.disconnect'));
        }

        $on = $this->config->isEnabled();
        $hint = $this->config->isOwnHost($request) ? '' : '<p class="warn">'.$this->t('manage.host').'</p>';

        foreach ($this->missingFolders() as $folder) {
            $hint .= '<p class="warn">'.$this->t('manage.folder', ['%folder%' => $folder]).'</p>';
        }

        return $this->page($this->t('menu'), \sprintf(
            '<p>%s: <strong>%s</strong></p>%s<p>%s:<br><code>%s</code></p><form method="post"><input type="hidden" name="REQUEST_TOKEN" value="%s"><ul>%s</ul>
            <p><button class="btn%s" name="action" value="%s">%s</button> <button class="btn ghost" name="action" value="all">%s</button></p></form><p><a href="%s">%s</a></p>',
            $this->t('manage.status'), $this->t($on ? 'manage.on' : 'manage.off'), $hint, $this->t('manage.address'), $this->e($this->config->resource()), $this->e($this->csrf->getDefaultTokenValue()),
            $rows ?: '<li>'.$this->t('manage.none').'</li>', $on ? ' danger' : '', $on ? 'off' : 'on', $this->t($on ? 'manage.turn_off' : 'manage.turn_on'), $this->t('manage.all'),
            $this->e($this->urls->generate('contao_backend')), $this->t('manage.back'),
        ));
    }

    private function exchangeCode(Request $request, string $client): JsonResponse
    {
        $p = $request->request;
        $code = $p->getString('code');

        if (!$found = $this->tokens->find('ac', $code)) {
            return $this->tokenError('invalid_grant');
        }

        return $this->tokens->locked($found['family'], function () use ($p, $code, $client): JsonResponse {
            if (!$row = $this->tokens->find('ac', $code)) {
                return $this->tokenError('invalid_grant');
            }

            // Ein zweites Einlösen deutet auf Diebstahl hin: alles aus dieser Anmeldung widerrufen.
            if (!$this->tokens->consume((int) $row['id'])) {
                $this->tokens->revokeFamily($row['family']);

                return $this->tokenError('invalid_grant');
            }

            $verifier = $p->getString('code_verifier');
            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

            if (
                $row['client'] !== $client
                || !hash_equals((string) $row['data']['redirect'], $p->getString('redirect_uri'))
                || 1 !== preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier)
                || !hash_equals((string) $row['data']['challenge'], $challenge)
            ) {
                return $this->tokenError('invalid_grant');
            }

            return $this->tokenResponse($row);
        });
    }

    private function refresh(Request $request, string $client): JsonResponse
    {
        $token = $request->request->getString('refresh_token');
        $found = $this->tokens->find('rt', $token);

        if (!$found || $found['client'] !== $client) {
            return $this->tokenError('invalid_grant');
        }

        return $this->tokens->locked($found['family'], function () use ($token): JsonResponse {
            if (!$row = $this->tokens->find('rt', $token)) {
                return $this->tokenError('invalid_grant');
            }

            try {
                $this->content->activeAdmin((int) $row['user'], (string) ($row['data']['cred'] ?? ''));
            } catch (ToolError) {
                $this->tokens->revokeFamily($row['family']);

                return $this->tokenError('invalid_grant');
            }

            // Jeder Erneuerungsschlüssel gilt einmal. 30 Sekunden Kulanz, falls die Antwort unterwegs verloren
            // ging; dabei wird das zuvor ausgegebene Paar ungültig, es gibt also nie zwei Inhaber.
            if (!$this->tokens->consume((int) $row['id'])) {
                if ((int) $row['used'] < time() - 30) {
                    $this->tokens->revokeFamily($row['family']);
                    $this->contaoAccessLogger->warning('Claude-Zugang: benutzter Erneuerungsschlüssel erneut vorgelegt, Verbindung getrennt');

                    return $this->tokenError('invalid_grant');
                }

                $this->tokens->revokeOthers($row['family'], (int) $row['id']);
            }

            return $this->tokenResponse($row);
        });
    }

    private function tokenResponse(array $row): JsonResponse
    {
        $pair = $this->tokens->issuePair([
            'family' => $row['family'], 'started' => (int) $row['started'], 'user' => (int) $row['user'],
            'client' => $row['client'], 'scope' => $row['scope'], 'data' => ['cred' => $row['data']['cred'] ?? ''],
        ]);

        return new JsonResponse($pair, 200, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    private function tokenError(string $error, int $status = 400): JsonResponse
    {
        return new JsonResponse(['error' => $error], $status, ['Cache-Control' => 'no-store']);
    }

    private function requireAdmin(): BackendUser
    {
        $user = $this->security->getUser();

        if (!$user instanceof BackendUser || !$user->isAdmin || !$this->security->isGranted('ROLE_ADMIN') || $this->security->isGranted('IS_IMPERSONATOR')) {
            throw new AccessDeniedHttpException('Nur für Administratoren.');
        }

        return $user;
    }

    private function assertCsrf(Request $request): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken($this->csrfName, $request->request->getString('REQUEST_TOKEN')))) {
            throw new AccessDeniedHttpException('Ungültiges Anfrage-Token. Bitte die Seite neu laden.');
        }
    }

    private function assertAvailable(Request $request): void
    {
        if (!$this->config->isEnabled() || !$this->config->isOwnHost($request)) {
            throw new NotFoundHttpException();
        }
    }

    private function back(string $redirect, array $params): RedirectResponse
    {
        $params['iss'] = $this->config->resource();

        return new RedirectResponse($redirect.'?'.http_build_query(array_filter($params, static fn ($v) => '' !== $v), '', '&', PHP_QUERY_RFC3986), 303, ['Cache-Control' => 'no-store']);
    }

    /** Gesperrte Ordner, die es nicht gibt: vermutlich ein Schreibfehler, der Schutz liefe ins Leere. */
    private function missingFolders(): array
    {
        return array_filter($this->blockedFolders, fn ($folder) => !is_dir($this->projectDir.'/'.$folder));
    }

    /** Übersetzter Text, fertig für HTML. */
    private function t(string $key, array $params = []): string
    {
        return $this->e($this->translator->trans($key, $params, 'ContaoClaudeMcp', $this->locale()));
    }

    private function locale(): string
    {
        $user = $this->security->getUser();

        return $user instanceof BackendUser && str_starts_with((string) $user->language, 'de') ? 'de' : 'en';
    }

    private function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE);
    }

    private function page(string $title, string $body, int $status = 200, string $formTarget = ''): Response
    {
        $origin = $formTarget ? ' '.preg_replace('~^(https?://[^/]+).*$~', '$1', $formTarget) : '';
        $css = 'body{font:17px/1.5 system-ui,sans-serif;background:#f3f5f2;color:#1d2a1f;margin:0;padding:24px}main{max-width:560px;margin:auto;background:#fff;border-radius:14px;padding:24px;overflow-wrap:anywhere}h1{font-size:1.4rem;margin-top:0}dt{font-size:.85rem;color:#566}dd{margin:0 0 10px}label{display:flex;gap:12px;padding:14px;border:1px solid #cdd6cd;border-radius:10px;margin:10px 0}ul{padding:0;list-style:none}li{padding:14px 0;border-top:1px solid #dde}.btn{display:inline-block;font:inherit;padding:12px 20px;border:1px solid #25603a;border-radius:10px;background:#25603a;color:#fff;text-decoration:none;cursor:pointer;margin:4px 0}.ghost{background:#fff;color:#25603a}.danger{background:#a3261d;border-color:#a3261d}.muted{color:#566;font-size:.9rem}.warn{background:#fff3d6;padding:12px;border-radius:10px}';

        return new Response(
            '<!DOCTYPE html><html lang="'.$this->locale().'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>'.$title.'</title><style>'.$css.'</style></head><body><main><h1>'.$title.'</h1>'.$body.'</main></body></html>',
            $status,
            [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-store',
                'X-Frame-Options' => 'DENY',
                'Referrer-Policy' => 'no-referrer',
                'Content-Security-Policy' => "default-src 'none'; style-src 'sha256-".base64_encode(hash('sha256', $css, true))."'; form-action 'self'".$origin."; frame-ancestors 'none'; base-uri 'none'",
            ],
        );
    }
}
