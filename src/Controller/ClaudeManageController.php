<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Controller;

use AndiMb\ContaoClaudeMcpBundle\Mcp\Access;
use AndiMb\ContaoClaudeMcpBundle\Mcp\Config;
use AndiMb\ContaoClaudeMcpBundle\Mcp\ExtensionTables;
use AndiMb\ContaoClaudeMcpBundle\Mcp\TokenStore;
use Contao\BackendUser;
use Contao\CoreBundle\Controller\AbstractBackendController;
use Contao\CoreBundle\Csrf\ContaoCsrfTokenManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Backend-Seite „Claude-Zugang“: eigene Verbindungen für alle Berechtigten, Schalter und Hinweise für Administratoren. */
#[Route('%contao.backend.route_prefix%/claude-mcp', name: 'claude_mcp_manage', defaults: ['_scope' => 'backend'], methods: ['GET', 'POST'], priority: 100)]
final class ClaudeManageController extends AbstractBackendController
{
    public const MAX_INSTRUCTIONS = 5000;

    public function __construct(
        private readonly Config $config,
        private readonly TokenStore $tokens,
        private readonly Access $access,
        private readonly ContaoCsrfTokenManager $csrf,
        #[Autowire('%contao.csrf_token_name%')]
        private readonly string $csrfName,
        private readonly LoggerInterface $contaoAccessLogger,
        #[Autowire('%contao_claude_mcp.blocked_folders%')]
        private readonly array $blockedFolders,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $user = $this->getUser();

        // Administratoren erreichen den Not-Aus auch dann, wenn sie selbst Claude nicht verbinden dürfen
        if (!$user instanceof BackendUser || $this->isGranted('IS_IMPERSONATOR') || (!$user->isAdmin && !$this->access->allows($user, 'connect'))) {
            throw new AccessDeniedHttpException('Der Claude-Zugang ist für diesen Benutzer nicht freigegeben.');
        }

        if ($request->isMethod('POST')) {
            return $this->act($request, $user);
        }

        return $this->page($request, $user);
    }

    private function page(Request $request, BackendUser $user, string|null $testKey = null): Response
    {
        $title = $this->translator->trans('menu', [], 'ContaoClaudeMcp');

        return $this->render('@ContaoClaudeMcp/manage.html.twig', [
            'title' => $title,
            'headline' => $title,
            'is_admin' => (bool) $user->isAdmin,
            'can_connect' => $this->access->allows($user, 'connect'),
            'needs_two_factor' => $this->config->require2fa && !$user->useTwoFactor,
            'enabled' => $this->config->isEnabled(),
            'host_ok' => $this->config->isOwnHost($request),
            'address' => $this->config->resource(),
            'missing_folders' => $user->isAdmin ? array_filter($this->blockedFolders, fn ($folder) => !is_dir($this->projectDir.'/'.$folder)) : [],
            'connections' => array_map(fn ($c) => ['client' => Config::CLIENTS[$c['client']]['name'] ?? $this->translator->trans('manage.test_key', [], 'ContaoClaudeMcp'), 'write' => str_contains($c['scope'], Config::WRITE)] + $c, $this->tokens->connections($user->isAdmin ? null : (int) $user->id)),
            'instructions' => $this->tokens->instructions(),
            'max_instructions' => self::MAX_INSTRUCTIONS,
            'tables' => $user->isAdmin ? ExtensionTables::available() : [],
            'test_keys' => $this->config->testKeys && $this->config->isEnabled() && $this->access->allows($user, 'connect') && (!$this->config->require2fa || $user->useTwoFactor),
            'can_write' => $this->access->allows($user, 'write'),
            'test_key' => $testKey,
            'request_token' => $this->csrf->getDefaultTokenValue(),
        ]);
    }

    private function act(Request $request, BackendUser $user): Response
    {
        if (!$this->csrf->isTokenValid(new CsrfToken($this->csrfName, $request->request->getString('REQUEST_TOKEN')))) {
            throw new AccessDeniedHttpException('Ungültiges Anfrage-Token. Bitte die Seite neu laden.');
        }

        $action = $request->request->getString('action');

        if ('testread' === $action || 'testwrite' === $action) {
            return $this->testKey($request, $user, 'testwrite' === $action);
        }

        // Eine einzelne Verbindung trennen: Benutzer nur die eigenen, Administratoren jede
        if (1 === preg_match('/^[0-9a-f]{32}$/D', $action)) {
            $this->tokens->revokeFamily($action, $user->isAdmin ? null : (int) $user->id);
        } elseif (!$user->isAdmin) {
            throw new AccessDeniedHttpException('Nur für Administratoren.');
        } else {
            match ($action) {
                'off' => $this->config->setEnabled(false),
                'on' => $this->config->setEnabled(true),
                'all' => $this->tokens->revokeAll(),
                'instructions' => $this->tokens->setInstructions(mb_substr(trim(str_replace("\r", '', $request->request->getString('instructions'))), 0, self::MAX_INSTRUCTIONS)),
                default => null,
            };
        }

        $this->contaoAccessLogger->info(\sprintf('Claude-Zugang: "%s" Aktion "%s"', $user->username, preg_replace('/[^a-z0-9]/', '', $action)));

        return new RedirectResponse($request->getPathInfo(), 303);
    }

    /** Befristeter Schlüssel für das eigene Konto. Er wird genau einmal angezeigt, gespeichert ist nur die Prüfsumme. */
    private function testKey(Request $request, BackendUser $user, bool $write): Response
    {
        if (!$this->config->testKeys || !$this->config->isEnabled() || !$this->access->allows($user, $write ? 'write' : 'connect') || ($this->config->require2fa && !$user->useTwoFactor)) {
            throw new AccessDeniedHttpException('Testschlüssel sind hier nicht erlaubt.');
        }

        $key = $this->tokens->issue('at', time() + Config::TEST_TTL, [
            'user' => (int) $user->id, 'client' => Config::TEST_CLIENT, 'scope' => $write ? Config::READ.' '.Config::WRITE : Config::READ, 'data' => ['cred' => $this->config->credentials($user)],
        ]);
        $this->contaoAccessLogger->info(\sprintf('Claude-Zugang: "%s" hat einen Testschlüssel erzeugt', $user->username));
        $response = $this->page($request, $user, $key);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
