<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Contao\StringUtil;
use Contao\System;

/**
 * Elemente aus RockSolid Custom Elements (Art „rsce_…“). Ihre Felder stehen in einer Vorlage und liegen
 * gemeinsam als JSON in rsce_data. Beim Speichern schreibt die Erweiterung immer alle Felder neu,
 * deshalb schickt post() auch die unveränderten mit. Nur innerhalb einer Backend-Anfrage verwenden.
 */
final class ThemeElement
{
    private const VENDOR = 'MadeYourDay\RockSolidCustomElements\CustomElements';
    private const PLACES = ['tl_content' => 'content', 'tl_module' => 'module'];
    private const PREFIX = 'rsce_field_';

    public static function is(mixed $type): bool
    {
        return str_starts_with((string) $type, 'rsce_');
    }

    /** Die Erweiterung merkt sich Werte über einen Speichervorgang hinaus; ohne Neuanfang gerieten sie ins nächste Element. */
    public static function reset(): void
    {
        class_exists(self::VENDOR) && System::importStatic(self::VENDOR, null, true);
    }

    /** Felder laut Vorlage oder null, wenn es für diese Art hier keine gibt. */
    public static function fields(string $table, mixed $type): array|null
    {
        // Der Name wird Teil eines Dateipfads
        if (!isset(self::PLACES[$table]) || !\is_string($type) || !preg_match('/^rsce_[\w-]+$/D', $type) || !class_exists(self::VENDOR)) {
            return null;
        }

        System::loadLanguageFile('default');
        System::loadLanguageFile('tl_content');
        $config = (self::VENDOR)::getConfigByType($type);

        return $config && \in_array(self::PLACES[$table], $config['types'] ?? self::PLACES, true) ? self::normalize($config['fields']) : null;
    }

    private static function normalize(array $fields): array
    {
        $out = [];

        foreach ($fields as $name => $dca) {
            $input = \is_array($dca) ? $dca['inputType'] ?? '' : 'group';

            // Standardfelder sind gewöhnliche Spalten und laufen über die Positivliste
            if (\in_array($input, ['group', 'standardField'], true)) {
                continue;
            }

            $label = (self::VENDOR)::getLabelTranslated($dca['label'] ?? null);
            unset($dca['label']);
            $dca['label'] = $label;

            if ('url' === $input) {
                $dca['inputType'] = 'text';
                $dca['eval'] = array_merge(['rgxp' => 'url', 'decodeEntities' => true], $dca['eval'] ?? []);
            } elseif ('list' === $input) {
                $dca['fields'] = self::normalize($dca['fields'] ?? []);
            }

            $out[\is_string($name) ? $name : 'unnamed_'.$name] = $dca;
        }

        return $out;
    }

    public static function data(array $row): array
    {
        $data = json_decode((string) ($row['rsce_data'] ?? ''), true);

        return \is_array($data) ? $data : [];
    }

    public static function read(array $fields, array $data): array
    {
        $out = [];

        foreach ($fields as $name => $dca) {
            if ('list' === $dca['inputType']) {
                $value = array_map(static fn ($item) => self::read($dca['fields'], $item), self::items($data[$name] ?? null));

                if ($value) {
                    $out[$name] = $value;
                }
            } elseif (!Values::isEmpty($value = self::toJson($dca, $data[$name] ?? null))) {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    /** @return iterable<array{array, mixed, string}> Felddefinition, gespeicherter Wert, Pfad */
    public static function leaves(array $fields, array $data, string $path = 'rsce'): iterable
    {
        foreach ($fields as $name => $dca) {
            if ('list' === $dca['inputType']) {
                foreach (self::items($data[$name] ?? null) as $i => $item) {
                    yield from self::leaves($dca['fields'], $item, "$path.$name.$i");
                }
            } elseif (isset($data[$name])) {
                yield [$dca, $data[$name], "$path.$name"];
            }
        }
    }

    /**
     * Alle Formularwerte des Elements, mit den gewünschten Änderungen.
     *
     * @param array        $new     Feld => Wert; einzelne Listeneinträge als „liste.0.feld“
     * @param list<string> $markers Zeigt der Erweiterung, wie viele Einträge jede Liste hat
     * @param array        $kept    Formularname => gespeicherter Wert aller Angaben, die niemand ändern will
     */
    public static function post(array $fields, array $old, array $new, array &$markers, array &$kept, string $prefix = self::PREFIX, string $path = 'rsce'): array
    {
        $post = $parts = [];

        foreach ($new as $key => $value) {
            $key = (string) $key;

            if (isset($fields[$key])) {
                continue;
            }

            [$name, $index, $rest] = explode('.', $key, 3) + ['', '', ''];

            if ('list' !== ($fields[$name]['inputType'] ?? '') || '' === $rest || !ctype_digit($index)) {
                throw new ToolError("$path.$key: Dieses Feld gibt es nicht. Siehe describe_fields.");
            }

            if (\array_key_exists($name, $new)) {
                throw new ToolError("$path.$name: Bitte entweder die ganze Liste oder einzelne Einträge angeben.");
            }

            $parts[$name][(int) $index][$rest] = $value;
        }

        foreach ($fields as $name => $dca) {
            $changed = \array_key_exists($name, $new);
            $at = "$path.$name";

            if ('list' !== $dca['inputType']) {
                !$changed && isset($old[$name]) && $kept[$prefix.$name] = $old[$name];
                $post[$prefix.$name] = $changed ? self::changed($dca, $new[$name], $at) : self::unchanged($dca, $old[$name] ?? ([] === $old ? $dca['default'] ?? null : null), $at);

                continue;
            }

            if ($changed) {
                $given = $new[$name] ?? [];

                if (!\is_array($given) || !array_is_list($given) || $given !== array_filter($given, 'is_array')) {
                    throw new ToolError("$at: Hier wird eine Liste von Einträgen erwartet, jeder als Feldname => Wert.");
                }

                $entries = array_map(static fn ($item) => [[], $item], $given);
            } else {
                $entries = array_map(static fn ($item) => [$item, []], self::items($old[$name] ?? null));

                $changes = $parts[$name] ?? [];
                ksort($changes);

                foreach ($changes as $i => $values) {
                    if ($i > \count($entries)) {
                        throw new ToolError(\sprintf('%s.%d gibt es nicht. Die Zählung beginnt bei 0, ein neuer Eintrag bekäme die %d.', $at, $i, \count($entries)));
                    }

                    $entries[$i] = [$entries[$i][0] ?? [], $values];
                }
            }

            if (($dca['maxItems'] ?? 0) && \count($entries) > $dca['maxItems']) {
                throw new ToolError(\sprintf('%s: Erlaubt sind höchstens %d Einträge.', $at, $dca['maxItems']));
            }

            foreach ($entries as $i => [$item, $values]) {
                $inner = $prefix.$name.'__'.$i.'__';
                $markers[] = $inner;
                $post += self::post($dca['fields'], $item, $values, $markers, $kept, $inner, "$at.$i");
            }
        }

        return $post;
    }

    /** Contao schreibt beim Speichern auch unveränderte Texte und Links in seine heutige Schreibweise um. Hier kommen sie zurück. */
    public static function restore(string $json, array $kept): string
    {
        $data = json_decode($json, true);

        if (!$kept || !\is_array($data)) {
            return $json;
        }

        foreach ($kept as $field => $value) {
            $target = &$data;

            foreach (preg_split('/__(\d+)__/', substr($field, \strlen(self::PREFIX)), -1, \PREG_SPLIT_DELIM_CAPTURE) as $key) {
                // Ausgeblendete Angaben hat die Erweiterung bewusst entfernt
                if (!\is_array($target) || !\array_key_exists($key, $target)) {
                    continue 2;
                }

                $target = &$target[$key];
            }

            $target = $value;
        }

        return json_encode($data);
    }

    /** Aus dem Formularnamen wieder der Pfad, den Claude kennt. */
    public static function path(string $field): string
    {
        return str_starts_with($field, self::PREFIX) ? 'rsce.'.preg_replace('/__(\d+)__/', '.$1.', substr($field, \strlen(self::PREFIX))) : $field;
    }

    /** Freier Code bleibt dem Backend vorbehalten. */
    public static function isCode(array $dca): bool
    {
        return ($dca['eval']['preserveTags'] ?? false) || ($dca['eval']['useRawRequestData'] ?? false);
    }

    /** Symbole einer Icon-Auswahl: Code => Name. */
    public static function icons(array $dca): array
    {
        $class = $GLOBALS['BE_FFL']['rocksolid_icon_picker'] ?? '';

        if ('rocksolid_icon_picker' !== $dca['inputType'] || !method_exists($class, 'getIconsFromFont')) {
            return [];
        }

        $out = [];

        foreach ($class::getIconsFromFont($dca['eval']['iconFont'] ?? '') as $icon) {
            $out[(string) $icon['code']] = (string) ($icon['name'] ?? '') ?: (string) $icon['code'];
        }

        return $out;
    }

    /** Erster lesbarer Text, als Titel für Elemente ohne Überschrift. */
    public static function title(array $data): string
    {
        foreach ($data as $name => $value) {
            $text = \is_array($value) ? self::title($value) : (\in_array($name, ['headline', 'title', 'label', 'linkLabel', 'text', 'author'], true) ? trim(strip_tags((string) $value)) : '');

            if ('' !== $text) {
                return $text;
            }
        }

        return '';
    }

    /** Eine alte Fassung darf keinen freien Code und keine gesperrten Platzhalter zurückbringen. */
    public static function assertRestorable(string $table, array $old, array $row): void
    {
        if (!self::data($old) || $old['rsce_data'] === $row['rsce_data']) {
            return;
        }

        $fields = self::fields($table, $old['type'] ?? '') ?? throw new ToolError('Zu dieser Version fehlt die Vorlage des Theme-Elements. Bitte im Backend wiederherstellen.');
        $now = [];

        foreach (self::leaves($fields, self::data($row)) as [, $value, $path]) {
            $now[$path] = $value;
        }

        foreach (self::leaves($fields, self::data($old)) as [$dca, $value, $path]) {
            if (self::isCode($dca) && $value !== ($now[$path] ?? '')) {
                throw new ToolError($path.': Diese Version ändert freien Code. Bitte im Backend wiederherstellen.');
            }

            Schema::assertInput($dca, $path, StringUtil::deserialize($value));
        }
    }

    private static function items(mixed $list): array
    {
        return array_map(static fn ($item) => \is_array($item) ? $item : [], \is_array($list) ? array_values($list) : []);
    }

    private static function toJson(array $dca, mixed $value): mixed
    {
        if ('rocksolid_icon_picker' === $dca['inputType']) {
            return array_change_key_case(self::icons($dca))[strtolower((string) $value)] ?? $value;
        }

        return Values::toJson($dca, $value);
    }

    private static function changed(array $dca, mixed $value, string $path): mixed
    {
        self::assertSupported($dca, $path);

        if (self::isCode($dca)) {
            throw new ToolError($path.': Freier Code ist für Claude gesperrt. Bitte im Backend bearbeiten.');
        }

        Schema::assertInput($dca, $path, $value);

        if ('rocksolid_icon_picker' === $dca['inputType'] && !Values::isEmpty($value)) {
            foreach (self::icons($dca) as $code => $name) {
                if (\is_string($value) && ($name === $value || 0 === strcasecmp((string) $code, $value))) {
                    return (string) $code;
                }
            }

            throw new ToolError($path.': Dieses Symbol gibt es nicht. Die Namen stehen in describe_fields.');
        }

        return Values::toPost($dca, $value, $path);
    }

    private static function unchanged(array $dca, mixed $value, string $path): mixed
    {
        self::assertSupported($dca, $path);

        // Auch Kennungen gelöschter oder gesperrter Dateien bleiben stehen
        if ('fileTree' === $dca['inputType']) {
            return implode(',', array_filter(StringUtil::deserialize($value, true)));
        }

        return Values::toPost($dca, Values::toJson($dca, $value), $path);
    }

    /** Ein Feld, das hier nicht mitgespeichert werden kann, ginge sonst verloren. */
    private static function assertSupported(array $dca, string $path): void
    {
        if (!isset($GLOBALS['BE_FFL'][$dca['inputType']]) || \in_array($dca['inputType'], [...Schema::BLOCKED_INPUTS, 'fineUploader'], true)) {
            throw new ToolError(\sprintf('%s: Elemente mit einem Feld der Art „%s“ lassen sich nur im Backend bearbeiten.', $path, $dca['inputType']));
        }
    }
}
