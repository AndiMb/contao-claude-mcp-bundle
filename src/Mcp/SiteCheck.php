<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Contao\FilesModel;
use Contao\StringUtil;
use Contao\Validator;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;

/** Sucht typische Fehler in dem, was Besucher sehen. Liest nur und ruft keine Adressen auf. */
final class SiteCheck
{
    private const MAX_HITS = 40;
    private const IMAGES = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'heic', 'jxl'];
    private const TAGS = '/\{\{(link|link_open|link_url|article|article_open|article_url|news|news_open|news_url|event|event_open|event_url|file|image|picture|figure)::([^{}|?:]+)/i';

    /** Textfelder je Elementart. Andere Felder können Reste einer früheren Elementart enthalten. */
    private const TEXTS = ['text' => ['text'], 'accordionSingle' => ['text'], 'html' => ['html'], 'list' => ['listitems'], 'table' => ['tableitems']];
    private const WITH_IMAGE = ['image' => null, 'text' => 'addImage', 'accordionSingle' => 'addImage', 'hyperlink' => 'useImage'];
    /** Vom Contao-Kern, ohne eigene Links oder Bilder. */
    private const HARMLESS = ['headline', 'accordion', 'element_group', 'accordionStart', 'accordionStop', 'swiper', 'sliderStart', 'sliderStop', 'code', 'toplink', 'youtube', 'vimeo', 'login', 'manage_passkeys', 'two_factor', 'change_password', 'close_account'];

    private array $hits = [];
    private array $counts = [];
    private array $pages = [];
    private array $languages = [];
    private array $matched = [];
    private array $embedded = [];
    private int $external = 0;
    private int $unclear = 0;

    public function __construct(
        private readonly Connection $db,
        private readonly ContentService $content,
        private readonly Config $config,
        private readonly Access $access,
        #[Autowire(service: 'contao.routing.page_router')]
        private readonly RequestMatcherInterface $router,
        #[Autowire(service: 'contao.routing.page_404_router')]
        private readonly RequestMatcherInterface $fallbackRouter,
        #[Autowire(service: 'router.default')]
        private readonly RequestMatcherInterface $appRouter,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        #[Autowire('%contao.web_dir%')]
        private readonly string $webDir,
    ) {
    }

    /** @param int|null $pageId nur diese Seite und ihre Unterseiten */
    public function run(int|null $pageId): array
    {
        $this->hits = $this->counts = $this->matched = $this->languages = $this->embedded = [];
        $this->external = $this->unclear = 0;
        $this->pages = $this->db->fetchAllAssociativeIndexed('SELECT id AS k, tl_page.* FROM tl_page WHERE tstamp>0 ORDER BY sorting');

        if ($pageId && !isset($this->pages[$pageId])) {
            throw new ToolError('Die Seite '.$pageId.' gibt es nicht.');
        }

        $pages = array_filter($this->pages, fn ($p) => $this->inScope((int) $p['id'], $pageId));
        $visiblePages = array_filter($pages, fn ($p) => $this->isLive($p) && $this->isLive($this->root((int) $p['id'])));
        $parents = ['tl_article' => [], 'tl_news' => [], 'tl_calendar_events' => []];
        $this->expired('page', $pages);

        // Artikel
        $filled = [];

        foreach ($this->db->iterateAssociative('SELECT * FROM tl_article WHERE tstamp>0') as $row) {
            if (!isset($visiblePages[$row['pid']])) {
                continue;
            }

            $this->expired('article', [$row]);

            if ($this->isLive($row)) {
                $filled[$row['pid']] = true;
                $parents['tl_article'][$row['id']] = $this->root((int) $row['pid']);
                $this->count('artikel');
                $row['showTeaser'] && $this->text('article', $row, (string) $row['teaser'], $parents['tl_article'][$row['id']]);
            }
        }

        foreach ($visiblePages as $id => $page) {
            $this->count('seiten');
            'regular' === $page['type'] && !isset($filled[$id]) && $this->hit('fehler', 'seiten_ohne_artikel', 'page', $page);
            'forward' === $page['type'] && $page['jumpTo'] && $this->target('page', $page, 'page', (string) $page['jumpTo'], 'Weiterleitung auf Seite '.$page['jumpTo']);
            'redirect' === $page['type'] && $this->address('page', $page, (string) $page['url'], $this->root($id));
        }

        // Nachrichten und Termine gehören zu keiner bestimmten Seite
        if (!$pageId) {
            foreach (['news' => 'tl_news_archive', 'event' => 'tl_calendar'] as $type => $archives) {
                if (!isset(Schema::types()[$type])) {
                    continue;
                }

                $table = Schema::TYPES[$type]['table'];
                $jumpTo = $this->db->fetchAllKeyValue("SELECT id, jumpTo FROM $archives");

                foreach ($this->db->iterateAssociative("SELECT * FROM $table WHERE tstamp>0") as $row) {
                    $this->expired($type, [$row]);

                    if (!$this->isLive($row)) {
                        continue;
                    }

                    $root = isset($this->pages[$jumpTo[$row['pid']] ?? 0]) ? $this->root((int) $jumpTo[$row['pid']]) : [];
                    $parents[$table][$row['id']] = $root;
                    $this->count('news' === $type ? 'nachrichten' : 'termine');
                    $this->text($type, $row, (string) $row['teaser'], $root);
                    $row['addImage'] && $this->images($type, $row, [$row['singleSRC']], $root);
                    $row['addEnclosure'] && $this->files($type, $row, StringUtil::deserialize($row['enclosure'], true));

                    match ($row['source']) {
                        'internal' => $this->target($type, $row, 'page', (string) $row['jumpTo'], 'Weiterleitung auf Seite '.$row['jumpTo']),
                        'article' => $this->target($type, $row, 'article', (string) $row['articleId'], 'Weiterleitung auf Artikel '.$row['articleId']),
                        'external' => $this->address($type, $row, (string) $row['url'], $root),
                        default => null,
                    };
                }
            }
        }

        $seen = $parents['tl_article'];

        // Inhaltselemente, danach die darin verschachtelten und die eingebundenen Artikel
        while (array_filter($parents)) {
            $next = [];

            foreach ($parents as $table => $ids) {
                foreach (array_chunk(array_keys($ids), 500) as $chunk) {
                    foreach ($this->db->iterateAssociative('SELECT * FROM tl_content WHERE tstamp>0 AND ptable='.$this->db->quote($table).' AND pid IN ('.implode(',', array_map('intval', $chunk)).') ORDER BY pid, sorting') as $row) {
                        $this->expired('content', [$row]);

                        if ($this->isLive($row)) {
                            $next[$row['id']] = $ids[$row['pid']];
                            $this->count('inhaltselemente');
                            $this->element($row, $ids[$row['pid']]);
                        }
                    }
                }
            }

            $parents = ['tl_content' => $next, 'tl_article' => array_diff_key($this->embedded, $seen)];
            $seen += $this->embedded;
        }

        $unchecked = $this->counts['elemente'] ?? [];
        unset($this->counts['elemente']);
        arsort($unchecked);

        return [
            'geprueft' => $this->counts,
            'fehler' => (object) ($this->hits['fehler'] ?? []),
            'hinweise' => (object) ($this->hits['hinweise'] ?? []),
            'nicht_geprueft' => array_filter(['elemente' => $unchecked, 'links_auf_andere_websites' => $this->external, 'nicht_zuordenbare_links' => $this->unclear])
                + ['ausserdem' => 'Module, Templates und Formulare'.($pageId ? ', Nachrichten und Termine' : '')],
            'hinweis' => 'Geprüft wird nur, was Besucher sehen. Ohne Alternativtext dürfen reine Schmuckbilder bleiben.',
        ];
    }

    private function element(array $row, array $root): void
    {
        $type = $row['type'];

        foreach (self::TEXTS[$type] ?? [] as $field) {
            $value = StringUtil::deserialize($row[$field]);

            if (\is_array($value)) {
                array_walk_recursive($value, fn ($v) => $this->text('content', $row, (string) $v, $root));
            } else {
                $this->text('content', $row, (string) $value, $root);
            }
        }

        $known = isset(self::TEXTS[$type]) || \in_array($type, self::HARMLESS, true);

        if ($theme = ThemeElement::fields('tl_content', $type)) {
            $known = true;

            foreach (ThemeElement::leaves($theme, ThemeElement::data($row)) as [$dca, $value]) {
                if ('fileTree' === $dca['inputType']) {
                    ($uuids = array_filter(StringUtil::deserialize($value, true))) && $this->images('content', $row, $uuids, $root);
                } elseif ('url' === ($dca['eval']['rgxp'] ?? '')) {
                    $this->address('content', $row, (string) $value, $root);
                } elseif (\is_string($value)) {
                    $this->text('content', $row, $value, $root);
                }
            }
        }

        if (\array_key_exists($type, self::WITH_IMAGE)) {
            $known = true;

            if (null === self::WITH_IMAGE[$type] || $row[self::WITH_IMAGE[$type]]) {
                $this->images('content', $row, [$row['singleSRC']], $root);

                if ($row['overwriteMeta']) {
                    $this->text('content', $row, (string) $row['caption'], $root);
                    $this->address('content', $row, (string) $row['imageUrl'], $root);
                }
            }
        }

        match ($type) {
            'hyperlink' => $this->address('content', $row, (string) $row['url'], $root),
            'gallery' => $row['useHomeDir'] || $this->images('content', $row, StringUtil::deserialize($row['multiSRC'], true), $root, (bool) $row['metaIgnore']),
            'downloads' => $row['useHomeDir'] || $this->files('content', $row, StringUtil::deserialize($row['multiSRC'], true)),
            'download' => $this->files('content', $row, [$row['singleSRC']]),
            'player' => $this->files('content', $row, StringUtil::deserialize($row['playerSRC'], true)),
            'teaser' => $this->target('content', $row, 'article', (string) $row['article'], 'Teaser zu Artikel '.$row['article']),
            'article' => $this->embed($row, $root),
            'form', 'module' => null,
            default => $known || $this->counts['elemente'][$type] = ($this->counts['elemente'][$type] ?? 0) + 1,
        };
    }

    /** Eingebundene Artikel erscheinen auch dann, wenn ihre eigene Seite nicht veröffentlicht ist. */
    private function embed(array $row, array $root): void
    {
        $article = $this->db->fetchAssociative('SELECT * FROM tl_article WHERE id=?', [$row['articleAlias']]);

        if ($article && $this->isLive($article)) {
            $this->embedded[$article['id']] = $root;
        } else {
            $this->hit('fehler', 'links', 'content', $row, ['link' => 'Eingebundener Artikel '.$row['articleAlias'], 'problem' => $article ? 'Artikel ist nicht veröffentlicht' : 'Artikel gibt es nicht']);
        }
    }

    // ---------------------------------------------------------------- Links

    private function text(string $type, array $row, string $text, array $root): void
    {
        // Contao speichert geschweifte Klammern je nach Feld kodiert
        $text = str_replace(['&#123;', '&#125;'], ['{', '}'], $text);
        $this->tags($type, $row, $text);

        if (preg_match_all('/\s(?:href|src)\s*=\s*(["\'])(.*?)\1/is', $text, $m)) {
            foreach ($m[2] as $url) {
                $this->address($type, $row, $url, $root, false);
            }
        }

        if (preg_match_all('/<img\b(?:"[^"]*"|\'[^\']*\'|[^"\'>])*>/i', $text, $m)) {
            foreach ($m[0] as $img) {
                if (!preg_match('/\salt\s*=/i', $img)) {
                    $this->hit('hinweise', 'bilder_ohne_alternativtext', $type, $row, ['dateien' => ['Bild im Text']]);
                }
            }
        }
    }

    private function tags(string $type, array $row, string $text): void
    {
        preg_match_all(self::TAGS, $text, $m, PREG_SET_ORDER);

        foreach ($m as [, $tag, $value]) {
            $kind = explode('_', strtolower($tag))[0];
            $value = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5));
            $label = '{{'.$tag.'::'.$value.'}}';

            if (\in_array($kind, ['file', 'image', 'picture', 'figure'], true)) {
                if (Validator::isStringUuid($value)) {
                    $this->fileReachable(FilesModel::findByUuid($value)?->path) || $this->hit('fehler', 'links', $type, $row, ['link' => $label, 'problem' => 'Datei fehlt']);
                } elseif (str_starts_with($value, 'files/')) {
                    $this->fileReachable($value) || $this->hit('fehler', 'links', $type, $row, ['link' => $label, 'problem' => 'Datei fehlt']);
                }
            } elseif (!('link' === $kind && \in_array($value, ['login', 'back', 'http', 'https'], true))) {
                $this->target($type, $row, 'link' === $kind ? 'page' : $kind, $value, $label);
            }
        }
    }

    /** Gibt es das Ziel, und können Besucher es sehen? */
    private function target(string $type, array $row, string $kind, string $value, string $label): void
    {
        if (!$def = Schema::types()[$kind] ?? null) {
            ++$this->unclear;

            return;
        }

        $found = $this->db->fetchAllAssociative("SELECT * FROM {$def['table']} WHERE ".(ctype_digit($value) ? 'id=?' : 'alias=?'), [$value]);
        $live = array_filter($found, fn ($t) => $this->isLive($t) && match ($kind) {
            'page' => $this->isLive($this->root((int) $t['id'])),
            'article' => $this->isLive($this->pages[$t['pid']] ?? []) && $this->isLive($this->root((int) $t['pid'])),
            default => true,
        });

        if (!$live) {
            $this->hit('fehler', 'links', $type, $row, ['link' => $label, 'problem' => $found ? 'Ziel ist nicht veröffentlicht' : 'Ziel gibt es nicht']);
        }
    }

    private function address(string $type, array $row, string $url, array $root, bool $withTags = true): void
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5));
        // So speichert Contao Links auf Dateien der eigenen Website
        $url = preg_replace('~^\{\{env::(?:base_path|path)(?:\|\w+)*\}\}/?~', '/', $url);

        if (str_contains($url, '{{')) {
            $withTags && $this->tags($type, $row, $url);

            return;
        }

        if ('' === $url || '#' === $url[0] || '?' === $url[0]) {
            return;
        }

        $base = parse_url($this->config->baseUrl());
        $host = $base['host'].(isset($base['port']) ? ':'.$base['port'] : '');
        $own = array_filter(array_map('strtolower', [$host, ...array_column(array_filter($this->pages, static fn ($p) => !$p['pid']), 'dns')]));
        $target = $root['dns'] ?? '' ?: $host;

        if (preg_match('~^(?:https?:)?//([^/?#]+)([^?#]*)~i', $url, $m)) {
            if (!\in_array($target = strtolower($m[1]), $own, true)) {
                ++$this->external;

                return;
            }

            $path = $m[2] ?: '/';
        } elseif (preg_match('/^[a-z][a-z0-9+.-]*:/i', $url)) {
            return;
        } else {
            $path = preg_replace('/[?#].*$/s', '', $url);
        }

        $path = rawurldecode($path);

        if (preg_match('~^/?files/~', $path)) {
            $this->fileReachable($path) || $this->hit('fehler', 'links', $type, $row, ['link' => $url, 'problem' => 'Datei fehlt']);
        } elseif ('/' !== ($path[0] ?? '') || preg_match('~^/(_?contao|assets|bundles|system|share)(/|$)~', $path) || str_contains($path, '..')) {
            ++$this->unclear;
        } elseif (!$this->pageExists($target, $path)) {
            $this->hit('fehler', 'links', $type, $row, ['link' => $url, 'problem' => 'Unter dieser Adresse gibt es keine veröffentlichte Seite']);
        }
    }

    /** Fragt Contaos eigene Seitenzuordnung, ohne die Adresse aufzurufen. */
    private function pageExists(string $host, string $path): bool
    {
        return $this->matched[$host.$path] ??= (function () use ($host, $path): bool {
            if ('/' === $path || file_exists($this->webDir.$path)) {
                return true;
            }

            foreach (['https', 'http'] as $scheme) {
                $request = Request::create($scheme.'://'.$host.implode('/', array_map('rawurlencode', explode('/', $path))));

                foreach ([$this->router, $this->appRouter, $this->fallbackRouter] as $router) {
                    try {
                        $route = (string) ($router->matchRequest($request)['_route'] ?? '');

                        // Der Ersatz kennt zu jeder Adresse etwas; gültig ist nur die Weiterleitung auf die Fassung mit Sprachkürzel
                        if ($router !== $this->fallbackRouter || str_ends_with($route, '.locale')) {
                            return true;
                        }
                    } catch (ResourceNotFoundException) {
                    } catch (\Throwable) {
                        ++$this->unclear;

                        return true;
                    }
                }
            }

            return false;
        })();
    }

    // ---------------------------------------------------------------- Dateien

    private function fileExists(string|null $path): bool
    {
        $path = Path::canonicalize(ltrim((string) $path, '/'));

        return str_starts_with($path, 'files/') && file_exists($this->projectDir.'/'.$path);
    }

    /** Für Links: Über gesperrte Ordner verrät die Prüfung auch nicht, welche Dateien es dort gibt. */
    private function fileReachable(string|null $path): bool
    {
        if ($path && !FileGuard::isAllowed(Path::canonicalize(ltrim($path, '/')))) {
            ++$this->unclear;

            return true;
        }

        return $this->fileExists($path);
    }

    /** @return list<FilesModel> die vorhandenen Dateien, Ordner aufgelöst */
    private function files(string $type, array $row, array $uuids): array
    {
        $out = [];
        $missing = 0;

        foreach ($uuids as $uuid) {
            $file = $uuid ? FilesModel::findByUuid($uuid) : null;

            if (!$file || !$this->fileExists($file->path)) {
                ++$missing;
            } elseif ('folder' === $file->type) {
                array_push($out, ...(FilesModel::findBy(['pid=?', "type='file'"], [$file->uuid])?->getModels() ?? []));
            } else {
                $out[] = $file;
            }
        }

        if ($missing || !$uuids) {
            $this->hit('fehler', 'bilder', $type, $row, ['problem' => $uuids ? $missing.' Datei(en) fehlen' : 'Keine Datei ausgewählt']);
        }

        return $out;
    }

    private function images(string $type, array $row, array $uuids, array $root, bool $onlyWithTexts = false): void
    {
        $without = [];

        foreach ($this->files($type, $row, $uuids) as $file) {
            if (!\in_array(strtolower($file->extension), self::IMAGES, true) || ($row['overwriteMeta'] ?? false) && '' !== trim((string) $row['alt'])) {
                continue;
            }

            $meta = StringUtil::deserialize($file->meta, true);
            // Wie Contao: Es zählt die erste Sprache, für die überhaupt etwas eingetragen ist
            $texts = $root ? array_values(array_filter(array_map(static fn ($l) => $meta[$l] ?? null, $this->languages($root)), 'is_array'))[0] ?? null : array_merge([], ...array_values(array_filter($meta, 'is_array')));

            if ($onlyWithTexts && !$texts) {
                continue;
            }

            if ('' === trim((string) ($texts['alt'] ?? '')) && FileGuard::isAllowed($file->path)) {
                $without[] = $file->path;
            }
        }

        if ($without) {
            $this->hit('hinweise', 'bilder_ohne_alternativtext', $type, $row, ['dateien' => \array_slice($without, 0, 10)] + (\count($without) > 10 ? ['weitere_dateien' => \count($without) - 10] : []));
        }
    }

    private function languages(array $root): array
    {
        return $this->languages[$root['id']] ??= (function () use ($root): array {
            $fallback = array_column(array_filter($this->pages, static fn ($p) => !$p['pid'] && $p['fallback'] && $p['dns'] === $root['dns']), 'language');
            $all = [];

            foreach ([$root['language'], ...$fallback] as $language) {
                array_push($all, str_replace('-', '_', $language), $language);
            }

            return array_values(array_unique($all));
        })();
    }

    // ---------------------------------------------------------------- Hilfen

    private function isLive(array $row): bool
    {
        $on = \array_key_exists('invisible', $row) ? !$row['invisible'] : (bool) ($row['published'] ?? false);

        return $on && (!$row['start'] || $row['start'] <= time()) && (!$row['stop'] || $row['stop'] > time());
    }

    private function root(int $id): array
    {
        for ($i = 0; $i < 50 && isset($this->pages[$id]); ++$i) {
            if (!$this->pages[$id]['pid']) {
                return $this->pages[$id];
            }

            $id = (int) $this->pages[$id]['pid'];
        }

        return [];
    }

    private function inScope(int $id, int|null $pageId): bool
    {
        for ($i = 0; $pageId && $i < 50 && $id !== $pageId; ++$i) {
            if (!$id = (int) ($this->pages[$id]['pid'] ?? 0)) {
                return false;
            }
        }

        return true;
    }

    private function expired(string $type, array $rows): void
    {
        foreach ($rows as $row) {
            if ($row['stop'] && $row['stop'] <= time() && $this->isLive(['start' => '', 'stop' => ''] + $row)) {
                $this->hit('hinweise', 'abgelaufen', $type, $row, ['bis' => date('Y-m-d H:i', (int) $row['stop'])]);
            }
        }
    }

    private function count(string $what): void
    {
        $this->counts[$what] = ($this->counts[$what] ?? 0) + 1;
    }

    private function hit(string $group, string $kind, string $type, array $row, array $details = []): void
    {
        // Nur melden, was der Benutzer in Contao auch sehen darf
        if (!$this->access->isAdmin() && !$this->content->canRead($type, $row)) {
            return;
        }

        $list = &$this->hits[$group][$kind];
        $list ??= ['anzahl' => 0, 'eintraege' => []];

        if (++$list['anzahl'] <= self::MAX_HITS) {
            $list['eintraege'][] = $this->content->label($type, $row) + $details;
        }
    }
}
