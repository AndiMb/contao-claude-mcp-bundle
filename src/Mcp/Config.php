<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Feste Einstellungen des MCP-Zugangs. Absichtlich in Dateien statt im Backend,
 * damit sie nicht über eine kompromittierte Sitzung gelockert werden können.
 */
final class Config
{
    public const PATH = '/claude-mcp';
    public const READ = 'site:read';
    public const WRITE = 'site:write';

    public const CODE_TTL = 60;
    public const ACCESS_TTL = 3600;
    public const REFRESH_TTL = 30 * 86400;
    public const CONNECTION_TTL = 180 * 86400;
    public const UPLOAD_TTL = 1800;

    /** Schlüssel ohne OAuth, nur mit test_keys: true. */
    public const TEST_CLIENT = 'test';
    public const TEST_TTL = 7 * 86400;

    /** Nur diese beiden von Anthropic veröffentlichten Clients dürfen sich verbinden. */
    public const CLIENTS = [
        'https://claude.ai/oauth/mcp-oauth-client-metadata' => [
            'name' => 'Claude (Web, Desktop, Mobile)',
            'redirect' => ['https://claude.ai/api/mcp/auth_callback'],
        ],
        'https://claude.ai/oauth/claude-code-client-metadata' => [
            'name' => 'Claude Code',
            'redirect' => ['http://localhost/callback', 'http://127.0.0.1/callback'],
        ],
    ];

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        #[Autowire('%kernel.secret%')]
        #[\SensitiveParameter]
        private readonly string $secret,
        #[Autowire('%contao_claude_mcp.base_url%')]
        private readonly string $fixedBaseUrl,
        #[Autowire('%contao_claude_mcp.require_two_factor%')]
        public readonly bool $require2fa,
        #[Autowire('%contao_claude_mcp.site_name%')]
        private readonly string $siteName,
        #[Autowire('%contao_claude_mcp.instructions%')]
        public readonly string $instructions,
        #[Autowire('%contao_claude_mcp.test_keys%')]
        public readonly bool $testKeys,
        private readonly RequestStack $requestStack,
        private readonly Connection $db,
    ) {
        if ('' === $secret) {
            throw new \RuntimeException('APP_SECRET ist leer. Ohne geheimen Schlüssel ist der Claude-Zugang nicht sicher.');
        }
    }

    /** Adresse der Website: fest eingestellt oder die, über die die laufende Anfrage kam. */
    public function baseUrl(): string
    {
        return rtrim($this->fixedBaseUrl, '/') ?: ($this->requestStack->getMainRequest()?->getSchemeAndHttpHost() ?? 'https://localhost');
    }

    public function siteName(): string
    {
        return $this->siteName ?: (string) parse_url($this->baseUrl(), PHP_URL_HOST);
    }

    /** Kanonische Adresse des MCP-Servers und zugleich Issuer der Anmeldung. */
    public function resource(): string
    {
        return $this->baseUrl().self::PATH;
    }

    /**
     * Fest eingestellt: nur diese Adresse. Sonst nur Domains aus den Startpunkten; ist dort keine eingetragen,
     * gilt jede, über die der Webserver diese Installation ausliefert. Unverschlüsselt ist nur der eigene Computer erlaubt.
     */
    public function isOwnHost(Request $request): bool
    {
        if ('' !== $this->fixedBaseUrl) {
            return $request->getHost() === parse_url($this->fixedBaseUrl, PHP_URL_HOST) && $request->getScheme() === parse_url($this->fixedBaseUrl, PHP_URL_SCHEME);
        }

        if (!$request->isSecure() && !\in_array($request->getHost(), ['localhost', '127.0.0.1'], true)) {
            return false;
        }

        $domains = $this->db->fetchFirstColumn("SELECT DISTINCT dns FROM tl_page WHERE pid=0 AND dns!=''");

        return !$domains || \in_array($request->getHost(), array_map(static fn ($d) => strtolower(explode(':', $d)[0]), $domains), true);
    }

    /** Not-Aus: Existiert var/claude-mcp.disabled, antwortet der MCP-Zugang nicht mehr. */
    public function isEnabled(): bool
    {
        return !is_file($this->switchFile());
    }

    public function setEnabled(bool $enabled): void
    {
        if ($enabled) {
            is_file($this->switchFile()) && unlink($this->switchFile());
        } elseif (false === file_put_contents($this->switchFile(), date(DATE_ATOM))) {
            throw new \RuntimeException('Not-Aus konnte nicht gespeichert werden.');
        }
    }

    public function sign(string $purpose, string $data): string
    {
        return hash_hmac('sha256', $purpose."\0".$data, 'claude-mcp|'.$this->secret);
    }

    /** Ändert sich, sobald Passwort oder zweiter Faktor geändert werden; trennt dann alle Verbindungen. */
    public function credentials(\Contao\BackendUser $user): string
    {
        return $this->sign('credentials', $user->id.'|'.$user->password.'|'.$user->useTwoFactor.'|'.bin2hex((string) $user->secret));
    }

    /** Exakter Vergleich; nur bei Loopback-Adressen wird der Port ignoriert (RFC 8252). */
    public static function isAllowedRedirect(string $client, string $uri): bool
    {
        $allowed = self::CLIENTS[$client]['redirect'] ?? [];

        if (\in_array($uri, $allowed, true)) {
            return true;
        }

        return 1 === preg_match('~^http://(localhost|127\.0\.0\.1):\d{1,5}/callback$~D', $uri, $m)
            && \in_array('http://'.$m[1].'/callback', $allowed, true);
    }

    private function switchFile(): string
    {
        return $this->projectDir.'/var/claude-mcp.disabled';
    }
}
