<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Contao\BackendUser;
use Contao\Controller;
use Contao\CoreBundle\Csrf\ContaoCsrfTokenManager;
use Contao\CoreBundle\Exception\AccessDeniedException;
use Contao\CoreBundle\Exception\ResponseException;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\DataContainer;
use Contao\Input;
use Contao\Model;
use Contao\Model\Registry;
use Contao\StringUtil;
use Contao\System;
use Contao\Versions;
use Contao\Widget;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Contao\CoreBundle\Session\Attribute\ArrayAttributeBag;

/** Lesen und Ändern von Datensätzen. Jede Änderung läuft in einer Transaktion: ganz oder gar nicht. */
final class ContentService
{
    private Session|null $session = null;
    private BackendUser|null $user = null;
    private string $locale = 'en';

    /** @var array<string, array<int, bool>> */
    private array $allowedByCallbacks = [];

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly Connection $db,
        private readonly ContaoCsrfTokenManager $csrf,
        private readonly TokenStorageInterface $tokenStorage,
        #[Autowire(service: 'contao.security.backend_user_provider')]
        private readonly UserProviderInterface $userProvider,
        #[Autowire(service: 'contao.security.user_checker')]
        private readonly UserCheckerInterface $userChecker,
        private readonly ContentUrlGenerator $urls,
        private readonly UrlGeneratorInterface $router,
        #[Autowire(service: 'uri_signer')]
        private readonly UriSigner $signer,
        #[Autowire('%contao.preview_script%')]
        private readonly string $previewScript,
        private readonly Config $config,
        private readonly Access $access,
        private readonly References $references,
    ) {
    }

    /** Meldet den Benutzer für diese eine Anfrage an. Prüft jedes Mal, ob er noch aktiv ist und Claude nutzen darf. */
    public function login(int $userId, string $credentials): void
    {
        $user = $this->activeUser($userId, $credentials);

        // Im Versionsverlauf und Protokoll ist damit erkennbar, was über Claude geändert wurde.
        $user->username .= ' (Claude)';
        $this->user = $user;

        $this->session = new Session(new MockArraySessionStorage());
        foreach (['contao_backend' => '_contao_be_attributes', 'contao_frontend' => '_contao_fe_attributes'] as $name => $key) {
            $bag = new ArrayAttributeBag($key);
            $bag->setName($name);
            $this->session->registerBag($bag);
        }

        $this->tokenStorage->setToken(new UsernamePasswordToken($user, 'contao_backend', $user->getRoles()));
        $this->locale = $user->language ?: 'en';
        $GLOBALS['TL_LANGUAGE'] = str_replace('_', '-', $this->locale);
        $this->inBackend([], [], static function (): void {
            System::loadLanguageFile('default');
        });
    }

    /** Konto noch aktiv, für Claude freigegeben und mit unverändertem Passwort und zweitem Faktor? */
    public function activeUser(int $userId, string $credentials): BackendUser
    {
        $this->framework->initialize();
        $denied = 'Der Benutzer darf den Claude-Zugang nicht mehr nutzen. Bitte neu verbinden.';
        $username = $this->db->fetchOne('SELECT username FROM tl_user WHERE id=?', [$userId]) ?: throw new ToolError($denied);

        try {
            $user = $this->userProvider->loadUserByIdentifier($username);
            $this->userChecker->checkPreAuth($user);
        } catch (AuthenticationException) {
            throw new ToolError($denied);
        }

        if (!$user instanceof BackendUser || !$this->access->allows($user, 'connect') || ($this->config->require2fa && !$user->useTwoFactor) || !hash_equals($this->config->credentials($user), $credentials)) {
            throw new ToolError($denied);
        }

        return $user;
    }

    public function userId(): int
    {
        return (int) $this->user?->id;
    }

    // ---------------------------------------------------------------- Lesen

    public function overview(): array
    {
        $types = Schema::types();
        $count = fn (string $type, string $child): array => !isset($types[$type]) ? [] : array_map(fn ($r) => [
            'id' => (int) $r['id'], 'title' => $r['title'], 'anzahl' => (int) $this->db->fetchOne("SELECT COUNT(*) FROM {$types[$child]['table']} WHERE pid=?", [$r['id']]),
        ], $this->readable($type));
        $names = fn (string $type, string $field = 'title', string $where = ''): array => !isset($types[$type]) ? [] : array_map(static fn ($r) => ['id' => (int) $r['id'], $field => $r[$field]], $this->readable($type, $where));
        $overview = [
            'startpunkte' => array_map(static fn ($r) => array_filter(['id' => (int) $r['id'], 'title' => $r['title'], 'language' => $r['language'], 'domain' => $r['dns'], 'urlPrefix' => $r['urlPrefix'], 'published' => (int) $r['published']], static fn ($v) => null !== $v && '' !== $v), $this->readable('page', 'pid=0')),
            'nachrichtenarchive' => $count('news_archive', 'news'),
            'kalender' => $count('calendar', 'event'),
            'faq_kategorien' => $count('faq_category', 'faq'),
            'newsletter' => !isset($types['newsletter_channel']) ? [] : array_map(fn ($r) => ['id' => (int) $r['id'], 'title' => $r['title'], ...$this->subscribers((int) $r['id'])], $this->readable('newsletter_channel')),
            'formulare' => $names('form'),
            'benachrichtigungen' => $names('notification', 'title', "type='core_form'"),
            'themes' => $names('theme', 'name'),
            'typen' => array_map(static fn ($d) => $d['label'], $types),
            'zugang' => [
                'benutzer' => $this->db->fetchOne('SELECT username FROM tl_user WHERE id=?', [$this->userId()]),
                'administrator' => $this->access->isAdmin(),
                'darf' => array_values(array_filter(Access::RIGHTS, $this->access->can(...))),
            ],
        ];

        if (!$this->access->isAdmin()) {
            $mounts = array_filter(array_map(intval(...), (array) $this->user->pagemounts));
            $overview['zugang'] += [
                'seiten' => $mounts ? $this->db->fetchAllAssociative('SELECT id, title, type FROM tl_page WHERE id IN ('.implode(',', $mounts).') ORDER BY sorting') : [],
                'ordner' => array_values((array) $this->user->filemounts),
                'hinweis' => 'Es gelten die Contao-Rechte dieses Benutzers. Was fehlt, ist für ihn nicht freigegeben.',
            ];
        }

        // Contao speichert manche Zeichen kodiert, z. B. Klammern
        array_walk_recursive($overview, static function (&$v): void {
            \is_string($v) && $v = StringUtil::revertInputEncoding($v);
        });

        return $overview;
    }

    /** Alle Einträge eines Typs, die der Benutzer sehen darf. */
    private function readable(string $type, string $where = ''): array
    {
        $def = Schema::type($type);
        $rows = $this->db->fetchAllAssociative("SELECT * FROM {$def['table']} WHERE tstamp>0".($where ? " AND $where" : '').' ORDER BY '.($def['sorted'] ? 'sorting, id' : $def['title'].', id'));

        return array_values(array_filter($rows, fn ($row) => $this->canRead($type, $row)));
    }

    /** Nur Zahlen. Die Adressen der Empfänger sind über Claude nicht erreichbar. */
    private function subscribers(int $channel): array
    {
        $active = (int) $this->db->fetchOne('SELECT COUNT(*) FROM tl_newsletter_recipients WHERE pid=? AND active=1', [$channel]);

        return ['abonnenten_aktiv' => $active, 'abonnenten_inaktiv' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM tl_newsletter_recipients WHERE pid=?', [$channel]) - $active];
    }

    /**
     * Darf der Benutzer diesen Eintrag sehen? Die Contao-Bundles entscheiden das über Voter. Viele andere Erweiterungen
     * prüfen in einem onload_callback, der beim Öffnen des Eintrags läuft.
     */
    public function canRead(string $type, array $row): bool
    {
        $def = Schema::type($type);
        $parentType = null;

        if ('content' === $type) {
            // Elemente gehören zu ihrem Elterneintrag. Ist dessen Tabelle nicht freigegeben, gilt das auch für sie, sogar für Administratoren.
            $parentType = Schema::byTable($row['ptable'] ?: 'tl_article');

            if (null === $parentType) {
                return false;
            }
        } elseif (($def['extension'] ?? false) && $def['parents'] && !$def['tree']) {
            // Die Rechte hängen meist am übergeordneten Eintrag, z. B. an der Sammlung oder am Archiv
            $parentType = $def['parents'][0];
        }

        if ($this->access->isAdmin()) {
            return true;
        }

        if (!$this->access->read($def['table'], $row)) {
            return false;
        }

        if (null !== $parentType && (int) ($row['pid'] ?? 0) > 0) {
            $above = $this->db->fetchAssociative('SELECT * FROM '.Schema::type($parentType)['table'].' WHERE id=?', [$row['pid']]);

            if (!$above || !$this->canRead($parentType, $above)) {
                return false;
            }
        }

        if (!($def['extension'] ?? false)) {
            return true;
        }

        return $this->allowedByCallbacks[$def['table']][$row['id']] ??= (function () use ($def, $row): bool {
            try {
                return $this->inBackend(['do' => $def['do'], 'table' => $def['table'], 'act' => 'show', 'id' => (int) $row['id']], [], function () use ($def, $row): bool {
                    $this->load($def['table']);
                    new McpTable($def['table']);
                    $root = $GLOBALS['TL_DCA'][$def['table']]['list']['sorting']['root'] ?? null;

                    if (!\is_array($root)) {
                        return true;
                    }

                    // In Bäumen gilt eine Freigabe auch für alles darunter
                    $root = array_map(intval(...), $root);
                    $id = (int) $row['id'];

                    for ($i = 0; $id > 0 && $i < 50; ++$i) {
                        if (\in_array($id, $root, true)) {
                            return true;
                        }

                        $id = $def['tree'] ? (int) $this->db->fetchOne("SELECT pid FROM {$def['table']} WHERE id=?", [$id]) : 0;
                    }

                    return false;
                });
            } catch (ToolError|ResponseException) {
                return false;
            }
        })();
    }

    public function list(string $type, int|null $parent, string|null $parentType, int $limit, int $offset, bool|null $published = null, array $filter = [], string|null $sort = null): array
    {
        $def = Schema::type($type);
        $where = ['tstamp>0'];
        $params = [];

        if ($def['parents']) {
            if (null === $parent && !($def['tree'] ?? false)) {
                throw new ToolError(\sprintf('Für %s bitte parent_id angeben (%s).', $def['label'], implode(' oder ', $def['parents'])));
            }

            $where[] = 'pid=?';
            $params[] = $parent ?? 0;

            if ('content' === $type) {
                $where[] = 'ptable=?';
                $params[] = $this->parentTable($type, $parentType);
            }
        }

        if ($parent && $def['parents']) {
            $this->row('content' === $type ? $parentType : $def['parents'][0], $parent);
        }

        if (null !== $published) {
            if (!$def['live']) {
                throw new ToolError($def['label'].' kennt kein Veröffentlichen.');
            }

            $where[] = $this->isTrue(ltrim($def['live'], '!'), $published !== str_starts_with($def['live'], '!'));
        }

        foreach ($filter as $field => $value) {
            $where[] = $this->condition($def['table'], (string) $field, $value, $params);
        }

        $where = implode(' AND ', $where);
        $order = null !== $sort ? $this->column($def['table'], ltrim($sort, '-')).(str_starts_with($sort, '-') ? ' DESC' : '').', id' : match ($type) {
            'news' => 'date DESC, id DESC',
            'event' => 'startTime DESC, id DESC',
            default => $def['sorted'] ? 'sorting, id' : $def['title'].', id',
        };

        if (!$this->access->isAdmin()) {
            return $this->listReadable($type, "SELECT * FROM {$def['table']} WHERE $where ORDER BY $order", $params, min(100, max(1, $limit)), max(0, $offset));
        }

        $total = (int) $this->db->fetchOne("SELECT COUNT(*) FROM {$def['table']} WHERE $where", $params);
        $rows = $this->db->fetchAllAssociative("SELECT * FROM {$def['table']} WHERE $where ORDER BY $order LIMIT ".min(100, max(1, $limit)).' OFFSET '.max(0, $offset), $params);

        return ['anzahl_gesamt' => $total, 'eintraege' => array_map(fn ($r) => $this->summary($type, $r), $rows)];
    }

    /** Spaltenname für Filter und Sortierung. Nur Felder, die Claude auch lesen darf. */
    private function column(string $table, string $field): string
    {
        $dca = $this->inBackend(['do' => '', 'table' => $table], [], function () use ($table, $field): array|null {
            $this->load($table);

            return Schema::isBlocked($table, $field) ? null : $GLOBALS['TL_DCA'][$table]['fields'][$field] ?? null;
        });

        if (!isset($dca['sql'])) {
            throw new ToolError($field.': Danach lässt sich hier nicht filtern oder sortieren.');
        }

        return $this->db->quoteIdentifier($field);
    }

    private function isTrue(string $field, bool $yes): string
    {
        $column = $this->db->quoteIdentifier($field);

        return $yes ? "$column='1'" : "COALESCE($column,'')!='1'";
    }

    private function condition(string $table, string $field, mixed $value, array &$params): string
    {
        $column = $this->column($table, $field);

        if (\is_bool($value)) {
            return $this->isTrue($field, $value);
        }

        // Ein Tag umfasst alle Uhrzeiten, denn z. B. Nachrichten speichern beides zusammen
        if (\is_string($value) && 'date' === ($GLOBALS['TL_DCA'][$table]['fields'][$field]['eval']['rgxp'] ?? null)) {
            $value = ['from' => $value, 'to' => $value];
        }

        if (\is_scalar($value)) {
            $params[] = $this->stored($table, $field, $value);

            return "$column=?";
        }

        if (!\is_array($value) || !$value || array_diff(array_keys($value), ['contains', 'from', 'to']) || array_filter($value, static fn ($v) => !\is_scalar($v) || \is_bool($v))) {
            throw new ToolError($field.': Erlaubt sind ein Wert, {"contains": …} oder {"from": …, "to": …}.');
        }

        $parts = [];

        foreach ($value as $kind => $v) {
            $params[] = 'contains' === $kind ? '%'.addcslashes((string) $v, '%_\\').'%' : $this->stored($table, $field, $v, 'to' === $kind);
            $parts[] = $column.['contains' => ' LIKE ?', 'from' => '>=?', 'to' => '<=?'][$kind];
        }

        return implode(' AND ', $parts);
    }

    /** Datumsangaben liegen in der Datenbank als Zeitstempel. */
    private function stored(string $table, string $field, mixed $value, bool $endOfDay = false): mixed
    {
        $rgxp = $GLOBALS['TL_DCA'][$table]['fields'][$field]['eval']['rgxp'] ?? null;
        $format = ['date' => 'Y-m-d', 'datim' => 'Y-m-d H:i'][$rgxp] ?? null;

        if (!$format) {
            return $value;
        }

        $date = \DateTimeImmutable::createFromFormat('!'.$format, (string) $value);

        if (!$date || $date->format($format) !== (string) $value) {
            throw new ToolError(\sprintf('%s: Bitte als %s angeben.', $field, 'date' === $rgxp ? 'JJJJ-MM-TT' : 'JJJJ-MM-TT HH:MM'));
        }

        return ($endOfDay && 'date' === $rgxp ? $date->setTime(23, 59, 59) : $date)->getTimestamp();
    }

    /** Wie list(), überspringt aber, was der Benutzer in Contao nicht sieht. */
    private function listReadable(string $type, string $sql, array $params, int $limit, int $offset): array
    {
        $out = [];
        $seen = 0;

        foreach ($this->db->iterateAssociative($sql, $params) as $row) {
            if (!$this->canRead($type, $row) || $seen++ < $offset) {
                continue;
            }

            if (\count($out) === $limit) {
                return ['weitere' => true, 'eintraege' => $out];
            }

            $out[] = $this->summary($type, $row);
        }

        return ['weitere' => false, 'eintraege' => $out];
    }

    public function search(string $query, array $types, int $limit): array
    {
        $words = array_slice(array_filter(preg_split('/\s+/u', trim($query))), 0, 6);

        if (!$words) {
            throw new ToolError('Bitte einen Suchbegriff angeben.');
        }

        $fields = [
            'page' => ['title', 'alias', 'pageTitle', 'description'], 'article' => ['title', 'alias', 'teaser'],
            'content' => ['headline', 'text', 'html', 'alt', 'caption', 'linkTitle', 'url', 'rsce_data'], 'news' => ['headline', 'alias', 'teaser', 'subheadline'],
            'event' => ['title', 'alias', 'teaser', 'location', 'address'], 'form' => ['title'], 'form_field' => ['label', 'name', 'text'], 'module' => ['name', 'headline', 'rsce_data'],
            'faq' => ['question', 'alias', 'answer'], 'newsletter' => ['subject', 'content', 'text'],
        ];
        $out = [];

        foreach ($types ?: array_intersect(['page', 'article', 'content', 'news', 'event', 'faq'], array_keys(Schema::types())) as $type) {
            $def = Schema::type($type);
            $columns = array_intersect($fields[$type] ?? $this->textFields($def), array_keys($this->db->createSchemaManager()->listTableColumns($def['table'])) ?: []);
            $columns = $columns ?: [$def['title']];
            $and = $params = [];

            foreach ($words as $word) {
                // Contao speichert manche Zeichen kodiert, deshalb beide Schreibweisen suchen
                $variants = array_unique([$word, StringUtil::specialchars($word), htmlentities($word, ENT_NOQUOTES)]);
                $or = [];

                foreach ($columns as $column) {
                    foreach ($variants as $variant) {
                        $or[] = "`$column` LIKE ?";
                        $params[] = '%'.addcslashes('rsce_data' === $column ? trim(json_encode($variant), '"') : $variant, '%_\\').'%';
                    }
                }

                $and[] = '('.implode(' OR ', $or).')';
            }

            $left = min(50, max(1, $limit));

            foreach ($this->db->iterateAssociative("SELECT * FROM {$def['table']} WHERE tstamp>0 AND ".implode(' AND ', $and).' ORDER BY id DESC', $params) as $row) {
                if (!$this->canRead($type, $row)) {
                    continue;
                }

                $out[] = ['type' => $type] + $this->summary($type, $row) + ['ort' => $this->trail($def['table'], $row)];

                if (0 === --$left) {
                    break;
                }
            }
        }

        return $out;
    }

    /** Durchsuchbare Textfelder einer Erweiterungstabelle. */
    private function textFields(array $def): array
    {
        if (!($def['extension'] ?? false)) {
            return [$def['title']];
        }

        $fields = $GLOBALS['TL_DCA'][$def['table']]['fields'] ?? [];

        return array_keys(array_filter($fields, static fn ($dca, $field) => !Schema::isBlocked($def['table'], $field) && \in_array($dca['inputType'], ['text', 'textarea'], true), ARRAY_FILTER_USE_BOTH)) ?: [$def['title']];
    }

    public function get(string $type, int $id): array
    {
        $def = Schema::type($type);
        $row = $this->row($type, $id);
        $result = ['type' => $type, 'id' => $id, 'version' => $this->fingerprint($row), 'ort' => $this->trail($def['table'], $row)];

        if ($def['live']) {
            $result['veroeffentlicht'] = $this->isLive($def, $row);
        }

        if ($url = $this->url($type, $id)) {
            $result['url'] = $url;
        }

        $result['felder'] = $this->readFields($type, $id);
        $other = $this->otherFields($type, $id);
        $other && $result['nur_im_backend'] = $other;
        'newsletter_channel' === $type && $result += $this->subscribers($id);
        $children = [];

        foreach (Schema::types() as $child => $childDef) {
            if (!\in_array($type, $childDef['parents'], true) || 'theme' === $type) {
                continue;
            }

            $sql = "SELECT * FROM {$childDef['table']} WHERE pid=? AND tstamp>0".('content' === $child ? ' AND ptable='.$this->db->quote($def['table']) : '');
            $rows = $this->db->fetchAllAssociative($sql.' ORDER BY '.($childDef['sorted'] ? 'sorting' : 'id DESC').' LIMIT 60', [$id]);

            if ($rows = array_values(array_filter($rows, fn ($r) => $this->canRead($child, $r)))) {
                $children[$child] = array_map(fn ($r) => $this->summary($child, $r), $rows);
            }
        }

        return $result + ($children ? ['enthaelt' => $children] : []);
    }

    /** Welche Felder gibt es, was bedeuten sie und welche Werte sind erlaubt? */
    public function describe(string $type, int|null $id, string|null $subtype, int|null $parent, string|null $parentType): array
    {
        $def = Schema::type($type);
        $this->db->beginTransaction();

        try {
            if (!$id) {
                $id = $this->insert($type, $parent ?? $this->anyParent($type, $parentType), $parentType, null);
                $subtype && $this->save($type, $id, ['type' => $subtype]);
            }

            return $this->inBackend($this->query($type, $id, 'edit'), [], function () use ($def, $type, $id): array {
                $dc = $this->editor($type, $id)->withActiveRecord();
                $record = $dc->getCurrentRecord();
                $out = [];

                foreach ($dc->visibleFields() as $field) {
                    if (Schema::isBlocked($def['table'], $field)) {
                        continue;
                    }

                    $dc->field = $dc->inputName = $field;
                    $out[$field] = $this->fieldInfo($GLOBALS['TL_DCA'][$def['table']]['fields'][$field], $field, $record[$field] ?? null, $def['table'], $dc);
                }

                $out += $this->conditionalFields($def['table'], $dc, $out);

                if ($theme = ThemeElement::fields($def['table'], $record['type'] ?? null)) {
                    $out['rsce'] = ['label' => 'Angaben dieses Theme-Elements', 'art' => 'gruppe', 'felder' => $this->themeInfo($theme, $def['table'], $dc)];
                }

                return $out;
            });
        } finally {
            $this->rollBack();
        }
    }

    /** Felder, die erst ein anderer Wert eines Schalters einblendet, z. B. die Bildfelder bei „addImage“. */
    private function conditionalFields(string $table, McpTable $dc, array $shown): array
    {
        // „type“ entscheidet über die Art des Eintrags und wird beim Aufruf angegeben
        $selectors = array_diff($GLOBALS['TL_DCA'][$table]['palettes']['__selector__'] ?? [], ['type']);
        $record = $dc->getCurrentRecord();
        $queue = [[$record, $dc->visibleFields()]];
        $done = $out = [];

        while ([$base, $visible] = array_shift($queue)) {
            foreach (array_diff(array_intersect($selectors, $visible), $done) as $selector) {
                $done[] = $selector;
                $dca = $GLOBALS['TL_DCA'][$table]['fields'][$selector];

                if (Schema::isBlocked($table, $selector) || ($dca['eval']['multiple'] ?? false)) {
                    continue;
                }

                $checkbox = 'checkbox' === $dca['inputType'];

                foreach ($checkbox ? ['1'] : array_keys(($shown + $out)[$selector]['werte'] ?? []) as $value) {
                    $trial = [$selector => (string) $value] + $base;
                    $fields = $dc->visibleFieldsFor($trial);

                    foreach (array_diff($fields, $visible) as $field) {
                        if (isset($shown[$field]) || Schema::isBlocked($table, $field)) {
                            continue;
                        }

                        $dc->field = $dc->inputName = $field;
                        $out[$field] ??= $this->fieldInfo($GLOBALS['TL_DCA'][$table]['fields'][$field], $field, $record[$field] ?? null, $table, $dc);
                        $condition = $selector.' = '.($checkbox ? 'true' : $value);
                        $out[$field]['nur_wenn'] = isset($out[$field]['nur_wenn']) ? $out[$field]['nur_wenn'].' oder '.$condition : $condition;
                    }

                    $queue[] = [$trial, $fields];
                }
            }
        }

        return $out;
    }

    private function fieldInfo(array $dca, string $field, mixed $value, string $table, McpTable $dc): array
    {
        $info = ['label' => \is_array($dca['label'] ?? null) ? (string) ($dca['label'][0] ?? $field) : $field, 'art' => $dca['inputType']];
        ($dca['label'][1] ?? '') && $info['hilfe'] = strip_tags((string) $dca['label'][1]);
        ($dca['eval']['mandatory'] ?? false) && $info['pflicht'] = true;
        ($dca['eval']['multiple'] ?? false) && $info['liste'] = true;
        isset($dca['eval']['rgxp']) && $info['format'] = $dca['eval']['rgxp'];
        isset($dca['eval']['maxlength']) && $info['max_laenge'] = $dca['eval']['maxlength'];
        (isset($dca['eval']['rte']) || ($dca['eval']['allowHtml'] ?? false)) && $info['html'] = true;

        if (isset($GLOBALS['BE_FFL'][$dca['inputType']]) && !\in_array($dca['inputType'], ['fileTree', 'pageTree', 'picker'], true)) {
            try {
                $attributes = Widget::getAttributesFromDca($dca, $field, $value, $field, $table, $dc);
                $options = $this->options($attributes['options'] ?? []);
                // Als Ziel eines Formulars nur die freigegebenen Tabellen nennen
                'tl_form' === $table && 'targetTable' === $field && $options = array_filter($options, static fn ($t) => Schema::isFormTable((string) $t), ARRAY_FILTER_USE_KEY);
                $options && $info['werte'] = \array_slice($options, 0, 80, true);
            } catch (\Throwable) {
                // Optionen sind nur eine Hilfe
            }
        }

        return $info;
    }

    private function themeInfo(array $fields, string $table, McpTable $dc): array
    {
        $out = [];

        foreach ($fields as $name => $dca) {
            $out[$name] = $this->fieldInfo($dca, $name, null, $table, $dc);

            if ('list' === $dca['inputType']) {
                ($dca['maxItems'] ?? 0) && $out[$name]['max_eintraege'] = $dca['maxItems'];
                $out[$name]['felder'] = $this->themeInfo($dca['fields'], $table, $dc);
            }

            ($icons = ThemeElement::icons($dca)) && $out[$name]['symbole'] = array_values($icons);
            ThemeElement::isCode($dca) && $out[$name]['gesperrt'] = true;
        }

        return $out;
    }

    public function versions(string $type, int $id): array
    {
        $def = Schema::type($type);
        $this->row($type, $id);

        return array_map(
            static fn ($v) => ['version' => (int) $v['version'], 'datum' => date('Y-m-d H:i', (int) $v['tstamp']), 'von' => $v['username'], 'aktiv' => (bool) $v['active']],
            $this->db->fetchAllAssociative('SELECT version, tstamp, username, active FROM tl_version WHERE fromTable=? AND pid=? ORDER BY version DESC LIMIT 30', [$def['table'], $id]),
        );
    }

    public function trash(): array
    {
        // Wie im Backend: Administratoren sehen alles, alle anderen nur, was sie selbst gelöscht haben
        $own = $this->access->isAdmin() ? '' : ' WHERE u.pid='.$this->userId();
        $rows = $this->db->fetchAllAssociative("SELECT u.id, u.tstamp, u.fromTable, u.affectedRows, u.data, b.username FROM tl_undo u LEFT JOIN tl_user b ON b.id=u.pid$own ORDER BY u.id DESC LIMIT 30");
        $out = [];

        foreach ($rows as $row) {
            if (!$type = Schema::byTable($row['fromTable'])) {
                continue;
            }

            $first = StringUtil::deserialize($row['data'], true)[$row['fromTable']][0] ?? [];
            $out[] = ['papierkorb_id' => (int) $row['id'], 'type' => $type, 'titel' => $this->title($type, $first), 'datensaetze' => (int) $row['affectedRows'], 'geloescht_am' => date('Y-m-d H:i', (int) $row['tstamp']), 'von' => $row['username']];
        }

        return $out;
    }

    // ---------------------------------------------------------------- Ändern

    /** Führt eine Änderung aus und liefert den Vergleich. Bei $commit=false wird alles zurückgerollt (echte Vorschau). */
    public function transact(bool $commit, \Closure $change): array
    {
        $this->db->beginTransaction();

        try {
            $result = $change();

            if ($commit) {
                $this->db->commit();

                return $result;
            }
        } catch (\Throwable $e) {
            $this->rollBack();
            $this->access->refresh();

            throw $e;
        }

        $this->rollBack();
        $this->access->refresh();

        return $result;
    }

    public function create(string $type, int|null $parent, string|null $parentType, int|null $after, array $fields): array
    {
        $def = $this->assertCan($type, 'create');
        $this->rejectLiveFields($def, $fields);

        if ($def['parents'] && null === $parent) {
            throw new ToolError('parent_id fehlt.');
        }

        $id = $this->insert($type, $parent ?? 0, $parentType, $after);

        $this->save($type, $id, $fields, true);

        // Inhaltselemente und Formularfelder sind in Contao von Anfang an sichtbar
        $hidden = true;

        if ($def['live'] && $this->isLive($def, $this->row($type, $id))) {
            $hidden = $this->hideNew($type, $id);
        }

        return $this->get($type, $id) + ($hidden ? [] : ['hinweis' => 'Der Eintrag erscheint, sobald der übergeordnete Eintrag veröffentlicht ist. Zum einzelnen Ausblenden fehlt diesem Benutzer in Contao das Recht.']);
    }

    /**
     * Blendet Neues aus. Fehlt dem Benutzer das Recht auf das Feld, genügt es, wenn ein übergeordneter Eintrag
     * unveröffentlicht ist. Sonst wird nichts angelegt, denn es wäre sofort öffentlich.
     */
    private function hideNew(string $type, int $id): bool
    {
        $def = Schema::type($type);
        $field = ltrim((string) $def['live'], '!');

        if ($this->inBackend($this->query($type, $id, 'edit'), [], function () use ($def, $field): bool {
            $this->load($def['table']);

            return $this->access->field($def['table'], $field);
        })) {
            $this->setLive($type, $id, false);

            return true;
        }

        if ($this->hasHiddenParent($def['table'], $this->row($type, $id))) {
            return false;
        }

        throw new ToolError('Der Eintrag wäre sofort öffentlich, denn zum Ausblenden fehlt deinem Contao-Zugang das Recht. Es wurde nichts angelegt.');
    }

    /** Selbst eingeschaltet und nicht durch einen übergeordneten Eintrag verborgen. */
    private function isPublic(string $type, int $id): bool
    {
        $def = Schema::type($type);
        $row = $this->row($type, $id);

        return (!$def['live'] || $this->isLive($def, $row)) && !$this->hasHiddenParent($def['table'], $row);
    }

    private function hasHiddenParent(string $table, array $row): bool
    {
        for ($i = 0; $i < 12 && ($row['pid'] ?? 0); ++$i) {
            $table = 'tl_content' === $table ? ($row['ptable'] ?: 'tl_article') : (($p = Schema::types()[Schema::byTable($table)]['parents'][0] ?? null) ? Schema::types()[$p]['table'] ?? '' : '');
            $type = '' !== $table ? Schema::byTable($table) : null;

            if (!$type || !$row = $this->db->fetchAssociative("SELECT * FROM $table WHERE id=?", [$row['pid']])) {
                return false;
            }

            if (Schema::type($type)['live'] && !$this->isLive(Schema::type($type), $row)) {
                return true;
            }

            // Unterseiten einer unveröffentlichten Seite sind trotzdem erreichbar
            if ('tl_page' === $table) {
                return false;
            }
        }

        return false;
    }

    public function update(string $type, int $id, array $fields): array
    {
        $def = $this->assertWritable($type);
        $this->rejectLiveFields($def, $fields);

        // Ein Anzeigezeitraum macht Sichtbares unsichtbar und umgekehrt
        if (array_intersect(['start', 'stop'], array_keys($fields)) && !$this->access->can('publish') && $this->isPublic($type, $id)) {
            throw new ToolError('Den Anzeigezeitraum sichtbarer Einträge darf nur ändern, wer das Recht „Veröffentlichen“ hat.');
        }

        if (!$fields) {
            throw new ToolError('Keine Felder angegeben.');
        }

        $this->assertRecord($type, $id);
        $before = $this->readFields($type, $id);
        $this->save($type, $id, $fields);

        return ['aenderungen' => $this->diff($before, $this->readFields($type, $id)), 'version' => $this->fingerprint($this->row($type, $id))];
    }

    public function publish(string $type, int $id, bool $live): array
    {
        $def = $this->assertWritable($type);

        if (!$def['live']) {
            throw new ToolError($def['label'].' kennt kein Veröffentlichen.');
        }

        $this->assertRecord($type, $id);
        $before = $this->isLive($def, $this->row($type, $id));
        $this->setLive($type, $id, $live);
        $result = ['vorher' => $before ? 'sichtbar' : 'nicht sichtbar', 'nachher' => $live ? 'sichtbar' : 'nicht sichtbar'];

        return $result + $this->publishWarning($type, $id);
    }

    /** Hinweis, wenn etwas veröffentlicht ist, Besucher es aber trotzdem nicht sehen. */
    public function publishWarning(string $type, int $id): array
    {
        if (!\in_array($type, ['page', 'article'], true) || !$this->isLive(Schema::type($type), $this->row($type, $id))) {
            return [];
        }

        // Eine Seite ohne veröffentlichten Artikel ist öffentlich leer.
        if ('page' === $type) {
            $hidden = $this->db->fetchAllAssociative('SELECT id, title FROM tl_article WHERE pid=? AND published=0', [$id]);

            return $hidden ? ['achtung' => ['text' => 'Diese Artikel der Seite sind noch nicht veröffentlicht und erscheinen nicht:', 'artikel' => $hidden]] : [];
        }

        return $this->db->fetchOne('SELECT p.published FROM tl_page p JOIN tl_article a ON a.pid=p.id WHERE a.id=?', [$id]) ? [] : ['achtung' => 'Die Seite dieses Artikels ist nicht veröffentlicht.'];
    }

    public function move(string $type, int $id, int $parent, string|null $parentType, int|null $after): array
    {
        $def = $this->assertCan($type, 'move');
        $this->assertRecord($type, $id);
        $before = $this->trail($def['table'], $this->row($type, $id));
        $protection = $this->protection($def['table'], $this->row($type, $id));
        $public = $this->isPublic($type, $id);
        $this->position($type, $id, 'cut', $parent, $parentType, $after);

        if (!$this->access->can('publish') && $public !== $this->isPublic($type, $id)) {
            throw new ToolError('Damit würde der Eintrag sichtbar oder unsichtbar. Das darf nur, wer das Recht „Veröffentlichen“ hat.');
        }

        $this->assertSameProtection($protection, $type, $id);

        return ['vorher' => $before, 'nachher' => $this->trail($def['table'], $this->row($type, $id)), 'reihenfolge' => $this->siblings($type, $id)];
    }

    public function copy(string $type, int $id, int|null $parent, string|null $parentType, int|null $after, bool $children): array
    {
        $def = $this->assertCan($type, 'copy');

        if ($def['parents'] && null === $parent) {
            throw new ToolError('Angabe fehlt: parent_id');
        }

        $this->assertRecord($type, $id);
        $protection = $this->protection($def['table'], $this->row($type, $id));
        $new = $this->position($type, $id, 'copy', $parent ?? 0, $parentType, $after, $children);

        $this->assertSameProtection($protection, $type, $new);

        if ($def['live'] && $this->isLive($def, $this->row($type, $new))) {
            $this->hideNew($type, $new);
        }

        return $this->get($type, $new);
    }

    public function delete(string $type, int $id): array
    {
        $def = $this->assertCan($type, 'delete');
        $row = $this->row($type, $id);

        if ($def['live'] && $this->isLive($def, $row)) {
            throw new ToolError($def['label'].' ist noch sichtbar. Zum Schutz bitte erst mit set_published ausblenden, dann löschen.');
        }

        if (($def['tree'] ?? false) && $this->db->fetchOne("SELECT COUNT(*) FROM {$def['table']} WHERE pid=?", [$id])) {
            throw new ToolError('Der Eintrag hat Unterseiten oder Untereinträge. Diese bitte zuerst einzeln verschieben oder löschen.');
        }

        $uses = $this->references->to($type, $row);
        $this->inBackend($this->query($type, $id, 'delete'), [], fn () => $this->editor($type, $id)->delete(true));
        $undo = $this->db->fetchAssociative('SELECT id, affectedRows FROM tl_undo WHERE fromTable=? ORDER BY id DESC LIMIT 1', [$def['table']]);

        return ['geloescht' => $this->title($type, $row), 'datensaetze' => (int) $undo['affectedRows'], 'papierkorb_id' => (int) $undo['id']]
            + ($uses ? ['achtung' => ['text' => 'Darauf wird noch verwiesen. Diese Stellen laufen nach dem Löschen ins Leere:', 'stellen' => $uses]] : []);
    }

    public function restoreVersion(string $type, int $id, int $version): array
    {
        $def = $this->assertWritable($type);
        $before = $this->readFields($type, $id);
        $data = $this->db->fetchOne('SELECT data FROM tl_version WHERE fromTable=? AND pid=? AND version=?', [$def['table'], $id, $version]);

        if (false === $data) {
            throw new ToolError('Diese Version gibt es nicht. Siehe list_versions.');
        }

        $this->assertRecord($type, $id);

        // Gesperrte Felder dürfen auch über alte Versionen nicht verändert werden
        $old = StringUtil::deserialize($data, true);
        $row = $this->row($type, $id);

        foreach (['start', 'stop'] as $field) {
            if (\array_key_exists($field, $row) && (string) ($old[$field] ?? '') !== (string) $row[$field] && !$this->access->can('publish') && $this->isPublic($type, $id)) {
                throw new ToolError('Diese Fassung ändert den Anzeigezeitraum. Das darf nur, wer das Recht „Veröffentlichen“ hat.');
            }
        }

        $this->inBackend($this->query($type, $id, 'edit'), [], function () use ($def, $old, $row): void {
            $this->load($def['table']);

            if (!$this->access->update($def['table'], $row)) {
                throw new ToolError('Diesen Eintrag darf dein Contao-Zugang nicht bearbeiten.');
            }

            \array_key_exists('rsce_data', $row) && ThemeElement::assertRestorable($def['table'], $old, $row);

            foreach ($old as $field => $value) {
                if ('rsce_data' === $field) {
                    continue;
                }

                if (\array_key_exists($field, $row) && !Schema::isBlocked($def['table'], $field) && (string) $value !== (string) $row[$field]) {
                    Schema::assertValue($def['table'], $field, StringUtil::deserialize($value));
                }

                if (\array_key_exists($field, $row) && !\in_array($field, ['id', 'pid', 'ptable', 'sorting', 'tstamp'], true) && Schema::isBlocked($def['table'], $field) && (string) $value !== (string) $row[$field]) {
                    throw new ToolError(\sprintf('Diese Version ändert das gesperrte Feld „%s“. Bitte im Backend wiederherstellen.', $field));
                }
            }
        });

        $this->inBackend($this->query($type, $id, 'edit'), [], function () use ($type, $id, $def, $version): void {
            $dc = $this->editor($type, $id);
            (new Versions($def['table'], $id))->restore($version);
            DataContainer::clearCurrentRecordCache($id, $def['table']);
            $dc->invalidateCacheTags();
        });

        // Eine alte Fassung darf nicht nebenbei etwas veröffentlichen oder ausblenden
        if ($def['live'] && $this->isLive($def, $this->row($type, $id)) !== $this->isLive($def, $row)) {
            $this->setLive($type, $id, $this->isLive($def, $row));
        }

        // Contao leert beim Wiederherstellen auch Felder, die es zur Zeit der alten Fassung noch nicht gab
        $now = $this->row($type, $id);
        $this->inBackend($this->query($type, $id, 'edit'), [], function () use ($def, $row, $now): void {
            $this->load($def['table']);

            foreach ($now as $field => $value) {
                if (!\in_array($field, ['tstamp', 'rsce_data'], true) && ltrim((string) $def['live'], '!') !== $field && Schema::isBlocked($def['table'], $field) && ((string) $value ?: '') !== ((string) $row[$field] ?: '')) {
                    throw new ToolError(\sprintf('Diese Version würde das gesperrte Feld „%s“ zurücksetzen. Bitte im Backend wiederherstellen.', $field));
                }
            }
        });

        return ['aenderungen' => $this->diff($before, $this->readFields($type, $id))];
    }

    public function undelete(int $undoId): array
    {
        $undo = $this->db->fetchAssociative('SELECT * FROM tl_undo WHERE id=?', [$undoId]);
        $type = $undo ? Schema::byTable($undo['fromTable']) : null;

        if (!$type) {
            throw new ToolError('Eintrag im Papierkorb nicht gefunden.');
        }

        $def = $this->assertCan($type, 'delete');

        if (!$this->access->module('undo') || !$this->access->read('tl_undo', $undo)) {
            throw new ToolError('Diesen Eintrag im Papierkorb darf dein Contao-Zugang nicht wiederherstellen.');
        }

        $data = StringUtil::deserialize($undo['data'], true);
        $id = (int) ($data[$undo['fromTable']][0]['id'] ?? 0);

        foreach ($data as $table => $records) {
            foreach ($records as $record) {
                Schema::assertType($table, $record['type'] ?? '');
            }
        }

        $this->inBackend(['do' => 'undo', 'act' => 'undo', 'id' => $undoId], [], function (): void {
            $this->load('tl_undo');
            $this->swallow(static fn () => (new McpTable('tl_undo'))->undo());
        });

        if (!$this->db->fetchOne("SELECT id FROM {$undo['fromTable']} WHERE id=?", [$id])) {
            throw new ToolError('Wiederherstellen ist fehlgeschlagen.');
        }

        // Sichtbar wird etwas nur über set_published
        if ($hidden = $def['live'] && $this->isLive($def, $this->row($type, $id))) {
            $this->setLive($type, $id, false);
        }

        return ['wiederhergestellt' => $this->get($type, $id)] + ($hidden ? ['hinweis' => 'Der Eintrag war beim Löschen sichtbar. Er kommt ausgeblendet zurück.'] : []);
    }

    /** Zeitlich begrenzter Link, der auch Unveröffentlichtes zeigt. */
    public function previewLink(string $type, int $id): array
    {
        if ('content' === $type) {
            $row = $this->row('content', $id);
            [$type, $id] = [Schema::byTable($row['ptable']) ?? '', (int) $row['pid']];
        }

        if ('article' === $type) {
            [$type, $id] = ['page', (int) $this->row('article', $id)['pid']];
        }

        if (!$this->previewScript || !$url = $this->url($type, $id)) {
            throw new ToolError('Für diesen Inhalt gibt es keine eigene Adresse. Bitte die Seite angeben, auf der er erscheint.');
        }

        $target = \in_array($type, ['news', 'event'], true) ? $this->row($type, $id)['source'] ?? 'default' : 'default';
        $forwards = 'Der Eintrag leitet weiter und hat keine eigene Ansicht. Titel, Teaser und Bild zeigt preview_link für die Seite, auf der die Liste steht.';

        if ('external' === $target) {
            throw new ToolError($forwards);
        }

        $parts = parse_url($url);
        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        // Öffentliche Vorschaulinks sind in Contao ein eigenes Backend-Modul. Ohne dieses Recht gibt es die Vorschau hinter der Anmeldung.
        if (!$this->access->module('preview_link')) {
            return ['vorschau' => $origin.$this->previewScript.($parts['path'] ?? '/'), 'hinweis' => 'Nur mit Anmeldung im Contao-Backend sichtbar. Für einen Link zum Weitergeben fehlt diesem Benutzer das Recht „Vorschau-Links“.'];
        }

        $this->db->insert('tl_preview_link', [
            'tstamp' => time(), 'url' => $origin.$this->previewScript.($parts['path'] ?? '/'), 'showUnpublished' => 1, 'restrictToUrl' => 1,
            'createdAt' => time(), 'expiresAt' => time() + 86400, 'published' => 1, 'createdBy' => $this->userId(),
        ]);
        $link = $origin.$this->router->generate('contao_preview_link', ['id' => $this->db->lastInsertId()]);

        return ['vorschau' => $this->signer->sign($link), 'gueltig_bis' => date('Y-m-d H:i', time() + 86400), 'hinweis' => 'Wer den Link hat, sieht auch Unveröffentlichtes auf dieser Seite.'.(\in_array($target, ['internal', 'article'], true) ? ' Er zeigt nur das Ziel der Weiterleitung. '.$forwards : '')];
    }

    /** Stand, auf den sich ein Freigabecode bezieht. */
    public function state(array $args, bool $lock = false): string
    {
        [$table, $column, $value] = match (true) {
            isset($args['type'], $args['id']) => [Schema::type($args['type'])['table'], 'id', $args['id']],
            isset($args['path']) => ['tl_files', 'path', $args['path']],
            isset($args['trash_id']) => ['tl_undo', 'id', $args['trash_id']],
            default => [null, null, null],
        };

        if (!$table) {
            return '';
        }

        // Mit Sperre kann bis zum Ende der Transaktion niemand sonst den Eintrag ändern
        $row = $this->db->fetchAssociative("SELECT * FROM $table WHERE $column=?".($lock ? ' FOR UPDATE' : ''), [$value]);

        return $this->fingerprint($row ?: throw new ToolError('Den Eintrag „'.$value.'“ gibt es nicht.'));
    }

    /** Prüfsumme des Datensatzes. Verhindert, dass zwischenzeitliche Änderungen überschrieben werden. */
    public function fingerprint(array $row): string
    {
        return substr(hash('sha256', serialize($row)), 0, 16);
    }

    public function currentVersion(string $type, int $id): string
    {
        return $this->fingerprint($this->row($type, $id));
    }

    /** Eintrag so benennen, dass ein Mensch ihn wiederfindet. */
    public function label(string $type, array $row): array
    {
        return ['type' => $type, 'id' => (int) $row['id'], 'titel' => $this->title($type, $row)] + ('content' === $type ? ['art' => $row['type']] : []) + ['ort' => $this->trail(Schema::type($type)['table'], $row)];
    }

    /** Wie label(), als eine Zeile und mit der Angabe, ob Besucher den Eintrag gerade sehen könnten. */
    public function describeTarget(string $type, int $id): array
    {
        $def = Schema::type($type);
        $row = $this->row($type, $id);
        $label = $this->label($type, $row);

        return ['eintrag' => \sprintf('%s „%s“ (%d)', $def['label'], $label['titel'], $id), 'ort' => $label['ort']] + ($def['live'] ? ['bisher_sichtbar' => $this->isLive($def, $row)] : []);
    }

    /** Nach dem Speichern noch einmal: Ein Besucher könnte den alten Stand während der Transaktion neu zwischengespeichert haben. */
    public function clearCache(string $type, int $id): void
    {
        $this->inBackend($this->query($type, $id, 'edit'), [], fn () => $this->editor($type, $id)->invalidateCacheTags());
    }

    // ---------------------------------------------------------------- Intern

    private function insert(string $type, int $parent, string|null $parentType, int|null $after): int
    {
        return $this->position($type, null, 'create', $parent, $parentType, $after);
    }

    private function position(string $type, int|null $id, string $act, int $parent, string|null $parentType, int|null $after, bool $children = false): int
    {
        $def = Schema::type($type);
        $table = $def['table'];
        $ptable = $def['parents'] ? $this->parentTable($type, $parentType) : null;

        if ($ptable && $parent > 0) {
            $above = $this->db->fetchAssociative("SELECT * FROM $ptable WHERE id=?", [$parent]);

            if (!$above || !$this->canRead(Schema::byTable($ptable), $above)) {
                throw new ToolError('Das Ziel (parent_id '.$parent.') gibt es nicht'.($this->access->isAdmin() ? '.' : ' oder dein Contao-Zugang darf es nicht sehen.'));
            }
        }

        if ($def['parents'] && 0 === $parent && !($def['tree'] ?? false)) {
            throw new ToolError('parent_id fehlt.');
        }

        $query = ['do' => $def['do'], 'table' => $table, 'act' => $act, 'mode' => DataContainer::PASTE_INTO, 'pid' => $parent];
        $id && $query['id'] = $id;
        $children && $query['childs'] = '1';

        if ($def['sorted']) {
            $scope = 'pid=?'.('tl_content' === $table ? ' AND ptable='.$this->db->quote($ptable) : '').($id && 'cut' === $act ? ' AND id!='.$id : '');

            if (null === $after) {
                $after = (int) $this->db->fetchOne("SELECT id FROM $table WHERE $scope ORDER BY sorting DESC, id DESC LIMIT 1", [$parent]);
            } elseif ($after > 0 && !$this->db->fetchOne("SELECT id FROM $table WHERE $scope AND id=?", [$parent, $after])) {
                throw new ToolError('after_id liegt nicht unter parent_id.');
            }

            if ($after > 0) {
                $query['mode'] = DataContainer::PASTE_AFTER;
                $query['pid'] = $after;
            }
        }

        $bag = $this->session->getBag('contao_backend');

        return $this->inBackend($query, [], function () use ($type, $id, $act, $ptable, $table, $bag): int {
            $dc = $this->editor($type, $id, $ptable);

            if ('cut' === $act) {
                $dc->cut(true);
                $dc->invalidateCacheTags();
                $this->access->refresh();

                return (int) $id;
            }

            if ('copy' === $act) {
                $new = (int) $dc->copy(true);
            } else {
                $this->swallow(static fn () => $dc->create());
                $new = (int) (array_slice($bag->get('new_records')[$table] ?? [], -1)[0] ?? 0);
            }

            $this->access->refresh();

            return $new ?: throw new ToolError('Anlegen ist fehlgeschlagen.');
        });
    }

    /** Speichert Felder über den Contao-Editor. Mehrere Durchgänge, weil z. B. „type“ erst weitere Felder einblendet. */
    private function save(string $type, int $id, array $fields, bool $complete = false): void
    {
        $def = Schema::type($type);
        $table = $def['table'];
        $theme = \array_key_exists('rsce', $fields) ? $fields['rsce'] ?? [] : null;
        unset($fields['rsce']);

        if (null !== $theme && !\is_array($theme)) {
            throw new ToolError('rsce: Hier werden Angaben als Feldname => Wert erwartet.');
        }

        [$pending, $selectorFields, $hasAlias] = $this->inBackend($this->query($type, $id, 'edit'), [], function () use ($table, $fields): array {
            $this->load($table);
            $dca = $GLOBALS['TL_DCA'][$table];
            $values = [];

            foreach ($fields as $field => $value) {
                if (Schema::isBlocked($table, (string) $field)) {
                    throw new ToolError(\sprintf('Das Feld „%s“ gibt es nicht oder es ist für Claude gesperrt.', $field));
                }

                Schema::assertValue($table, $field, $value);
                $values[$field] = Values::toPost($dca['fields'][$field], $value, $field);
            }

            return [$values, array_flip($dca['palettes']['__selector__'] ?? []), isset($dca['fields']['alias']['save_callback'])];
        });

        // Wie im Backend: ein leer abgeschicktes Alias-Feld lässt Contao den Alias erzeugen
        $autoAlias = $complete && !isset($pending['alias']) && $hasAlias;
        $autoAlias && $pending['alias'] = '';
        $first = true;

        while ($pending || ($first && $complete)) {
            $post = $pending;

            // Zuerst nur die Schalter, die über weitere Felder entscheiden
            $selectors = array_intersect_key($pending, $selectorFields);

            if ($first && $selectors) {
                $post = $selectors;
            }

            $handled = $this->pass($type, $id, $post);
            $pending = array_diff_key($pending, array_flip($handled));

            if (!$handled && $autoAlias && ['alias'] === array_keys($pending)) {
                break;
            }

            if (!$handled && $pending && !($first && $selectors)) {
                throw new ToolError(\sprintf('Diese Felder gibt es für diesen Eintrag nicht: %s. Siehe describe_fields.', implode(', ', array_keys($pending))));
            }

            $first = false;
        }

        if (null !== $theme || ($complete && ThemeElement::is($this->row($type, $id)['type'] ?? ''))) {
            $this->saveTheme($type, $id, $theme ?? []);
        }

        if ($complete) {
            $this->assertComplete($type, $id);
        }
    }

    private function saveTheme(string $type, int $id, array $new): void
    {
        $table = Schema::type($type)['table'];
        $row = $this->row($type, $id);

        $kept = [];
        $post = $this->inBackend($this->query($type, $id, 'edit'), [], function () use ($type, $id, $table, $row, $new, &$kept): array {
            $this->editor($type, $id);
            $fields = ThemeElement::fields($table, $row['type'] ?? null) ?? throw new ToolError('Das Feld „rsce“ gibt es nur bei Theme-Elementen (type rsce_…).');
            $markers = [];
            $post = ThemeElement::post($fields, ThemeElement::data($row), $new, $markers, $kept);

            return $post + ['rsce_data' => '', 'FORM_FIELDS' => [implode(',', $markers)]];
        });
        $missing = array_diff(array_keys($post), $this->pass($type, $id, $post, $kept), ['FORM_FIELDS']);

        if ($missing) {
            throw new ToolError('Diese Angaben ließen sich nicht speichern: '.implode(', ', array_map(ThemeElement::path(...), $missing)).'. Es wurde nichts geändert.');
        }
    }

    private function pass(string $type, int $id, array $post, array $keptTheme = []): array
    {
        $table = Schema::type($type)['table'];
        // Contao hält Modelle im Speicher; ohne Leeren sähen Prüfungen den Stand vor dem letzten Durchgang
        Registry::getInstance()->reset();

        return $this->inBackend($this->query($type, $id, 'edit'), $post + ['FORM_SUBMIT' => $table], function () use ($type, $id, $table, $keptTheme): array {
            $dc = $this->editor($type, $id);
            $keptTheme && $GLOBALS['TL_DCA'][$table]['fields']['rsce_data']['save_callback'][] = static fn ($json) => ThemeElement::restore((string) $json, $keptTheme);
            $this->swallow(static fn () => $dc->edit());

            if ($dc->fieldErrors) {
                throw new ToolError('Contao hat die Eingabe abgelehnt: '.implode(' | ', array_map(static fn ($f, $e) => ThemeElement::path($f).": $e", array_keys($dc->fieldErrors), $dc->fieldErrors)));
            }

            $flash = $this->session->getFlashBag()->all();
            $errors = array_merge(...array_values(array_filter($flash, static fn ($k) => str_contains((string) $k, 'error'), ARRAY_FILTER_USE_KEY)) ?: [[]]);

            if ($errors) {
                throw new ToolError('Contao hat die Änderung abgelehnt: '.strip_tags(implode(' ', $errors)));
            }

            return $dc->handled;
        });
    }

    private function assertComplete(string $type, int $id): void
    {
        $table = Schema::type($type)['table'];
        $missing = $this->inBackend($this->query($type, $id, 'edit'), [], function () use ($type, $id, $table): array {
            $dc = $this->editor($type, $id);
            $record = $dc->getCurrentRecord();
            $missing = [];

            foreach ($dc->visibleFields() as $field) {
                // Pflichtangaben von Theme-Elementen prüft Contao beim Speichern, denn dort sind immer alle dabei
                if (str_starts_with($field, 'rsce_')) {
                    continue;
                }

                $dca = $GLOBALS['TL_DCA'][$table]['fields'][$field] ?? [];

                if (($dca['eval']['mandatory'] ?? false) && \in_array($record[$field] ?? null, [null, '', 'a:0:{}'], true)) {
                    $missing[] = $field;
                }
            }

            return $missing;
        });

        if ($missing) {
            throw new ToolError('Pflichtfelder fehlen: '.implode(', ', $missing).'. Es wurde nichts angelegt.');
        }

        // Ohne diesen Schritt bliebe der Datensatz für Contao ein leerer Entwurf
        if (!$this->db->fetchOne("SELECT tstamp FROM $table WHERE id=?", [$id])) {
            $this->db->update($table, ['tstamp' => time()], ['id' => $id]);
            DataContainer::clearCurrentRecordCache($id, $table);
        }
    }

    private function setLive(string $type, int $id, bool $live): void
    {
        $field = (string) Schema::type($type)['live'];
        $inverse = str_starts_with($field, '!');
        $field = ltrim($field, '!');
        $value = ($inverse ? !$live : $live) ? '1' : '';

        if (!\in_array($field, $this->pass($type, $id, [$field => $value]), true)) {
            throw new ToolError('Dieser Eintrag lässt sich nicht ein- oder ausblenden.');
        }
    }

    private function editor(string $type, int|null $id, string|null $ptable = null): McpTable
    {
        $table = Schema::type($type)['table'];
        $this->load($table);

        if ('content' === $type) {
            $GLOBALS['TL_DCA'][$table]['config']['ptable'] = $ptable ?? $this->db->fetchOne('SELECT ptable FROM tl_content WHERE id=?', [$id]);
        }

        ThemeElement::reset();

        return new McpTable($table);
    }

    private function query(string $type, int $id, string $act): array
    {
        $def = Schema::type($type);
        $do = $def['do'];

        if ('content' === $type) {
            $parent = Schema::byTable((string) $this->db->fetchOne('SELECT ptable FROM tl_content WHERE id=?', [$id]));
            $do = $parent ? Schema::type($parent)['do'] : $do;
        }

        return ['do' => $do, 'table' => $def['table'], 'act' => $act, 'id' => $id];
    }

    /** Simuliert eine Backend-Anfrage, ohne dass eine echte Sitzung oder ein Cookie entsteht. */
    private function inBackend(array $query, array $post, \Closure $fn): mixed
    {
        // Contao 5.3 verlangt beim Anlegen, Verschieben und Löschen sein Anfrage-Token auch in der Adresse
        $query = array_map(static fn ($v) => \is_int($v) ? (string) $v : $v, $query) + ['rt' => $this->csrf->getDefaultTokenValue()];
        $request = Request::create($this->config->baseUrl().'/contao?'.http_build_query($query), 'POST', $post);
        $request->attributes->set('_scope', 'backend');
        $request->attributes->set('_route', 'contao_backend');
        $request->setSession($this->session);
        $request->setLocale($this->locale);

        try {
            return $this->access->asMainRequest($request, $fn);
        } catch (AccessDeniedException $e) {
            throw new ToolError('Dafür fehlt deinem Contao-Zugang das Recht.', 0, $e);
        }
    }

    /** Contao beendet Aktionen mit einer Weiterleitung per Exception; die ist hier das Erfolgszeichen. */
    private function swallow(\Closure $fn): void
    {
        try {
            $fn();
        } catch (ResponseException) {
        }
    }

    /** Nur innerhalb von inBackend() aufrufen: Contao hält Felddefinitionen je Anfrage getrennt. */
    private function load(string $table): void
    {
        System::loadLanguageFile($table);
        Controller::loadDataContainer($table);
    }

    private function row(string $type, int $id): array
    {
        $def = Schema::type($type);

        $row = $this->db->fetchAssociative("SELECT * FROM {$def['table']} WHERE id=?", [$id]);

        if (!$row || !$this->canRead($type, $row)) {
            throw new ToolError(\sprintf($this->access->isAdmin() ? '%s %d gibt es nicht.' : '%s %d gibt es nicht oder dein Contao-Zugang darf es nicht sehen.', $def['label'], $id));
        }

        return $row;
    }

    private function readFields(string $type, int $id): array
    {
        $table = Schema::type($type)['table'];
        $this->row($type, $id);
        DataContainer::clearCurrentRecordCache($id, $table);

        return $this->inBackend($this->query($type, $id, 'edit'), [], function () use ($type, $id, $table): array {
            $dc = $this->editor($type, $id);
            $record = $dc->getCurrentRecord();
            $out = [];

            foreach ($dc->visibleFields() as $field) {
                if (!Schema::isBlocked($table, $field)) {
                    $value = Values::toJson($GLOBALS['TL_DCA'][$table]['fields'][$field], $record[$field] ?? null);

                    if (!Values::isEmpty($value)) {
                        $out[$field] = $value;
                    }
                }
            }

            if ($theme = ThemeElement::fields($table, $record['type'] ?? null)) {
                ($values = ThemeElement::read($theme, ThemeElement::data($record))) && $out['rsce'] = $values;
            }

            return $out;
        });
    }

    /** Gefüllte Felder, die Claude weder lesen noch ändern darf (nur die Namen). */
    private function otherFields(string $type, int $id): array
    {
        $table = Schema::type($type)['table'];

        return $this->inBackend($this->query($type, $id, 'edit'), [], function () use ($type, $id, $table): array {
            $dc = $this->editor($type, $id);
            $record = $dc->getCurrentRecord();
            $theme = ThemeElement::fields($table, $record['type'] ?? null);

            return array_values(array_filter($dc->visibleFields(), static fn ($f) => !($theme && 'rsce_data' === $f) && Schema::isBlocked($table, $f) && isset($GLOBALS['TL_DCA'][$table]['fields'][$f]['inputType']) && !\in_array($record[$f] ?? null, [null, '', '0', 0, false, 'a:0:{}'], true)));
        });
    }

    private function assertRecord(string $type, int $id): void
    {
        $row = $this->row($type, $id);
        Schema::assertType(Schema::type($type)['table'], $row['type'] ?? '');

        // Für Nachrichten und Mailtexte gilt die Art ihrer Benachrichtigung
        if (\in_array($type, ['notification_message', 'notification_text'], true)) {
            $this->assertRecord('notification_text' === $type ? 'notification_message' : 'notification', (int) $row['pid']);
        }
    }

    /** Alle Zugriffsbeschränkungen, die für einen Eintrag gelten, einschließlich der geerbten. */
    private function protection(string $table, array $row): array
    {
        $out = [];

        for ($i = 0; $i < 30 && $row; ++$i) {
            if ($row['protected'] ?? false) {
                $out[] = $table.':'.(string) ($row['groups'] ?? '');
            }

            $table = match ($table) {
                'tl_content' => $row['ptable'] ?: 'tl_article',
                'tl_page', 'tl_article' => 'tl_page',
                'tl_news' => 'tl_news_archive',
                'tl_calendar_events' => 'tl_calendar',
                default => null,
            };
            $row = $table && ($row['pid'] ?? 0) ? $this->db->fetchAssociative("SELECT * FROM $table WHERE id=?", [$row['pid']]) ?: [] : [];
        }

        return $out;
    }

    private function assertSameProtection(array $before, string $type, int $id): void
    {
        if ($before !== $this->protection(Schema::type($type)['table'], $this->row($type, $id))) {
            throw new ToolError('Dabei würde sich der Zugriffsschutz (nur für Mitglieder) ändern. Bitte im Backend erledigen.');
        }
    }

    private function diff(array $before, array $after): array
    {
        $out = [];
        // Bei Theme-Elementen nur die geänderten Angaben zeigen, nicht das ganze Element
        [$before, $after] = [$this->flattenTheme($before), $this->flattenTheme($after)];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                $out[$field] = ['alt' => $before[$field] ?? null, 'neu' => $after[$field] ?? null];
            }
        }

        return $out;
    }

    private function flattenTheme(array $fields): array
    {
        $flat = static function (array $values, string $path) use (&$flat): array {
            $out = [];

            foreach ($values as $key => $value) {
                $out += \is_array($value) && $value ? $flat($value, "$path.$key") : ["$path.$key" => $value];
            }

            return $out;
        };
        $theme = $fields['rsce'] ?? [];
        unset($fields['rsce']);

        return $fields + $flat($theme, 'rsce');
    }

    private function summary(string $type, array $row): array
    {
        $def = Schema::type($type);
        $out = ['id' => (int) $row['id'], 'titel' => $this->title($type, $row)];
        isset($row['type']) && '' !== $row['type'] && $out['art'] = $row['type'];
        isset($row['alias']) && '' !== $row['alias'] && $out['alias'] = $row['alias'];
        'notification_text' === $type && $out['sprache'] = $row['language'];
        'news' === $type && $out['datum'] = date('Y-m-d H:i', (int) $row['time']);
        'event' === $type && $out['beginn'] = date($row['addTime'] ? 'Y-m-d H:i' : 'Y-m-d', (int) $row['startTime']);
        $def['live'] && $out['veroeffentlicht'] = $this->isLive($def, $row);

        return $out;
    }

    private function title(string $type, array $row): string
    {
        $value = StringUtil::deserialize($row[Schema::type($type)['title']] ?? '');
        $value = \is_array($value) ? ($value['value'] ?? '') : (string) $value;

        if ('' === $value) {
            $value = mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($row['text'] ?? $row['html'] ?? $row['name'] ?? '')))), 0, 80);
        }

        if ('' === $value && ThemeElement::is($row['type'] ?? '')) {
            $value = mb_substr(ThemeElement::title(ThemeElement::data($row)), 0, 80);
        }

        return StringUtil::revertInputEncoding(strip_tags((string) $value));
    }

    private function trail(string $table, array $row): string
    {
        $parts = [];

        for ($i = 0; $i < 12 && ($pid = (int) ($row['pid'] ?? 0)); ++$i) {
            $table = match ($table) {
                'tl_content' => $row['ptable'] ?: 'tl_article',
                'tl_page', 'tl_article' => 'tl_page',
                default => ($p = Schema::types()[Schema::byTable($table)]['parents'][0] ?? null) ? Schema::types()[$p]['table'] ?? '' : '',
            };

            if (!($type = Schema::byTable($table)) || !$row = $this->db->fetchAssociative("SELECT * FROM $table WHERE id=?", [$pid])) {
                break;
            }

            array_unshift($parts, \sprintf('%s „%s“ (%d)', Schema::type($type)['label'], $this->title($type, $row), $pid));
        }

        return implode(' > ', $parts);
    }

    private function siblings(string $type, int $id): array
    {
        $def = Schema::type($type);

        if (!$def['sorted']) {
            return [];
        }

        $row = $this->row($type, $id);
        $rows = $this->db->fetchAllAssociative("SELECT * FROM {$def['table']} WHERE pid=?".('content' === $type ? ' AND ptable='.$this->db->quote($row['ptable']) : '').' ORDER BY sorting, id LIMIT 60', [$row['pid']]);

        return array_map(fn ($r) => $r['id'].' '.$this->title($type, $r), $rows);
    }

    private function isLive(array $def, array $row): bool
    {
        return str_starts_with($def['live'], '!') ? !$row[ltrim($def['live'], '!')] : (bool) $row[$def['live']];
    }

    private function url(string $type, int $id): string|null
    {
        if (!\in_array($type, ['page', 'article', 'news', 'event'], true)) {
            return null;
        }

        try {
            /** @var class-string<Model> $class */
            Registry::getInstance()->reset();
            $class = Model::getClassFromTable(Schema::type($type)['table']);
            $model = $class::findById($id);

            return $model ? $this->urls->generate($model, [], UrlGeneratorInterface::ABSOLUTE_URL) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function options(array $options): array
    {
        $out = [];

        foreach ($options as $key => $option) {
            if (isset($option['value'])) {
                '' !== $option['value'] && '-' !== $option['value'] && $out[(string) $option['value']] = trim(strip_tags((string) ($option['label'] ?? '')));
            } elseif (\is_array($option)) {
                $out += $this->options($option);
            }
        }

        return $out;
    }

    private function parentTable(string $type, string|null $parentType): string
    {
        $def = Schema::type($type);

        if ('content' === $type && !$parentType) {
            throw new ToolError('Für Inhaltselemente bitte parent_type angeben: '.implode(', ', $def['parents']).'.');
        }

        $parentType ??= $def['parents'][0];

        if (!\in_array($parentType, $def['parents'], true)) {
            throw new ToolError('Ungültiger parent_type. Erlaubt: '.implode(', ', $def['parents']));
        }

        return Schema::type($parentType)['table'];
    }

    private function anyParent(string $type, string|null &$parentType): int
    {
        $def = Schema::type($type);

        if (!$def['parents'] || ($def['tree'] ?? false)) {
            return 'page' === $type ? (int) ($this->readable('page', "type!='root'")[0]['id'] ?? $this->db->fetchOne('SELECT id FROM tl_page WHERE pid=0 ORDER BY sorting LIMIT 1')) : 0;
        }

        $parentType ??= $def['parents'][0];

        $this->parentTable($type, $parentType);

        foreach ($this->db->iterateAssociative('SELECT * FROM '.Schema::type($parentType)['table'].' ORDER BY id LIMIT 500') as $row) {
            if ($this->canRead($parentType, $row)) {
                return (int) $row['id'];
            }
        }

        throw new ToolError('Es gibt noch keinen passenden übergeordneten Eintrag, den du bearbeiten darfst. Bitte parent_id angeben.');
    }

    private function rejectLiveFields(array $def, array $fields): void
    {
        if ($def['live'] && \array_key_exists(ltrim($def['live'], '!'), $fields)) {
            throw new ToolError('Sichtbarkeit wird nur über set_published geändert.');
        }
    }

    private function assertWritable(string $type): array
    {
        $def = Schema::type($type);

        if ($def['readonly'] ?? false) {
            throw new ToolError($def['label'].' ist nur lesbar.');
        }

        return $def;
    }

    private function assertCan(string $type, string $action): array
    {
        $def = $this->assertWritable($type);

        if (!\in_array($action, $def['can'], true)) {
            throw new ToolError(\sprintf('„%s“ ist für %s über Claude nicht erlaubt. Bitte im Backend erledigen.', $action, $def['label']));
        }

        return $def;
    }

    private function rollBack(): void
    {
        while ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
    }
}
