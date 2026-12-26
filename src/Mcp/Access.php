<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Contao\BackendUser;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\ReadAction;
use Contao\CoreBundle\Security\DataContainer\UpdateAction;
use Contao\DataContainer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\TaggedIterator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Was der angemeldete Benutzer darf. Entschieden wird immer von Contaos eigenen Votern: Rechte aus Benutzer und
 * Benutzergruppe, Seiten- und Dateifreigaben, erlaubte Felder und Module. Schreiben prüft zusätzlich DC_Table selbst.
 */
final class Access
{
    public const RIGHTS = ['connect', 'write', 'publish', 'delete'];

    public function __construct(
        private readonly AccessDecisionManagerInterface $decisions,
        private readonly TokenStorageInterface $tokens,
        #[Autowire('%contao_claude_mcp.allow_admins%')]
        private readonly bool $allowAdmins,
        #[TaggedIterator('security.voter')]
        private readonly iterable $voters,
        private readonly RequestStack $requestStack,
    ) {
    }

    /** Eigenes Recht des Claude-Zugangs (Benutzer oder Benutzergruppe). Ohne „connect“ gilt auch kein anderes. */
    public function allows(BackendUser $user, string $right): bool
    {
        if ($user->isAdmin) {
            return $this->allowAdmins;
        }

        $token = new UsernamePasswordToken($user, 'contao_backend', $user->getRoles());

        return $this->decide($token, 'contao_user.claudemcp', 'connect') && $this->decide($token, 'contao_user.claudemcp', $right);
    }

    public function can(string $right): bool
    {
        $user = $this->tokens->getToken()?->getUser();

        return $user instanceof BackendUser && $this->allows($user, $right);
    }

    public function isAdmin(): bool
    {
        $user = $this->tokens->getToken()?->getUser();

        return $user instanceof BackendUser && $user->isAdmin;
    }

    public function read(string $table, array $row): bool
    {
        return $this->isAdmin() || $this->granted(ContaoCorePermissions::DC_PREFIX.$table, new ReadAction($table, $row));
    }

    /** Felddefinitionen der Tabelle müssen geladen sein. */
    public function update(string $table, array $row): bool
    {
        return $this->isAdmin() || $this->granted(ContaoCorePermissions::DC_PREFIX.$table, new UpdateAction($table, $row));
    }

    public function module(string $module): bool
    {
        return $this->isAdmin() || $this->granted(ContaoCorePermissions::USER_CAN_ACCESS_MODULE, $module);
    }

    /** Felddefinitionen der Tabelle müssen geladen sein. */
    public function field(string $table, string $field): bool
    {
        return $this->isAdmin() || !DataContainer::isFieldExcluded($table, $field) || $this->granted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, $table.'::'.$field);
    }

    public function path(string $path): bool
    {
        return $this->isAdmin() || $this->granted(ContaoCorePermissions::USER_CAN_ACCESS_PATH, $path);
    }

    /** Freigegeben oder auf dem Weg zu einer Freigabe, damit sich der Ordnerbaum öffnen lässt. */
    public function reaches(string $path): bool
    {
        if ($this->path($path)) {
            return true;
        }

        $user = $this->tokens->getToken()?->getUser();

        foreach ($user instanceof BackendUser ? (array) $user->filemounts : [] as $mount) {
            if (\is_string($mount) && str_starts_with($mount, $path.'/')) {
                return true;
            }
        }

        return false;
    }

    /** @param string $operation Eines der Dateirechte aus ContaoCorePermissions */
    public function file(string $operation, string ...$paths): void
    {
        if ($this->isAdmin()) {
            return;
        }

        if (!$this->module('files') || !$this->granted($operation)) {
            throw new ToolError('Dafür fehlt deinem Contao-Zugang das Recht in der Dateiverwaltung.');
        }

        foreach ($paths as $path) {
            if (!$this->path($path)) {
                throw new ToolError($path.' gehört nicht zu deinen Dateifreigaben in Contao.');
            }
        }
    }

    /** Contaos Voter merken sich den Seitenbaum für eine Anfrage. Nach dem Anlegen oder Verschieben kennen sie Neues sonst nicht. */
    public function refresh(): void
    {
        foreach ($this->voters as $voter) {
            if ($voter instanceof ResetInterface && str_starts_with($voter::class, 'Contao\\')) {
                $voter->reset();
            }
        }
    }

    /**
     * Führt etwas so aus, als wäre $request die Hauptanfrage. Contao lässt im Backend jedes Nein eines Voters gelten,
     * außerhalb genügt dagegen ein einziges Ja. Welche Regel gilt, entscheidet allein die Hauptanfrage, und unsere
     * Adresse gehört nicht zum Backend. Ohne diesen Tausch dürften Redakteure mehr als im Backend.
     */
    public function asMainRequest(Request $request, \Closure $fn): mixed
    {
        $outer = [];

        while ($previous = $this->requestStack->pop()) {
            $outer[] = $previous;
        }

        $this->requestStack->push($request);

        try {
            return $fn();
        } finally {
            while ($this->requestStack->pop()) {
                // eigene Anfrage entfernen
            }

            foreach (array_reverse($outer) as $previous) {
                $this->requestStack->push($previous);
            }
        }
    }

    private function granted(string $attribute, mixed $subject = null): bool
    {
        $token = $this->tokens->getToken();

        return $token && $this->decide($token, $attribute, $subject);
    }

    private function decide(TokenInterface $token, string $attribute, mixed $subject): bool
    {
        $main = $this->requestStack->getMainRequest();

        if ('backend' === $main?->attributes->get('_scope')) {
            return $this->decisions->decide($token, [$attribute], $subject);
        }

        $request = Request::create('/contao');
        $request->attributes->set('_scope', 'backend');
        $main?->hasSession() && $request->setSession($main->getSession());

        return $this->asMainRequest($request, fn () => $this->decisions->decide($token, [$attribute], $subject));
    }
}
