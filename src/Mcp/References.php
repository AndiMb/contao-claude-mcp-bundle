<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Doctrine\DBAL\Connection;

/** Sucht vor dem Löschen Stellen, die auf einen Eintrag verweisen: Insert-Tags, Weiterleitungen, eingebundene Elemente. */
final class References
{
    private const LIMIT = 20;

    private const TAGS = [
        'page' => ['link', 'link_open', 'link_url', 'link_title', 'link_name'],
        'article' => ['article', 'article_open', 'article_url', 'article_title', 'article_teaser', 'insert_article'],
        'content' => ['insert_content'],
        'news' => ['news', 'news_open', 'news_url', 'news_title', 'news_teaser'],
        'event' => ['event', 'event_open', 'event_url', 'event_title', 'event_teaser'],
        'faq' => ['faq', 'faq_open', 'faq_url', 'faq_title'],
        'form' => ['insert_form'],
        'module' => ['insert_module'],
    ];

    /** Felder mit genau einer ID. */
    private const COLUMNS = [
        'page' => ['jumpTo', 'rootPage', 'overviewPage'],
        'article' => ['articleId', 'articleAlias', 'article'],
        'content' => ['cteAlias'],
        'form' => ['form'],
        'module' => ['module', 'news_readerModule', 'cal_readerModule', 'faq_readerModule'],
    ];

    public function __construct(private readonly Connection $db)
    {
    }

    /** @return list<string> */
    public function to(string $type, array $row): array
    {
        $tags = self::TAGS[$type] ?? [];
        $columns = self::COLUMNS[$type] ?? [];

        if (!$tags && !$columns) {
            return [];
        }

        $id = (int) $row['id'];
        $names = array_filter([(string) $id, (string) ($row['alias'] ?? '')], static fn ($v) => '' !== $v);
        $pattern = $tags ? '/\{\{('.implode('|', $tags).')::('.implode('|', array_map(static fn ($n) => preg_quote($n, '/'), $names)).')(?=[}:|?])/i' : null;
        $out = [];

        foreach (Schema::types() as $other => $def) {
            $select = [];
            $params = [];
            $texts = [];

            foreach ($this->db->fetchAllAssociative('SELECT COLUMN_NAME AS c, DATA_TYPE AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$def['table']]) as $column) {
                $name = $this->db->quoteIdentifier($column['c']);

                if (\in_array($column['c'], $columns, true)) {
                    $select[] = "$name=?";
                    $params[] = $id;
                } elseif ($pattern && preg_match('/char|text|blob/', $column['t'])) {
                    $texts[] = $column['c'];

                    foreach ($names as $value) {
                        $select[] = "$name LIKE ?";
                        $params[] = '%{{%::'.addcslashes($value, '%_\\').'%';
                    }
                }
            }

            if (!$select) {
                continue;
            }

            foreach ($this->db->iterateAssociative("SELECT * FROM {$def['table']} WHERE ".implode(' OR ', $select), $params) as $hit) {
                // Der Eintrag selbst und was mit ihm gelöscht wird, zählt nicht
                if ($other === $type && (int) $hit['id'] === $id || (int) ($hit['pid'] ?? 0) === $id && \in_array($type, $def['parents'], true) && ('content' !== $other || $hit['ptable'] === Schema::type($type)['table'])) {
                    continue;
                }

                $direct = array_filter($columns, static fn ($c) => isset($hit[$c]) && (string) $hit[$c] === (string) $id);
                $inText = $pattern && array_filter($texts, static fn ($c) => 1 === preg_match($pattern, (string) $hit[$c]));

                if ($direct || $inText) {
                    $out[] = $def['label'].' '.$hit['id'];
                }

                if (\count($out) >= self::LIMIT) {
                    return [...$out, '…'];
                }
            }
        }

        return $out;
    }
}
