<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Contao\CoreBundle\Cache\EntityCacheTags;
use Contao\Automator;
use Contao\Controller;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\Config;
use Contao\Dbafs;
use Contao\FilesModel;
use Contao\Folder;
use Contao\Input;
use Contao\StringUtil;
use Contao\Versions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use enshrined\svgSanitize\Sanitizer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;

/** Dateiverwaltung: Bilder, PDF und übliche Dokumente, nur unterhalb von files/ und mit den Dateirechten des Benutzers. Nichts wird überschrieben, Gelöschtes bleibt 30 Tage unter var/ liegen. */
final class FileService
{
    public const MAX_BYTES = 20 * 1024 * 1024;
    private const MAX_PIXELS = 60_000_000;
    private const MAX_EDGE = 2560;
    private const MAX_FILES = 25;
    private const TRASH = 'var/claude-mcp-trash';
    private const TRASH_DAYS = 30;

    /** Hier darf ein Dateipfad stehen bleiben: Verlauf, Papierkorb, Protokoll, Suchindex. */
    private const NO_REFERENCES = ['tl_files', 'tl_version', 'tl_undo', 'tl_log', 'tl_search', 'tl_search_index', 'tl_search_term', 'tl_crawl_queue', 'tl_claude_mcp', 'tl_claude_mcp_log'];

    private const TYPES = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'avif' => 'image/avif', 'pdf' => 'application/pdf',
    ];

    /** Weitere Dateien, sofern Contao ihre Endung zum Hochladen erlaubt. Der Inhalt muss zur Endung passen. */
    private const DOCUMENTS = [
        'svg' => ['image/svg+xml', 'image/svg', 'text/xml', 'application/xml', 'text/plain'],
        'mp3' => ['audio/mpeg'], 'm4a' => ['audio/mp4', 'audio/x-m4a', 'video/mp4'], 'ogg' => ['audio/ogg', 'video/ogg', 'application/ogg'], 'wav' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'],
        'mp4' => ['video/mp4'], 'webm' => ['video/webm'], 'vtt' => ['text/vtt', 'text/plain'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'], 'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'], 'odt' => ['application/vnd.oasis.opendocument.text'], 'ods' => ['application/vnd.oasis.opendocument.spreadsheet'],
    ];

    /** @var array<string, true> Cache-Schlagworte der Einträge, die eine verschobene Datei zeigen */
    private array $touched = [];

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly Connection $db,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly EntityCacheTags $cacheTags,
        private readonly Access $access,
    ) {
    }

    public function list(string $folder, string|null $search, int $limit): array
    {
        $folder = $this->path($folder ?: 'files');

        if (!$this->access->module('files')) {
            throw new ToolError('Die Dateiverwaltung ist für deinen Contao-Zugang nicht freigegeben.');
        }

        $limit = min(200, max(1, $limit));

        if ($search) {
            $rows = $this->db->fetchAllAssociative(
                "SELECT * FROM tl_files WHERE path LIKE ? AND name LIKE ? ORDER BY tstamp DESC LIMIT $limit",
                [addcslashes($folder, '%_\\').'/%', '%'.addcslashes($search, '%_\\').'%'],
            );
        } else {
            $pid = 'files' === $folder ? null : $this->model($folder)->uuid;
            $rows = $this->db->fetchAllAssociative(
                'SELECT * FROM tl_files WHERE '.($pid ? 'pid=?' : 'pid IS NULL')." ORDER BY type DESC, name LIMIT $limit",
                $pid ? [$pid] : [],
            );
        }

        $rows = array_filter($rows, fn ($r) => FileGuard::isAllowed($r['path']) && ('folder' === $r['type'] ? $this->access->reaches($r['path']) : $this->access->path($r['path'])));

        return array_values(array_map(function ($r) {
            $out = ['path' => $r['path'], 'art' => 'folder' === $r['type'] ? 'Ordner' : 'Datei'];
            $full = $this->projectDir.'/'.$r['path'];

            if ('file' === $r['type'] && is_file($full)) {
                $out['kb'] = (int) round(filesize($full) / 1024);
                $meta = StringUtil::deserialize($r['meta'], true);
                $meta && $out['bildtexte'] = array_map(static fn ($m) => array_filter((array) $m), $meta);
            }

            return $out;
        }, $rows));
    }

    public function updateMeta(string $path, string $language, array $meta): array
    {
        $path = $this->path($path);
        $this->access->file(ContaoCorePermissions::USER_CAN_RENAME_FILE, $path);
        Controller::loadDataContainer('tl_files');

        if (!$this->access->field('tl_files', 'meta')) {
            throw new ToolError('Bildtexte darf dein Contao-Zugang nicht ändern.');
        }

        $model = $this->model($path);

        if (!preg_match('/^[a-z]{2}(-[A-Z]{2})?$/D', $language)) {
            throw new ToolError('language bitte als Kürzel angeben, z. B. de.');
        }

        if ($unknown = array_diff(array_keys($meta), ['title', 'alt', 'link', 'caption', 'license'])) {
            throw new ToolError('Unbekannte Angabe: '.implode(', ', $unknown));
        }

        // Frisch lesen: Contao hält Modelle im Speicher, eine zweite Sprache derselben Datei würde die erste sonst überschreiben
        $all = StringUtil::deserialize($this->db->fetchOne('SELECT meta FROM tl_files WHERE id=?', [$model->id]), true);
        $before = array_filter((array) ($all[$language] ?? []));
        // Wie im Backend: einfacher Text wird kodiert, nur die Unterschrift darf einfaches HTML enthalten
        $clean = [];

        foreach ($meta as $key => $value) {
            $value = trim((string) $value);

            if ('link' === $key && '' !== $value && !preg_match('~^(https?://|/|\{\{link_url::\d+\}\})~', $value)) {
                throw new ToolError('link muss mit https://, http:// oder / beginnen.');
            }

            $clean[$key] = 'caption' === $key ? Input::stripTags($value, '<a><em><strong><br>', Config::get('allowedAttributes')) : StringUtil::specialchars(strip_tags($value));

            if (preg_match('~[\s"\'/]on\w+\s*=|(javascript|data|vbscript)\s*:|style\s*=|form_session|\{\{\s*form_~i', html_entity_decode($value, ENT_QUOTES | ENT_HTML5))) {
                throw new ToolError('Der Text enthält nicht erlaubtes HTML oder nicht erlaubte Platzhalter.');
            }
        }

        $versions = new Versions('tl_files', $model->id);
        $versions->initialize();
        $all[$language] = array_merge((array) ($all[$language] ?? []), $clean);
        $this->db->update('tl_files', ['meta' => serialize($all), 'tstamp' => time()], ['id' => $model->id]);
        $versions->create();

        return ['path' => $path, 'alt' => $before, 'neu' => array_filter($all[$language])];
    }

    /** Prüft die Angaben, ohne die Adresse aufzurufen: Schon der Aufruf könnte Inhalte nach außen tragen. */
    public function checkImport(string $url, string $folder): array
    {
        $folder = $this->uploadTarget($folder);

        if (!str_starts_with($url, 'https://') || !($parts = parse_url($url)) || isset($parts['user'])) {
            throw new ToolError('Nur öffentliche https-Adressen sind erlaubt.');
        }

        return ['wird_aufgerufen' => $url, 'ordner' => $folder, 'achtung' => 'Die vollständige Adresse geht an den fremden Server. Sie darf keine Inhalte der Website enthalten.'];
    }

    public function import(string $url, string $folder, string|null $name): array
    {
        $folder = $this->checkImport($url, $folder)['ordner'];
        $tmp = tempnam(sys_get_temp_dir(), 'cmcp');

        try {
            // Verhindert Zugriffe auf interne Adressen, auch nach Weiterleitungen
            $client = new NoPrivateNetworkHttpClient(HttpClient::create(['max_redirects' => 3, 'timeout' => 10, 'max_duration' => 40]));
            $response = $client->request('GET', $url, ['headers' => ['User-Agent' => 'Mozilla/5.0 (compatible; Bildimport)']]);

            if (200 !== $response->getStatusCode()) {
                throw new ToolError('Die Adresse antwortet mit Status '.$response->getStatusCode().'.');
            }

            $out = fopen($tmp, 'w');
            $size = 0;

            foreach ($client->stream($response) as $chunk) {
                $size += \strlen($data = $chunk->getContent());

                if ($size > self::MAX_BYTES) {
                    $response->cancel();
                    throw new ToolError('Die Datei ist größer als 20 MB.');
                }

                fwrite($out, $data);
            }

            fclose($out);

            return $this->store($tmp, $folder, $name ?: basename((string) parse_url($url, PHP_URL_PATH)));
        } catch (\Symfony\Contracts\HttpClient\Exception\ExceptionInterface) {
            throw new ToolError('Die Datei konnte nicht geladen werden.');
        } finally {
            @unlink($tmp);
        }
    }

    /** Prüft den tatsächlichen Dateiinhalt und legt die Datei unter einem freien Namen ab. */
    public function store(string $source, string $folder, string $name): array
    {
        $this->framework->initialize();
        $folder = $this->uploadTarget($folder);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($source) ?: '';
        $given = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $extension = \in_array($mime, self::DOCUMENTS[$given] ?? [], true) ? $given : array_search($mime, self::TYPES, true);

        if (!$extension || filesize($source) > self::MAX_BYTES) {
            throw new ToolError('Erlaubt sind JPG, PNG, GIF, WebP, AVIF, SVG, PDF, Audio, Video und Office-Dokumente bis 20 MB. Inhalt und Endung müssen zusammenpassen.');
        }

        if (!\in_array($extension, StringUtil::trimsplit(',', strtolower((string) Config::get('uploadTypes'))), true)) {
            throw new ToolError('Dateien mit der Endung '.$extension.' erlaubt Contao auf dieser Website nicht zum Hochladen.');
        }

        $contents = null;

        if ('svg' === $extension) {
            $contents = $this->cleanSvg((string) file_get_contents($source));
        } elseif (isset(self::TYPES[$extension]) && 'pdf' !== $extension) {
            $size = @getimagesize($source);

            if (!$size || $size[0] < 1 || $size[0] * $size[1] > self::MAX_PIXELS) {
                throw new ToolError('Das Bild ist beschädigt oder zu groß.');
            }

            $contents = $this->clean($source, $extension, $size[0], $size[1]);
        }

        $base = StringUtil::generateAlias(pathinfo($name, PATHINFO_FILENAME)) ?: 'datei';
        $base = mb_substr(preg_replace('/^id-(?=\d)/', '', $base), 0, 80);

        // Modus "x" legt nur an, wenn es die Datei noch nicht gibt
        for ($i = 1; $i < 100; ++$i) {
            $path = $folder.'/'.$base.($i > 1 ? '-'.$i : '').'.'.$extension;

            if ($handle = @fopen($this->projectDir.'/'.$path, 'x')) {
                fwrite($handle, $contents ?? file_get_contents($source));
                fclose($handle);
                chmod($this->projectDir.'/'.$path, 0644);
                Dbafs::addResource($path);

                return ['path' => $path, 'kb' => (int) round(filesize($this->projectDir.'/'.$path) / 1024)];
            }
        }

        throw new ToolError('Die Datei konnte nicht gespeichert werden.');
    }

    public function folder(string $folder): string
    {
        $folder = $this->path($folder);

        if (!is_dir($this->projectDir.'/'.$folder) || 'files' === $folder) {
            throw new ToolError('Ordner nicht gefunden. Bitte einen vorhandenen Unterordner von files/ angeben.');
        }

        return $folder;
    }

    /** Legt einen leeren Ordner in einem vorhandenen an. Er ist nur öffentlich, wenn es der übergeordnete ist. */
    public function createFolder(string $path): array
    {
        $path = $this->path($path);
        $parent = \dirname($path);

        if ('files' !== $parent) {
            $this->folder($parent);
        }

        $this->assertFolderName(basename($path));

        $this->access->file(ContaoCorePermissions::USER_CAN_UPLOAD_FILES, $path);

        if (!@mkdir($this->projectDir.'/'.$path)) {
            throw new ToolError(file_exists($this->projectDir.'/'.$path) ? 'Den Ordner gibt es schon.' : 'Der Ordner konnte nicht angelegt werden.');
        }

        Dbafs::addResource($path);

        return ['path' => $path, 'oeffentlich' => (new Folder($path))->isUnprotected()];
    }

    /**
     * Prüft das Verschieben und beschreibt es, ohne etwas zu ändern. Contao verweist über Kennungen auf Dateien,
     * die beim Verschieben gleich bleiben. Nur ein ausgeschriebener Pfad würde danach ins Leere zeigen.
     */
    public function checkMove(array $paths, string $folder): array
    {
        $folder = $this->target($folder);
        $moves = [];

        foreach ($this->files($paths, true) as $path) {
            $moves[$path] = $folder.'/'.basename($path);
        }

        return $this->checkRelocation($moves);
    }

    public function move(array $paths, string $folder): array
    {
        return $this->runRelocation($this->checkMove($paths, $folder));
    }

    /** Neuer Name am selben Ort. Die Endung einer Datei bleibt, denn sie muss zum Inhalt passen. */
    public function checkRename(string $path, string $name): array
    {
        [$path] = $this->files([$path], true);

        if (is_dir($this->projectDir.'/'.$path)) {
            $this->assertFolderName($name);
        } else {
            $extension = pathinfo($path, PATHINFO_EXTENSION);
            $name = preg_replace('/^id-(?=\d)/', '', StringUtil::generateAlias(preg_replace('/\.'.preg_quote($extension, '/').'$/i', '', $name)));

            if ('' === $name) {
                throw new ToolError('Bitte einen Dateinamen angeben.');
            }

            $name = mb_substr($name, 0, 80).'.'.$extension;
        }

        return $this->checkRelocation([$path => \dirname($path).'/'.$name]);
    }

    public function rename(string $path, string $name): array
    {
        return $this->runRelocation($this->checkRename($path, $name));
    }

    /** @param array<string, string> $moves alter Pfad => neuer Pfad */
    private function checkRelocation(array $moves): array
    {
        $this->access->file(ContaoCorePermissions::USER_CAN_RENAME_FILE, ...array_keys($moves), ...array_values($moves));
        $uses = $this->uses(array_keys($moves));
        $out = [];
        $taken = [];

        foreach ($uses as $path => $use) {
            $to = $this->path($moves[$path]);
            $isFolder = is_dir($this->projectDir.'/'.$path);

            if ($use['pfad']) {
                throw new ToolError('Der Pfad von '.$path.' steht fest in: '.implode(', ', $use['pfad']).'. Dort wäre '.($isFolder ? 'der Ordner' : 'die Datei').' nach dem Verschieben nicht mehr zu finden.');
            }

            if ($isFolder && ($to === $path || str_starts_with($to, $path.'/'))) {
                throw new ToolError($path.' lässt sich nicht in sich selbst verschieben.');
            }

            if (isset($taken[$to]) || file_exists($this->projectDir.'/'.$to)) {
                throw new ToolError('Im Zielordner gibt es schon '.basename($to).'.');
            }

            $taken[$to] = true;
            $moved = \dirname($path) !== \dirname($to);
            $notes = $moved && $use['ordner'] ? ['Verschwindet aus: '.implode(', ', $use['ordner']).' (zeigt den ganzen Ordner).'] : [];
            $public = (new Folder(\dirname($to)))->isUnprotected();

            if ($moved && $public !== (new Folder(\dirname($path)))->isUnprotected()) {
                $notes[] = $public ? 'Wird über ihre Adresse öffentlich abrufbar.' : 'Ist danach nur noch öffentlich abrufbar, wenn der Ordner selbst freigegeben ist.';
            }

            $out[] = ['von' => $path, 'nach' => $to] + ($use['kennung'] ? ['verwendet_in' => $use['kennung']] : []) + ($notes ? ['achtung' => implode(' ', $notes)] : []);
        }

        return ['dateien' => $out];
    }

    private function runRelocation(array $result): array
    {
        $folders = array_filter(array_column($result['dateien'], 'von'), fn ($path) => is_dir($this->projectDir.'/'.$path));
        $this->relocate(array_column($result['dateien'], 'nach', 'von'), static fn ($from, $to) => Dbafs::moveResource($from, $to));

        // Öffentliche Ordner sind über Verknüpfungen erreichbar, die Contao nach dem Umzug neu anlegen muss
        $folders && (new Automator())->generateSymlinks();

        return $result;
    }

    /** Prüft das Löschen und beschreibt es, ohne etwas zu ändern. Was noch irgendwo gebraucht wird, bleibt. */
    public function checkDelete(array $paths): array
    {
        $out = [];
        $paths = $this->files($paths);
        $this->access->file(ContaoCorePermissions::USER_CAN_DELETE_FILE, ...$paths);

        foreach ($this->uses($paths) as $path => $use) {
            if ($places = array_unique(array_merge(...array_values($use)))) {
                throw new ToolError($path.' wird noch verwendet: '.implode(', ', $places).'. Bitte zuerst dort entfernen.');
            }

            $out[] = ['path' => $path, 'kb' => (int) round(filesize($this->projectDir.'/'.$path) / 1024)];
        }

        return ['dateien' => $out, 'achtung' => 'undelete holt Dateien nicht zurück. Der Betreiber findet sie noch '.self::TRASH_DAYS.' Tage auf dem Server.'];
    }

    public function delete(array $paths): array
    {
        $result = $this->checkDelete($paths);
        $trash = self::TRASH.'/'.date('Ymd-His').'-'.bin2hex(random_bytes(3));
        $moves = [];

        foreach ($result['dateien'] as $file) {
            $moves[$file['path']] = $trash.'/'.$file['path'];
        }

        $this->relocate($moves, static fn ($from) => Dbafs::deleteResource($from));
        $this->purgeTrash();

        return ['dateien' => $result['dateien'], 'aufbewahrt_in' => $trash, 'tage' => self::TRASH_DAYS];
    }

    /** Nach dem Speichern: Seiten, die eine verschobene Datei zeigen, kennen sonst noch die alte Adresse. */
    public function clearCache(): void
    {
        $this->touched && $this->cacheTags->invalidateTagsFor(array_keys($this->touched));
        $this->touched = [];
    }

    private function assertFolderName(string $name): void
    {
        if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N} _.-]{0,79}(?<![ .])$/Du', $name)) {
            throw new ToolError('Ordnernamen bitte nur aus Buchstaben, Ziffern, Leerzeichen, Punkt, Binde- und Unterstrich, höchstens 80 Zeichen.');
        }
    }

    /** Zielordner, in den der Benutzer hochladen darf. */
    public function uploadTarget(string $folder): string
    {
        $folder = $this->target($folder);
        $this->access->file(ContaoCorePermissions::USER_CAN_UPLOAD_FILES, $folder);

        return $folder;
    }

    /** Zielordner für Neues. Ein Ordner, den eine Galerie komplett anzeigt, würde Uploads sofort veröffentlichen. */
    public function target(string $folder): string
    {
        $folder = $this->folder($folder);
        $uuid = $this->model($folder)->uuid;

        foreach (['tl_content', 'tl_module'] as $table) {
            if ($this->db->fetchOne("SELECT id FROM $table WHERE LOCATE(?, multiSRC)>0 LIMIT 1", [$uuid], [ParameterType::BINARY])) {
                throw new ToolError('Dieser Ordner wird auf der Website als Ganzes angezeigt, neue Dateien wären sofort öffentlich. Bitte einen anderen Ordner wählen.');
            }
        }

        return $folder;
    }

    public function path(string $path): string
    {
        $path = Path::canonicalize(trim($path, '/'));

        if (('files' !== $path && !str_starts_with($path, 'files/')) || str_contains($path, "\0") || preg_match('~(^|/)\.~', $path)) {
            throw new ToolError('Nur Pfade unterhalb von files/ sind erlaubt.');
        }

        FileGuard::assertAllowed($path);

        $real = realpath($this->projectDir.'/'.$path);

        if ($real && !Path::isBasePath(realpath($this->projectDir.'/files'), $real)) {
            throw new ToolError('Nur Pfade unterhalb von files/ sind erlaubt.');
        }

        return $path;
    }

    /** @return list<string> Vorhandene Dateien (und auf Wunsch Ordner), jede nur einmal */
    private function files(array $paths, bool $folders = false): array
    {
        if (!$paths || \count($paths) > self::MAX_FILES) {
            throw new ToolError('Bitte 1 bis '.self::MAX_FILES.' Dateien angeben.');
        }

        $paths = array_map($this->path(...), $paths);

        if (\count(array_unique($paths)) !== \count($paths)) {
            throw new ToolError('Eine Datei kommt mehrfach vor.');
        }

        foreach ($paths as $path) {
            if ($folders && 'files' !== $path && is_dir($this->projectDir.'/'.$path) && !is_link($this->projectDir.'/'.$path)) {
                if (FileGuard::containsBlocked($path)) {
                    throw new ToolError($path.' enthält einen für Claude gesperrten Ordner.');
                }

                $this->model($path);

                continue;
            }

            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

            if (!isset(self::TYPES[$extension]) && !isset(self::DOCUMENTS[$extension]) || !is_file($this->projectDir.'/'.$path) || is_link($this->projectDir.'/'.$path)) {
                throw new ToolError($path.' ist keine vorhandene Datei, die Claude verwalten darf. Andere Dateien bitte im Backend verwalten.');
            }

            $this->model($path);
        }

        return $paths;
    }

    /**
     * Verschiebt Dateien samt Datenbankeintrag. Die Datenbank rollt der Aufrufer zurück, die Dateien kommen hier wieder an ihren Platz.
     *
     * @param array<string, string> $moves
     */
    private function relocate(array $moves, \Closure $register): void
    {
        $fs = new Filesystem();
        $done = [];

        try {
            foreach ($moves as $from => $to) {
                $fs->mkdir(\dirname($this->projectDir.'/'.$to));

                // rename() würde eine inzwischen angelegte Datei überschreiben, Filesystem bricht dann ab
                $fs->rename($this->projectDir.'/'.$from, $this->projectDir.'/'.$to);
                $done[$from] = $to;
                $register($from, $to);
            }
        } catch (\Throwable $e) {
            foreach ($done as $from => $to) {
                @rename($this->projectDir.'/'.$to, $this->projectDir.'/'.$from);
            }

            throw $e instanceof ToolError ? $e : new ToolError('Die Dateien konnten nicht verschoben werden. Es wurde nichts geändert.', 0, $e);
        }
    }

    private function purgeTrash(): void
    {
        foreach (glob($this->projectDir.'/'.self::TRASH.'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            // Der Ordnername trägt das Löschdatum
            if (preg_match('/^(\d{8})-\d{6}-[0-9a-f]{6}$/D', basename($dir), $m) && $m[1] < date('Ymd', strtotime('-'.self::TRASH_DAYS.' days'))) {
                try {
                    (new Filesystem())->remove($dir);
                } catch (\Throwable) {
                    // Aufräumen darf das Löschen nicht scheitern lassen, beim nächsten Mal wird es wieder versucht
                }
            }
        }
    }

    /**
     * Wo Dateien gebraucht werden: über ihre Kennung, über den ausgeschriebenen Pfad (auch in Templates und CSS)
     * oder weil etwas ihren ganzen Ordner zeigt. Durchsucht alle Tabellen, auch die anderer Erweiterungen.
     *
     * @return array<string, array{kennung: list<string>, pfad: list<string>, ordner: list<string>}>
     */
    private function uses(array $paths): array
    {
        $uses = [];
        $columns = [];

        foreach ($this->db->fetchAllAssociative("SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'tl\\_%' AND DATA_TYPE IN ('char','varchar','tinytext','text','mediumtext','longtext','json','binary','varbinary','tinyblob','blob','mediumblob','longblob')") as $row) {
            \in_array($row['t'], self::NO_REFERENCES, true) || $columns[$row['t']][] = $row['c'];
        }

        $ids = $this->db->fetchFirstColumn("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME='id'");
        $sources = $this->sources();

        foreach ($paths as $path) {
            $uuid = $this->model($path)->uuid;
            $folder = FilesModel::findByPath(\dirname($path))?->uuid;
            $encoded = implode('/', array_map(rawurlencode(...), explode('/', $path)));
            $needles = [
                'kennung' => [$uuid, StringUtil::binToUuid($uuid)],
                // Auch in JSON-Schreibweise, wie sie Theme-Elemente verwenden
                'pfad' => array_values(array_unique([$path, $encoded, str_replace('/', '\\/', $path), trim(json_encode($path), '"'), trim(json_encode($encoded), '"'), htmlspecialchars($path)])),
                'ordner' => $folder ? [$folder, StringUtil::binToUuid($folder)] : [],
            ];
            $uses[$path] = ['kennung' => [], 'pfad' => [], 'ordner' => []];

            foreach ($columns as $table => $names) {
                $q = $this->db->quoteIdentifier(...);
                $select = [\in_array($table, $ids, true) ? 'id' : '0 AS id'];
                $params = [];

                foreach ($needles as $kind => $values) {
                    $tests = [];

                    foreach ($names as $name) {
                        // Freigaben und Zielordner nennen einen Ordner, zeigen aber nichts daraus
                        if ('ordner' === $kind && preg_match('/^(filemounts|homeDir)$|folder/i', $name)) {
                            continue;
                        }

                        foreach ($values as $value) {
                            $tests[] = 'COALESCE(LOCATE(?, CAST('.$q($name).' AS BINARY)), 0)';
                            $params[] = $value;
                        }
                    }

                    $select[] = '('.($tests ? implode('+', $tests) : '0').')>0 AS '.$kind;
                }

                $rows = $this->db->fetchAllAssociative(
                    'SELECT '.implode(', ', $select).' FROM '.$q($table).' HAVING kennung OR pfad OR ordner LIMIT 20',
                    $params,
                    array_fill(0, \count($params), ParameterType::BINARY),
                );

                foreach ($rows as $row) {
                    $type = Schema::byTable($table);
                    $place = ($type ? Schema::type($type)['label'] : $table).($row['id'] ? ' '.$row['id'] : '');

                    foreach (['kennung', 'pfad', 'ordner'] as $kind) {
                        if ($row[$kind]) {
                            $uses[$path][$kind][] = $place;
                            $this->touched['contao.db.'.$table.'.'.$row['id']] = true;
                        }
                    }
                }
            }

            // Ordnernamen wie „bilder“ sind zu allgemein, dort zählt nur der ganze Pfad
            $isFolder = is_dir($this->projectDir.'/'.$path);
            $name = '~(?<![\w.-])('.preg_quote($isFolder ? $path : basename($path), '~').'|'.preg_quote($isFolder ? $encoded : rawurlencode(basename($path)), '~').')'.($isFolder ? '(?![\w.-])' : '').'~';

            foreach ($sources as $file => $text) {
                if (preg_match($name, $text)) {
                    $uses[$path]['pfad'][] = $file;
                }
            }
        }

        return $uses;
    }

    /** Templates, eigener Code, CSS und JavaScript, in denen ein Dateiname fest stehen könnte. */
    private function sources(): array
    {
        $dirs = array_filter(['templates', 'contao', 'src', 'files'], fn ($dir) => is_dir($this->projectDir.'/'.$dir));
        $out = [];

        if ($dirs) {
            $finder = (new Finder())->files()->in(array_map(fn ($dir) => $this->projectDir.'/'.$dir, $dirs))->ignoreUnreadableDirs()->size('< 2M')
                ->name(['*.html5', '*.twig', '*.php', '*.yaml', '*.css', '*.scss', '*.less', '*.js', '*.json', '*.html', '*.svg']);

            foreach ($finder as $file) {
                $out[Path::makeRelative($file->getPathname(), $this->projectDir)] = (string) @file_get_contents($file->getPathname());
            }
        }

        return $out;
    }

    private function model(string $path): FilesModel
    {
        return FilesModel::findByPath($path) ?? throw new ToolError('Nicht gefunden: '.$path);
    }

    /** Wie beim Hochladen im Backend: entfernt Skripte und Verweise nach außen. */
    private function cleanSvg(string $svg): string
    {
        $sanitizer = new Sanitizer();
        $sanitizer->removeRemoteReferences(true);
        $clean = str_contains($svg, '<svg') ? $sanitizer->sanitize($svg) : false;

        return $clean ?: throw new ToolError('Die SVG-Datei ist beschädigt.');
    }

    /** Verkleinert Fotos und entfernt Aufnahmeort, Kameradaten und andere Zusatzangaben. Animationen bleiben unverändert. */
    private function clean(string $source, string $extension, int $width, int $height): string|null
    {
        $raw = file_get_contents($source);
        $animated = 'gif' === $extension || ('webp' === $extension && str_contains($raw, 'ANIM')) || ('png' === $extension && str_contains($raw, 'acTL'));
        $loader = ['jpg' => 'imagecreatefromjpeg', 'png' => 'imagecreatefrompng', 'webp' => 'imagecreatefromwebp', 'avif' => 'imagecreatefromavif'][$extension] ?? null;

        if ($animated || !$loader || !\function_exists($loader)) {
            return null;
        }

        $limit = ini_parse_quantity((string) \ini_get('memory_limit'));

        if ($limit > 0 && $width * $height * 5 + memory_get_usage() + 60_000_000 > $limit) {
            throw new ToolError('Das Bild hat zu viele Bildpunkte. Bitte vorher verkleinern.');
        }

        $orientation = 'jpg' === $extension && \function_exists('exif_read_data') ? (int) (@exif_read_data($source)['Orientation'] ?? 1) : 1;
        $image = @$loader($source) ?: throw new ToolError('Das Bild ist beschädigt.');
        $keepAlpha = static function (\GdImage $i): void {
            imagepalettetotruecolor($i);
            imagealphablending($i, false);
            imagesavealpha($i, true);
        };
        $keepAlpha($image);
        $scale = min(1, self::MAX_EDGE / max($width, $height));

        if ($scale < 1) {
            $image = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)), IMG_BICUBIC);
            $keepAlpha($image);
        }

        if ($angle = [3 => 180, 6 => -90, 8 => 90][$orientation] ?? 0) {
            $image = imagerotate($image, $angle, 0);
        }

        ob_start();
        match ($extension) {
            'jpg' => imagejpeg($image, null, 88),
            'png' => imagepng($image, null, 9),
            'webp' => imagewebp($image, null, 88),
            'avif' => imageavif($image, null, 70),
        };

        return ob_get_clean() ?: throw new ToolError('Das Bild konnte nicht verarbeitet werden.');
    }
}
