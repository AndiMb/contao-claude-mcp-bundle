<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Doctrine\DBAL\Connection;

/** Zufällige, undurchsichtige Schlüssel (256 Bit). In der Datenbank steht nur die Prüfsumme. */
final class TokenStore
{
    private const TABLE = 'tl_claude_mcp';

    public function __construct(private readonly Connection $db)
    {
    }

    public function issue(string $kind, int $expires, array $row): string
    {
        $token = 'cmcp_'.$kind.'_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $this->db->insert(self::TABLE, [
            'tstamp' => time(),
            'kind' => $kind,
            'hash' => hash('sha256', $token),
            'family' => $row['family'] ?? bin2hex(random_bytes(16)),
            'started' => $row['started'] ?? time(),
            'expires' => $expires,
            'user' => $row['user'],
            'client' => $row['client'] ?? '',
            'scope' => $row['scope'] ?? '',
            'data' => json_encode($row['data'] ?? [], JSON_THROW_ON_ERROR),
        ]);

        return $token;
    }

    public function find(string $kind, string $token): array|null
    {
        if (!str_starts_with($token, 'cmcp_'.$kind.'_') || \strlen($token) > 100) {
            return null;
        }

        $row = $this->db->fetchAssociative(
            'SELECT * FROM '.self::TABLE.' WHERE hash=? AND kind=? AND expires>?',
            [hash('sha256', $token), $kind, time()],
        );

        if (!$row) {
            return null;
        }

        $row['data'] = json_decode((string) $row['data'], true) ?: [];

        return $row;
    }

    /** Markiert einen Schlüssel als benutzt. Liefert nur beim ersten Mal true, auch bei gleichzeitigen Anfragen. */
    public function consume(int $id): bool
    {
        return 1 === (int) $this->db->executeStatement(
            'UPDATE '.self::TABLE.' SET used=? WHERE id=? AND used=0',
            [time(), $id],
        );
    }

    /** Erneuerbares Schlüsselpaar für eine Verbindung. */
    public function issuePair(array $row): array
    {
        $limit = (int) $row['started'] + Config::CONNECTION_TTL;
        $access = min(time() + Config::ACCESS_TTL, $limit);

        return [
            'access_token' => $this->issue('at', $access, $row),
            'token_type' => 'Bearer',
            'expires_in' => max(1, $access - time()),
            'refresh_token' => $this->issue('rt', min(time() + Config::REFRESH_TTL, $limit), $row),
            'scope' => $row['scope'],
        ];
    }

    /** Sperrt eine Verbindung bis zum Ende der Transaktion, damit gleichzeitige Anfragen nacheinander laufen. */
    public function locked(string $family, \Closure $fn): mixed
    {
        return $this->db->transactional(function () use ($family, $fn): mixed {
            $this->db->fetchAllAssociative('SELECT id FROM '.self::TABLE.' WHERE family=? FOR UPDATE', [$family]);

            return $fn();
        });
    }

    /**
     * Ersetzt das zuvor ausgegebene Paar. Dessen Erneuerungsschlüssel bleibt als längst benutzt stehen: Legt ihn
     * noch jemand vor, gibt es zwei Inhaber, und die Verbindung wird getrennt.
     */
    public function revokeOthers(string $family, int $keep): void
    {
        $this->db->executeStatement('UPDATE '.self::TABLE." SET used=1 WHERE family=? AND id!=? AND kind='rt'", [$family, $keep]);
        $this->db->executeStatement('DELETE FROM '.self::TABLE.' WHERE family=? AND id!=? AND kind!=\'rt\'', [$family, $keep]);
    }

    public function touch(int $id): void
    {
        $this->db->executeStatement('UPDATE '.self::TABLE.' SET used=? WHERE id=? AND used<?', [time(), $id, time() - 60]);
    }

    public function count(int $id, int $by): int
    {
        $this->db->executeStatement('UPDATE '.self::TABLE.' SET used=used+? WHERE id=?', [$by, $id]);

        return (int) $this->db->fetchOne('SELECT used FROM '.self::TABLE.' WHERE id=?', [$id]);
    }

    public function revokeFamily(string $family, int|null $user = null): void
    {
        $this->db->delete(self::TABLE, ['family' => $family] + (null === $user ? [] : ['user' => $user]));
    }

    public function revokeAll(): void
    {
        $this->db->executeStatement('DELETE FROM '.self::TABLE." WHERE kind!='cfg'");
    }

    public function purge(): void
    {
        $this->db->executeStatement('DELETE FROM '.self::TABLE.' WHERE expires<? AND kind!=\'cfg\'', [time()]);
    }

    /** Hinweise an Claude, die ein Administrator im Backend einträgt. */
    public function instructions(): string
    {
        return (string) $this->db->fetchOne('SELECT data FROM '.self::TABLE." WHERE kind='cfg' AND hash='instructions'");
    }

    public function setInstructions(string $text): void
    {
        $this->db->transactional(function () use ($text): void {
            $this->db->executeStatement('DELETE FROM '.self::TABLE." WHERE kind='cfg' AND hash='instructions'");
            $this->db->insert(self::TABLE, ['tstamp' => time(), 'kind' => 'cfg', 'hash' => 'instructions', 'data' => $text]);
        });
    }

    /** Sprache der Oberfläche: Deutsch oder Englisch. */
    public function locale(int $user): string
    {
        return str_starts_with((string) $this->db->fetchOne('SELECT language FROM tl_user WHERE id=?', [$user]), 'de') ? 'de' : 'en';
    }

    /** Aktive Verbindungen für die Übersichtsseite, auf Wunsch nur die eines Benutzers. */
    public function connections(int|null $user = null): array
    {
        return $this->db->fetchAllAssociative(
            "SELECT t.family, t.client, t.scope, t.started, MAX(t.tstamp) AS renewed, u.username
             FROM ".self::TABLE." t LEFT JOIN tl_user u ON u.id=t.user
             WHERE (t.kind='rt' OR t.kind='at' AND t.client='".Config::TEST_CLIENT."') AND t.expires>?".(null === $user ? '' : ' AND t.user='.$user)." GROUP BY t.family, t.client, t.scope, t.started, u.username ORDER BY t.started DESC",
            [time()],
        );
    }
}
