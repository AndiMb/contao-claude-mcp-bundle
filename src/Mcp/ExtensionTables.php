<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Contao\Controller;
use Contao\DataContainer;
use Contao\DC_Table;
use Contao\System;

/**
 * Tabellen anderer Erweiterungen, die der Betreiber unter „tables“ freigegeben hat. Aufbau, Reihenfolge und
 * Veröffentlichungsfeld ergeben sich aus der Felddefinition (DCA), der Typname ist der Tabellenname.
 */
final class ExtensionTables
{
    /** Nie lesen oder schreiben, egal in welcher Tabelle. */
    private const NEVER = ['id', 'pid', 'ptable', 'sorting', 'tstamp', 'protected', 'groups', 'guests', 'cuser', 'cgroup', 'chmod'];
    private const SECRETS = '/passwor[dt]|passwd|secret|token|api_?key|private_?key|credential|iban|(^|_)bic($|_)/i';

    /** @var array<string, array>|null */
    private static array|null $types = null;

    public static function types(): array
    {
        if (null !== self::$types) {
            return self::$types;
        }

        // Schon jetzt setzen, denn beim Laden der Felddefinitionen kann diese Methode erneut aufgerufen werden
        self::$types = [];
        $found = [];

        foreach (self::modules() as $table => $module) {
            if (Schema::isExtensionTable($table) && $type = self::describe($table, $module)) {
                $found[$table] = $type;
            }
        }

        // Kindtabellen brauchen eine erreichbare Elterntabelle, sonst wüsste niemand, wohin ein Eintrag gehört
        $core = array_flip(array_column(Schema::TYPES, 'table'));

        do {
            $before = \count($found);

            foreach ($found as $table => $type) {
                $parent = $type['ptable'];

                if (null !== $parent && !isset($found[$parent]) && !isset($core[$parent])) {
                    unset($found[$table]);
                }
            }
        } while (\count($found) !== $before);

        $names = array_column(array_map(static fn ($name, $def) => [$def['table'], $name], array_keys(Schema::TYPES), Schema::TYPES), 1, 0);

        foreach ($found as $table => $type) {
            $found[$table]['parents'] = $type['tree'] ? [$table] : (null === $type['ptable'] ? [] : [$names[$type['ptable']] ?? $type['ptable']]);
        }

        return self::$types = $found;
    }

    /** Typen, unter denen Inhaltselemente liegen können. */
    public static function withContent(): array
    {
        return array_keys(array_filter(self::types(), static fn ($type) => $type['content']));
    }

    /** Tabellen, die sich freigeben ließen, für den Hinweis im Backend. */
    public static function available(): array
    {
        return array_values(array_filter(array_keys(self::modules()), static fn ($table) => !Schema::isSystemTable($table) && !isset(self::types()[$table]) && null !== self::describe($table, '')));
    }

    public static function isBlocked(array|null $dca, string $field): bool
    {
        return !isset($dca['inputType'])
            || \in_array($field, self::NEVER, true)
            || 1 === preg_match(self::SECRETS, $field)
            || \in_array($dca['inputType'], Schema::BLOCKED_INPUTS, true)
            || isset($dca['input_field_callback'])
            || ($dca['eval']['encrypt'] ?? false)
            || ($dca['eval']['hideInput'] ?? false)
            || ($dca['eval']['doNotShow'] ?? false);
    }

    /** @return array<string, string> Tabelle => Backend-Modul */
    private static function modules(): array
    {
        $out = [];

        foreach ($GLOBALS['BE_MOD'] ?? [] as $group) {
            foreach ($group as $name => $module) {
                foreach (\is_array($module['tables'] ?? null) ? $module['tables'] : [] as $table) {
                    \is_string($table) && $out[$table] ??= (string) $name;
                }
            }
        }

        return $out;
    }

    private static function describe(string $table, string $module): array|null
    {
        try {
            System::loadLanguageFile($table);
            Controller::loadDataContainer($table);
        } catch (\Throwable) {
            return null;
        }

        $dca = $GLOBALS['TL_DCA'][$table] ?? [];
        $config = $dca['config'] ?? [];
        $fields = $dca['fields'] ?? [];
        $sorting = $dca['list']['sorting'] ?? [];

        // Andere Treiber (Dateien, mehrsprachige Tabellen) verhalten sich nicht wie DC_Table
        if (!$fields || DC_Table::class !== DataContainer::getDriverForTable($table) || ($config['dynamicPtable'] ?? false)) {
            return null;
        }

        $tree = DataContainer::MODE_TREE === ($sorting['mode'] ?? null) && !isset($config['ptable']);
        $closed = $config['closed'] ?? false;
        $can = [];
        ($closed || ($config['notCreatable'] ?? false)) || $can[] = 'create';
        ($closed || ($config['notCopyable'] ?? false) || ($config['notCreatable'] ?? false)) || $can[] = 'copy';
        ($config['notSortable'] ?? false) || $can[] = 'move';
        ($config['notDeletable'] ?? false) || $can[] = 'delete';
        $label = $GLOBALS['TL_LANG']['MOD'][$module] ?? $module;
        $sorted = isset($fields['sorting']) && ($tree || 'sorting' === strtok((string) ($sorting['fields'][0] ?? ''), ' '));

        return [
            'table' => $table, 'do' => $module, 'title' => self::title($dca), 'parents' => [], 'ptable' => $config['ptable'] ?? null, 'sorted' => $sorted,
            'live' => self::live($fields), 'can' => $sorted || isset($config['ptable']) ? $can : array_values(array_diff($can, ['move'])), 'readonly' => (bool) ($config['notEditable'] ?? false), 'tree' => $tree,
            'content' => \in_array('tl_content', (array) ($config['ctable'] ?? []), true), 'extension' => true,
            'label' => (\is_array($label) ? (string) ($label[0] ?? $module) : (string) $label).' ('.$table.')',
        ];
    }

    private static function title(array $dca): string
    {
        $fields = $dca['fields'];
        $candidates = [...(array) ($dca['list']['label']['fields'] ?? []), 'title', 'name', 'headline', 'question', 'subject', ...array_keys($fields)];

        foreach ($candidates as $field) {
            $field = strtok((string) $field, ':');

            if (!self::isBlocked($fields[$field] ?? null, $field) && 'text' === $fields[$field]['inputType']) {
                return $field;
            }
        }

        return 'id';
    }

    /** Veröffentlichungsfeld, mit „!“ wenn ein Haken den Eintrag ausblendet. */
    private static function live(array $fields): string|null
    {
        foreach (['published' => '', 'invisible' => '!', 'disable' => '!', 'disabled' => '!', 'hidden' => '!', 'active' => '', 'enabled' => ''] as $field => $prefix) {
            if ('checkbox' === ($fields[$field]['inputType'] ?? null) && !($fields[$field]['eval']['multiple'] ?? false)) {
                return $prefix.$field;
            }
        }

        foreach ($fields as $field => $dca) {
            if (($dca['toggle'] ?? false) || ($dca['reverseToggle'] ?? false)) {
                return (($dca['reverseToggle'] ?? false) ? '!' : '').$field;
            }
        }

        return null;
    }
}
