<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Contao\Database;
use Contao\FilesModel;
use Contao\StringUtil;
use Contao\System;

/** Ordner, die Claude nie sieht: vom Betreiber gesperrte (z. B. gekaufte Themes) und Ablagen für Einsendungen von Besuchern oder Mitgliedern. */
final class FileGuard
{
    /** @var list<string>|null */
    private static array|null $private = null;
    private static bool $privateRoot = false;

    public static function assertAllowed(string $path): void
    {
        foreach ([...System::getContainer()->getParameter('contao_claude_mcp.blocked_folders'), ...self::privateFolders()] as $dir) {
            if ($path === $dir || str_starts_with($path, $dir.'/')) {
                throw new ToolError('Dieser Ordner ist für Claude gesperrt.');
            }
        }

        // Landen Einsendungen direkt in files/, sind die losen Dateien dort gesperrt, die Ordner aber nicht
        if (self::$privateRoot && 1 === substr_count($path, '/') && is_file(System::getContainer()->getParameter('kernel.project_dir').'/'.$path)) {
            throw new ToolError('Diese Datei ist für Claude gesperrt.');
        }
    }

    /** Liegt in diesem Ordner ein gesperrter? Dann darf er auch nicht umziehen. */
    public static function containsBlocked(string $folder): bool
    {
        return (bool) array_filter([...System::getContainer()->getParameter('contao_claude_mcp.blocked_folders'), ...self::privateFolders()], static fn ($dir) => str_starts_with($dir, $folder.'/'));
    }

    public static function isAllowed(string $path): bool
    {
        try {
            self::assertAllowed($path);
        } catch (ToolError) {
            return false;
        }

        return true;
    }

    private static function privateFolders(): array
    {
        if (null === self::$private) {
            $db = Database::getInstance();
            $uuids = [
                ...$db->execute('SELECT uploadFolder AS f FROM tl_form_field WHERE uploadFolder IS NOT NULL')->fetchEach('f'),
                ...$db->execute('SELECT homeDir AS f FROM tl_member WHERE homeDir IS NOT NULL')->fetchEach('f'),
            ];
            self::$private = [];

            foreach (array_unique(array_filter($uuids)) as $uuid) {
                $folder = FilesModel::findByUuid($uuid);

                if ('files' === $folder?->path) {
                    self::$privateRoot = true;
                } elseif ($folder) {
                    self::$private[] = $folder->path;
                }
            }
        }

        return self::$private;
    }
}
