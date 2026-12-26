<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Contao\Date;
use Contao\FilesModel;
use Contao\StringUtil;
use Contao\Validator;

/** Übersetzt zwischen lesbarem JSON und dem, was Contaos Formularfelder erwarten. */
final class Values
{
    private const FORMATS = ['date' => 'Y-m-d', 'time' => 'H:i', 'datim' => 'Y-m-d H:i'];

    public static function toPost(array $dca, mixed $value, string $field): mixed
    {
        $rgxp = $dca['eval']['rgxp'] ?? null;
        $input = $dca['inputType'] ?? '';

        if (null === $value || '' === $value || [] === $value) {
            return 'imageSize' === $input ? ['', '', ''] : '';
        }

        if (\is_bool($value)) {
            return $value ? '1' : '';
        }

        if (isset(self::FORMATS[$rgxp]) && !($dca['eval']['multiple'] ?? false)) {
            $date = \is_string($value) ? \DateTimeImmutable::createFromFormat('!'.self::FORMATS[$rgxp], str_replace('T', ' ', $value)) : false;

            if (!$date || $date->format(self::FORMATS[$rgxp]) !== str_replace('T', ' ', $value)) {
                throw new ToolError(\sprintf('%s: Bitte als %s angeben.', $field, ['date' => 'JJJJ-MM-TT', 'time' => 'HH:MM', 'datim' => 'JJJJ-MM-TT HH:MM'][$rgxp]));
            }

            return $date->format(Date::getFormatFromRgxp($rgxp));
        }

        if ('fileTree' === $input) {
            return implode(',', array_map(self::fileUuid(...), (array) $value));
        }

        if (\in_array($input, ['pageTree', 'picker'], true)) {
            return implode(',', array_map(static fn ($id) => (string) (int) $id, (array) $value));
        }

        if ('imageSize' === $input && !\is_array($value)) {
            return ['', '', (string) $value];
        }

        if (\is_array($value)) {
            return self::stringify($value);
        }

        return (string) $value;
    }

    public static function toJson(array $dca, mixed $value): mixed
    {
        $rgxp = $dca['eval']['rgxp'] ?? null;

        if (isset(self::FORMATS[$rgxp]) && !($dca['eval']['multiple'] ?? false)) {
            return is_numeric($value) && ('time' === $rgxp || (int) $value > 0) ? date(self::FORMATS[$rgxp], (int) $value) : null;
        }

        if ('fileTree' === ($dca['inputType'] ?? '')) {
            $items = array_values(array_filter(array_map(self::filePath(...), array_filter(StringUtil::deserialize($value, true)))));

            return ($dca['eval']['multiple'] ?? false) ? $items : ($items[0] ?? null);
        }

        if ('boolean' === ($dca['sql']['type'] ?? null) || ('checkbox' === ($dca['inputType'] ?? '') && !($dca['eval']['multiple'] ?? false))) {
            return (bool) $value;
        }

        $html = ($dca['eval']['allowHtml'] ?? false) || ($dca['eval']['preserveTags'] ?? false) || isset($dca['eval']['rte']);

        return self::clean(\is_string($value) ? StringUtil::deserialize($value) : $value, $html);
    }

    public static function isEmpty(mixed $v): bool
    {
        return null === $v || '' === $v || [] === $v || false === $v
            || (\is_array($v) && [] === array_filter($v, static fn ($x) => !self::isEmpty($x)));
    }

    public static function fileUuid(mixed $ref): string
    {
        $file = \is_string($ref) ? (Validator::isStringUuid($ref) ? FilesModel::findByUuid($ref) : FilesModel::findByPath($ref)) : null;

        if (!$file) {
            throw new ToolError('Datei nicht gefunden: '.(\is_string($ref) ? $ref : 'ungültige Angabe').'. Pfade beginnen mit files/ und stehen in list_files.');
        }

        FileGuard::assertAllowed($file->path);

        return StringUtil::binToUuid($file->uuid);
    }

    private static function filePath(mixed $ref): string|null
    {
        return \is_string($ref) ? (FilesModel::findByUuid($ref)?->path ?? 'fehlende Datei') : null;
    }

    private static function stringify(array $value): array
    {
        return array_map(static fn ($v) => match (true) {
            \is_array($v) => self::stringify($v),
            \is_bool($v) => $v ? '1' : '',
            default => (string) $v,
        }, $value);
    }

    private static function clean(mixed $value, bool $html): mixed
    {
        if (\is_array($value)) {
            return array_map(static fn ($v) => self::clean($v, $html), $value);
        }

        if (!\is_string($value)) {
            return $value;
        }

        if (!mb_check_encoding($value, 'UTF-8') || (16 === \strlen($value) && Validator::isBinaryUuid($value) && preg_match('/[\x00-\x08\x0E-\x1F\x7F]/', $value))) {
            return 16 === \strlen($value) ? (self::filePath($value) ?? '') : '[Binärdaten]';
        }

        return $html ? $value : StringUtil::revertInputEncoding($value);
    }
}
