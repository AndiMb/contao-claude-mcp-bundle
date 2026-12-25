<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Config;
use Contao\Dbafs;
use Contao\FilesModel;
use Contao\Input;
use Contao\StringUtil;
use Contao\Versions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;

/** Dateiverwaltung: nur Bilder und PDF, nur unterhalb von files/, nichts wird überschrieben oder gelöscht. */
final class FileService
{
    public const MAX_BYTES = 20 * 1024 * 1024;
    private const MAX_PIXELS = 60_000_000;
    private const MAX_EDGE = 2560;
    private const TYPES = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'avif' => 'image/avif', 'pdf' => 'application/pdf',
    ];

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly Connection $db,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    public function list(string $folder, string|null $search, int $limit): array
    {
        $folder = $this->path($folder ?: 'files');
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

        $rows = array_filter($rows, static fn ($r) => FileGuard::isAllowed($r['path']));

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
        $folder = $this->target($folder);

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
        $folder = $this->target($folder);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($source) ?: '';
        $extension = array_search($mime, self::TYPES, true);

        if (!$extension || filesize($source) > self::MAX_BYTES) {
            throw new ToolError('Erlaubt sind JPG, PNG, GIF, WebP, AVIF und PDF bis 20 MB.');
        }

        $contents = null;

        if ('pdf' !== $extension) {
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

    private function model(string $path): FilesModel
    {
        return FilesModel::findByPath($path) ?? throw new ToolError('Nicht gefunden: '.$path);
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
