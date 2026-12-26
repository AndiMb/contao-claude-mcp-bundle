<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Contao\BackendUser;
use Contao\CoreBundle\Security\Authentication\Token\TokenChecker;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/** Adresse eines neuen Gesprächs in Claude, die sagt, worum es gerade geht. Enthält nur Art und ID, keine Inhalte. */
final class ClaudeLink
{
    private const NEW_CHAT = 'https://claude.ai/new?q=';

    public function __construct(
        private readonly Config $config,
        private readonly Access $access,
        private readonly TokenStorageInterface $tokens,
        private readonly TokenChecker $tokenChecker,
        #[Autowire(service: 'contao.security.backend_user_provider')]
        private readonly UserProviderInterface $users,
        #[Autowire('%contao_claude_mcp.claude_button%')]
        private readonly bool $button,
    ) {
    }

    /** Administratoren immer, wegen des Not-Aus. */
    public function canManage(): bool
    {
        $user = $this->tokens->getToken()?->getUser();

        return $user instanceof BackendUser && ($user->isAdmin || $this->access->allows($user, 'connect'));
    }

    public function backend(Request $request): string|null
    {
        $user = $this->tokens->getToken()?->getUser();

        if (!$user instanceof BackendUser || !$this->isUsable($user)) {
            return null;
        }

        $query = $request->query;
        $table = $query->getString('table');
        $do = $query->getString('do');
        $type = null;

        // Ohne „table“ zeigt ein Modul seine erste Tabelle
        foreach (Schema::types() as $name => $def) {
            if ('' !== $table ? $def['table'] === $table : $def['do'] === $do && $this->isFirstTable($do, $def['table'])) {
                $type = $name;
                break;
            }
        }

        return $this->url($type && 'edit' === $query->getString('act') ? $type : null, $query->getInt('id'));
    }

    /** In der Frontend-Vorschau ist im Hintergrund auch der Backend-Benutzer angemeldet. */
    public function preview(int $page): string|null
    {
        if (!$username = $this->tokenChecker->getBackendUsername()) {
            return null;
        }

        try {
            $user = $this->users->loadUserByIdentifier($username);
        } catch (UserNotFoundException) {
            return null;
        }

        return $user instanceof BackendUser && $this->isUsable($user) ? $this->url('page', $page) : null;
    }

    private function isUsable(BackendUser $user): bool
    {
        return $this->button && $this->config->isEnabled() && $this->access->allows($user, 'connect');
    }

    private function url(string|null $type, int $id): string
    {
        $text = \sprintf('Nutze den Contao-Connector der Website %s.', $this->config->siteName());

        if ($type && $id > 0) {
            $text .= \sprintf(' Es geht um: %s (type %s, id %d).', Schema::type($type)['label'], $type, $id);
        }

        return self::NEW_CHAT.rawurlencode($text."\n\n");
    }

    private function isFirstTable(string $do, string $table): bool
    {
        foreach ($GLOBALS['BE_MOD'] ?? [] as $group) {
            if (isset($group[$do])) {
                return ($group[$do]['tables'][0] ?? null) === $table;
            }
        }

        return false;
    }
}
