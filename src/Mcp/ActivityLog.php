<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Doctrine\DBAL\Connection;

/** Protokoll unter System > Claude-Protokoll. Enthält keine Inhalte, nur Eintrag, Feldnamen und Ergebnis. */
final class ActivityLog
{
    public const DAYS = 180;

    public function __construct(private readonly Connection $db)
    {
    }

    public function add(int $user, string $client, string $tool, array $args, string $status, string $reason = ''): void
    {
        $this->db->insert('tl_claude_mcp_log', [
            'tstamp' => time(),
            'username' => mb_substr((string) $this->db->fetchOne('SELECT username FROM tl_user WHERE id=?', [$user]), 0, 255),
            'client' => mb_substr(Config::CLIENTS[$client]['name'] ?? (Config::TEST_CLIENT === $client ? 'Testschlüssel' : $client), 0, 64),
            // Auch abgelehnte Aufrufe landen hier, Name und Angaben sind also beliebig
            'tool' => 1 === preg_match('/^[a-z_]{1,64}$/D', $tool) ? $tool : 'unbekannt',
            'target' => $this->encode($this->target($args), 255),
            'status' => $status,
            'details' => $this->encode($reason ?: $this->details($args), 2000),
        ]);
    }

    public function purge(): void
    {
        $this->db->executeStatement('DELETE FROM tl_claude_mcp_log WHERE tstamp<?', [time() - self::DAYS * 86400]);
    }

    /** Wie Contaos Input: Das Backend gibt Spalten in Listen unverändert aus und verlässt sich auf kodierte Werte. */
    private function encode(string $text, int $length): string
    {
        return mb_substr(str_replace(['{{', '}}'], ['&#123;&#123;', '&#125;&#125;'], htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE)), 0, $length);
    }

    private function target(array $args): string
    {
        $text = static fn (mixed $v): string => \is_scalar($v) ? (string) $v : '';

        return match (true) {
            isset($args['type'], $args['id']) => $text($args['type']).' '.$text($args['id']),
            isset($args['type']) => $text($args['type']).' in '.$text($args['parent_id'] ?? 0),
            isset($args['path']) => $text($args['path']),
            isset($args['folder']) => $text($args['folder']),
            isset($args['trash_id']) => 'tl_undo '.$text($args['trash_id']),
            isset($args['paths']) && \is_array($args['paths']) => implode(', ', array_map($text, $args['paths'])),
            isset($args['changes']) && \is_array($args['changes']) => implode(', ', array_map(fn ($c) => \is_array($c) ? $this->target($c) : '', $args['changes'])),
            default => '',
        };
    }

    private function details(array $args): string
    {
        if (isset($args['changes']) && \is_array($args['changes'])) {
            return implode("\n", array_map(fn ($c) => \is_array($c) ? $this->target($c).': '.(\is_string($c['action'] ?? null) ? $c['action'] : '').' '.$this->details($c) : '', $args['changes']));
        }

        $names = array_keys(array_merge(\is_array($args['fields'] ?? null) ? $args['fields'] : [], \is_array($args['texts'] ?? null) ? $args['texts'] : []));

        return implode(', ', $names).(\is_bool($args['published'] ?? null) ? ($args['published'] ? 'sichtbar' : 'nicht sichtbar') : '');
    }
}
