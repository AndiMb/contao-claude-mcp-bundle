<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Contao\System;

/** Positivliste: Was hier nicht steht und nicht in der Konfiguration ergänzt wurde, ist über Claude nicht erreichbar. */
final class Schema
{
    /**
     * parents: erlaubte Elterntypen, sorted: hat eine Reihenfolge, live: Veröffentlichungsfeld
     * ("!" = umgekehrt), can: create, copy, move, delete.
     */
    public const TYPES = [
        'page' => ['table' => 'tl_page', 'do' => 'page', 'title' => 'title', 'parents' => ['page'], 'sorted' => true, 'live' => 'published', 'can' => ['create', 'copy', 'move', 'delete'], 'tree' => true, 'label' => 'Seite'],
        'article' => ['table' => 'tl_article', 'do' => 'article', 'title' => 'title', 'parents' => ['page'], 'sorted' => true, 'live' => 'published', 'can' => ['create', 'copy', 'move', 'delete'], 'label' => 'Artikel'],
        'content' => ['table' => 'tl_content', 'do' => 'article', 'title' => 'headline', 'parents' => ['article', 'news', 'event', 'content'], 'sorted' => true, 'live' => '!invisible', 'can' => ['create', 'copy', 'move', 'delete'], 'label' => 'Inhaltselement'],
        'news' => ['table' => 'tl_news', 'do' => 'news', 'title' => 'headline', 'parents' => ['news_archive'], 'sorted' => false, 'live' => 'published', 'can' => ['create', 'copy', 'move', 'delete'], 'label' => 'Nachricht'],
        'news_archive' => ['table' => 'tl_news_archive', 'do' => 'news', 'title' => 'title', 'parents' => [], 'sorted' => false, 'live' => null, 'can' => ['create'], 'label' => 'Nachrichtenarchiv'],
        'event' => ['table' => 'tl_calendar_events', 'do' => 'calendar', 'title' => 'title', 'parents' => ['calendar'], 'sorted' => false, 'live' => 'published', 'can' => ['create', 'copy', 'move', 'delete'], 'label' => 'Termin'],
        'calendar' => ['table' => 'tl_calendar', 'do' => 'calendar', 'title' => 'title', 'parents' => [], 'sorted' => false, 'live' => null, 'can' => ['create'], 'label' => 'Kalender'],
        'form' => ['table' => 'tl_form', 'do' => 'form', 'title' => 'title', 'parents' => [], 'sorted' => false, 'live' => null, 'can' => ['create', 'copy', 'delete'], 'label' => 'Formular'],
        'form_field' => ['table' => 'tl_form_field', 'do' => 'form', 'title' => 'label', 'parents' => ['form'], 'sorted' => true, 'live' => '!invisible', 'can' => ['create', 'copy', 'move', 'delete'], 'label' => 'Formularfeld'],
        'module' => ['table' => 'tl_module', 'do' => 'themes', 'title' => 'name', 'parents' => ['theme'], 'sorted' => false, 'live' => null, 'can' => ['create', 'copy'], 'label' => 'Modul'],
        'layout' => ['table' => 'tl_layout', 'do' => 'themes', 'title' => 'name', 'parents' => ['theme'], 'sorted' => false, 'live' => null, 'can' => [], 'label' => 'Seitenlayout'],
        // Notification Center: nur kopieren, denn Neues bräuchte Empfänger und Absender
        'notification' => ['table' => 'tl_nc_notification', 'do' => 'nc_notifications', 'title' => 'title', 'parents' => [], 'sorted' => false, 'live' => null, 'can' => ['copy'], 'label' => 'Benachrichtigung'],
        'notification_message' => ['table' => 'tl_nc_message', 'do' => 'nc_notifications', 'title' => 'title', 'parents' => ['notification'], 'sorted' => true, 'live' => 'published', 'can' => [], 'label' => 'Nachricht einer Benachrichtigung'],
        'notification_text' => ['table' => 'tl_nc_language', 'do' => 'nc_notifications', 'title' => 'email_subject', 'parents' => ['notification_message'], 'sorted' => false, 'live' => null, 'can' => [], 'label' => 'Mailtext'],
        'faq_category' => ['table' => 'tl_faq_category', 'do' => 'faq', 'title' => 'title', 'parents' => [], 'sorted' => false, 'live' => null, 'can' => ['create'], 'label' => 'FAQ-Kategorie'],
        'faq' => ['table' => 'tl_faq', 'do' => 'faq', 'title' => 'question', 'parents' => ['faq_category'], 'sorted' => true, 'live' => 'published', 'can' => ['create', 'copy', 'move', 'delete'], 'label' => 'Häufige Frage'],
        // Newsletter lassen sich vorbereiten. Versand, Absender und Empfänger bleiben im Backend.
        'newsletter_channel' => ['table' => 'tl_newsletter_channel', 'do' => 'newsletter', 'title' => 'title', 'parents' => [], 'sorted' => false, 'live' => null, 'can' => [], 'readonly' => true, 'label' => 'Newsletter-Verteiler'],
        'newsletter' => ['table' => 'tl_newsletter', 'do' => 'newsletter', 'title' => 'subject', 'parents' => ['newsletter_channel'], 'sorted' => false, 'live' => null, 'can' => ['create', 'copy', 'delete'], 'label' => 'Newsletter'],
        // Nur lesbar, damit Module und Layouts zugeordnet werden können
        'theme' => ['table' => 'tl_theme', 'do' => 'themes', 'title' => 'name', 'parents' => [], 'sorted' => false, 'live' => null, 'can' => [], 'readonly' => true, 'label' => 'Theme'],
    ];

    /**
     * Freigegebene Felder. Bewusst nicht dabei: Zugriffsschutz, Rechte, Domains, fremde Script-Adressen,
     * eigener Code, Mail-Empfänger und -Absender, Einschalten von Mailversand und Datenablage in Formularen, Mitgliederverwaltung.
     * Felder weiterer Erweiterungen ergänzt der Betreiber über extra_fields.
     */
    private const FIELDS = [
        'tl_page' => 'title type alias requireItem pageTitle language robots description redirect alwaysForward jumpTo url target fallback disableLanguageRedirect favicon robotsTxt maintenanceMode enableCanonical canonicalLink canonicalKeepParams dateFormat timeFormat datimFormat validAliasCharacters useFolderUrl urlPrefix urlSuffix autoforward includeLayout layout subpageLayout cssClass sitemap searchIndexer hide accesskey published start stop',
        'tl_article' => 'title alias author inColumn showTeaser teaserCssID teaser printable customTpl cssID published start stop',
        'tl_content' => 'title type headline sectionHeadline text showPreview inline IMG html listtype listitems tableitems summary thead tfoot tleft sortable sortIndex sortOrder closeSections mooHeadline mooStyle mooClasses highlight code url target overwriteLink titleText linkTitle embed rel useImage multiSRC perRow perPage serverPagination numberOfItems sortBy metaIgnore customTpl playerSRC youtube vimeo posterSRC playerSize playerOptions playerStart playerStop playerTitle playerCaption playerAspect textTrackSRC splashImage playerPreload playerColor youtubeOptions vimeoOptions sliderDelay sliderSpeed sliderStartSlide sliderContinuous cteAlias articleAlias article form module cssID invisible start stop rs_columns_large rs_columns_medium rs_columns_small RSTS',
        'tl_news' => 'headline featured alias author date time pageTitle robots description canonicalLink subheadline teaser IMG addEnclosure enclosure source linkText jumpTo articleId url target cssClass searchIndexer published start stop noComments',
        'tl_news_archive' => 'title jumpTo',
        'tl_calendar_events' => 'title featured alias author addTime startTime endTime startDate endDate pageTitle robots description canonicalLink location address teaser IMG recurring repeatEach recurrences addEnclosure enclosure source linkText jumpTo articleId url target cssClass searchIndexer published start stop noComments',
        'tl_calendar' => 'title jumpTo',
        'tl_faq_category' => 'title headline jumpTo',
        'tl_faq' => 'question alias author pageTitle robots description answer IMG addEnclosure enclosure noComments published',
        'tl_newsletter_channel' => 'title jumpTo',
        'tl_newsletter' => 'subject alias preheader content text',
        'tl_form' => 'title alias jumpTo confirmation customTpl novalidate attributes formID ajax subject targetTable nc_notification',
        'tl_form_field' => 'type label name text html options mandatory rgxp placeholder help customRgxp errorMsg minlength maxlength minval maxval step size multiple mSize class value accesskey fSize customTpl slabel imageSubmit singleSRC altchaAuto altchaHideLogo altchaHideFooter altchaFloating autocomplete invisible leadStore',
        'tl_nc_notification' => 'title',
        'tl_nc_message' => 'title published start stop',
        'tl_nc_language' => 'fallback email_subject email_text email_html',
        'tl_module' => 'name headline type ariaLabel levelOffset showLevel hardLimit defineRoot rootPage navigationTpl customTpl pages showHidden customLabel jumpTo overviewPage form queryType fuzzy contextLength minKeywordLength perPage searchType searchTpl inColumn skipFirst loadFirst singleSRC imgSize useCaption fullsize multiSRC html numberOfItems cssID news_archives news_featured news_jumpToCurrent news_readerModule news_template news_format news_startDay news_order news_showQuantity news_keepCanonical cal_calendar cal_noSpan cal_hideRunning cal_startDay cal_format cal_ignoreDynamic cal_order cal_readerModule cal_limit cal_template cal_ctemplate cal_showQuantity cal_featured cal_keepCanonical RSTS',
        'tl_layout' => 'name rows headerHeight footerHeight cols widthLeft widthRight sections framework external modules minifyMarkup lightboxSize defaultImageDensities viewport titleTag cssClass addJQuery jquery addMooTools mootools externalJs scripts static width align',
    ];

    private const IMAGE_FIELDS = 'addImage overwriteMeta singleSRC alt imageTitle size imageUrl fullsize caption floating';

    /** Seiten- und Modularten als Positivliste, denn viele andere betreffen Anmeldung und Mitglieder. */
    private const ALLOWED_TYPES = [
        'tl_page' => ['root', 'regular', 'forward', 'redirect', 'error_404', 'error_503'],
        'tl_module' => ['navigation', 'customnav', 'breadcrumb', 'quicknav', 'quicklink', 'booknav', 'articlenav', 'sitemap', 'form', 'search', 'html', 'randomImage', 'newslist', 'newsreader', 'newsarchive', 'newsmenu', 'eventlist', 'eventreader', 'calendar', 'eventmenu', 'rocksolid_slider'],
        // Nur Mails nach einem Formular, nicht die zu Anmeldung, Passwort und Newsletter
        'tl_nc_notification' => ['core_form'],
    ];

    /** Tabellen von Contao und verbreiteten Erweiterungen. In sie darf nie ein Formular schreiben, das Claude eingestellt hat. */
    private const SYSTEM_TABLES = [
        'tl_article', 'tl_calendar', 'tl_calendar_events', 'tl_calendar_feed', 'tl_claude_mcp_log', 'tl_claude_mcp', 'tl_comments', 'tl_comments_notify', 'tl_content', 'tl_crawl_queue', 'tl_cron_job', 'tl_faq', 'tl_faq_category',
        'tl_favorites', 'tl_files', 'tl_form', 'tl_form_field', 'tl_image_size', 'tl_image_size_item', 'tl_job', 'tl_layout', 'tl_lead', 'tl_lead_data', 'tl_lead_export', 'tl_log', 'tl_member', 'tl_member_group',
        'tl_message_queue', 'tl_module', 'tl_nc_gateway', 'tl_nc_language', 'tl_nc_message', 'tl_nc_notification', 'tl_news', 'tl_news_archive', 'tl_news_feed', 'tl_newsletter', 'tl_newsletter_channel',
        'tl_newsletter_deny_list', 'tl_newsletter_recipients', 'tl_opt_in', 'tl_opt_in_related', 'tl_page', 'tl_preview_link', 'tl_remember_me', 'tl_rocksolid_slide', 'tl_rocksolid_slider', 'tl_search',
        'tl_search_index', 'tl_search_term', 'tl_session', 'tl_style', 'tl_style_sheet', 'tl_templates', 'tl_theme', 'tl_trusted_device', 'tl_undo', 'tl_user', 'tl_user_group', 'tl_version', 'tl_workflow',
    ];

    /** Als Ziel von Formularen gesperrt, zum Bearbeiten aber freigebbar. */
    private const OPTIONAL_TABLES = ['tl_rocksolid_slide', 'tl_rocksolid_slider'];

    private const BLOCKED_TYPES = [
        'tl_content' => ['unfiltered_html', 'php', 'login', 'lostPassword', 'closeAccount', 'personalData', 'registration', 'comments', 'template', 'close_account', 'change_password', 'lost_password', 'personal_data', 'two_factor', 'manage_passkeys'],
        'tl_form_field' => ['upload', 'password'],
    ];

    /** Auch über extra_fields nie erreichbar. */
    public const NEVER = [
        'id', 'pid', 'ptable', 'sorting', 'tstamp', 'protected', 'showProtected', 'groups', 'guests', 'includeChmod', 'cuser', 'cgroup', 'chmod', 'dns', 'useSSL', 'staticFiles', 'staticPlugins',
        'enableCsp', 'csp', 'cspReportOnly', 'mailerTransport', 'adminEmail', 'enforceTwoFactor', 'twoFactorJumpTo', 'unfilteredHtml', 'data', 'rsce_data',
        'sendViaEmail', 'recipient', 'format', 'storeValues', 'storeSession', 'allowTags', 'method', 'uploadFolder', 'storeFile', 'homeDir',
        'head', 'script', 'onload', 'analytics', 'template', 'editable', 'memberTpl', 'list_table', 'list_fields', 'list_where', 'list_search', 'list_sort', 'list_info', 'list_info_where', 'rss_feed',
    ];

    /** Auch über extra_types nie erreichbar: Anmeldung, Mitgliederdaten, freier Code, beliebige Tabellen. */
    public const NEVER_TYPES = ['unfiltered_html', 'php', 'template', 'login', 'logout', 'lostPassword', 'closeAccount', 'personalData', 'registration', 'changePassword', 'two_factor', 'close_account', 'change_password', 'lost_password', 'personal_data', 'manage_passkeys', 'subscribe', 'unsubscribe', 'comments', 'listing', 'upload', 'password', 'error_401', 'error_403'];

    private const BUNDLES = ['faq' => 'ContaoFaqBundle', 'faq_category' => 'ContaoFaqBundle', 'newsletter' => 'ContaoNewsletterBundle', 'newsletter_channel' => 'ContaoNewsletterBundle',
        'news' => 'ContaoNewsBundle', 'news_archive' => 'ContaoNewsBundle', 'event' => 'ContaoCalendarBundle', 'calendar' => 'ContaoCalendarBundle',
        'notification' => 'Terminal42NotificationCenterBundle', 'notification_message' => 'Terminal42NotificationCenterBundle', 'notification_text' => 'Terminal42NotificationCenterBundle'];

    public const BLOCKED_INPUTS = ['password', 'chmod', 'cud', 'upload'];

    /** Inhaltstypen, deren Erweiterung installiert ist. */
    public static function types(): array
    {
        $installed = System::getContainer()->getParameter('kernel.bundles');
        $types = array_filter(self::TYPES, static fn ($type) => !isset(self::BUNDLES[$type]) || isset($installed[self::BUNDLES[$type]]), ARRAY_FILTER_USE_KEY) + ExtensionTables::types();
        $types['content']['parents'] = [...$types['content']['parents'], ...ExtensionTables::withContent()];

        return $types;
    }

    public static function type(string $type): array
    {
        return self::types()[$type] ?? throw new ToolError('Unbekannter Typ „'.$type.'“. Erlaubt: '.implode(', ', array_keys(self::types())));
    }

    public static function byTable(string $table): string|null
    {
        foreach (self::types() as $type => $def) {
            if ($def['table'] === $table) {
                return $type;
            }
        }

        return null;
    }

    public static function isBlocked(string $table, string $field): bool
    {
        $dca = $GLOBALS['TL_DCA'][$table]['fields'][$field] ?? null;

        if (isset(ExtensionTables::types()[$table])) {
            return ExtensionTables::isBlocked($dca, $field);
        }

        $allowed = explode(' ', str_replace('IMG', self::IMAGE_FIELDS, self::FIELDS[$table] ?? ''));
        $extra = System::getContainer()->getParameter('contao_claude_mcp.extra_fields')[$table] ?? [];

        return !isset($dca['inputType'])
            || \in_array($field, self::NEVER, true)
            || !(\in_array($field, $allowed, true) || \in_array($field, $extra, true) || (\in_array('RSTS', $allowed, true) && self::isSliderField($field)))
            || \in_array($dca['inputType'], self::BLOCKED_INPUTS, true)
            || isset($dca['input_field_callback']);
    }

    /** Einstellungen des RockSolid-Sliders, ohne die Freitextfelder für eigene Klassen und Präfixe. */
    private static function isSliderField(string $field): bool
    {
        return str_starts_with($field, 'rsts_') && !\in_array($field, ['rsts_customSkin', 'rsts_cssPrefix', 'rsts_deepLinkPrefix'], true);
    }

    public static function assertType(string $table, mixed $type): void
    {
        $type = (string) $type;

        if (ThemeElement::is($type)) {
            if (null === ThemeElement::fields($table, $type)) {
                throw new ToolError(\sprintf('Für „%s“ gibt es an dieser Stelle keine Vorlage aus RockSolid Custom Elements. Bitte im Backend bearbeiten.', $type));
            }

            return;
        }

        $extra = System::getContainer()->getParameter('contao_claude_mcp.extra_types')[$table] ?? [];

        if ('' !== $type && (
            \in_array($type, self::BLOCKED_TYPES[$table] ?? [], true)
            || (isset(self::ALLOWED_TYPES[$table]) && !\in_array($type, [...self::ALLOWED_TYPES[$table], ...$extra], true))
        )) {
            throw new ToolError(\sprintf('Einträge der Art „%s“ sind für Claude gesperrt. Bitte im Backend bearbeiten.', $type));
        }
    }

    public static function assertValue(string $table, string $field, mixed $value): void
    {
        self::assertInput($GLOBALS['TL_DCA'][$table]['fields'][$field] ?? [], $field, $value);
        'type' === $field && self::assertType($table, $value);

        if ('tl_form' === $table && 'targetTable' === $field && '' !== (string) $value && !self::isFormTable((string) $value)) {
            throw new ToolError(\sprintf('targetTable: Die Tabelle „%s“ ist für Claude gesperrt. Der Betreiber gibt Tabellen für Formulare in config/config.yaml unter form_tables frei.', $value));
        }
    }

    /** Hat der Betreiber diese Tabelle als Ziel für Formulare freigegeben? */
    public static function isFormTable(string $table): bool
    {
        foreach (System::getContainer()->getParameter('contao_claude_mcp.form_tables') as $pattern) {
            if (fnmatch($pattern, $table)) {
                return !\in_array($table, self::SYSTEM_TABLES, true);
            }
        }

        return false;
    }

    /** Für die Konfiguration: eigene Tabellen, höchstens mit einem * am Ende, und nichts, was Contao selbst gehört. */
    public static function isSafeFormPattern(string $pattern): bool
    {
        return 1 === preg_match('~^tl_[a-z0-9_]+\*?$~D', $pattern) && !array_filter(self::SYSTEM_TABLES, static fn ($table) => fnmatch($pattern, $table));
    }

    /** Tabellen anderer Erweiterungen: wie bei Formularen, zusätzlich ein einzelnes * für alle. */
    public static function isSafeTablePattern(string $pattern): bool
    {
        return '*' === $pattern || self::isSafeFormPattern($pattern) || \in_array($pattern, self::OPTIONAL_TABLES, true);
    }

    /** Hat der Betreiber diese Tabelle einer Erweiterung freigegeben? */
    public static function isExtensionTable(string $table): bool
    {
        if (\in_array($table, array_diff(self::SYSTEM_TABLES, self::OPTIONAL_TABLES), true)) {
            return false;
        }

        return (bool) array_filter(System::getContainer()->getParameter('contao_claude_mcp.tables'), static fn ($pattern) => fnmatch($pattern, $table));
    }

    /** Gehört die Tabelle zu Contao oder wird sie aus Sicherheitsgründen nie angeboten? */
    public static function isSystemTable(string $table): bool
    {
        return \in_array($table, array_diff(self::SYSTEM_TABLES, self::OPTIONAL_TABLES), true);
    }

    public static function assertInput(array $dca, string $field, mixed $value): void
    {
        if (\is_array($value) && !($dca['eval']['multiple'] ?? false) && \in_array($dca['inputType'] ?? '', ['select', 'radio', 'text', 'textarea', 'checkbox'], true)) {
            throw new ToolError($field.': Hier ist nur ein einzelner Wert erlaubt.');
        }

        self::assertHarmlessText($field, $value);
    }

    /** Eingaben anderer Besucher aus Formularen dürfen nicht in Seiten oder Adressen eingesetzt werden. */
    private static function assertHarmlessText(string $field, mixed $value): void
    {
        if (\is_array($value)) {
            array_walk($value, static fn ($v) => self::assertHarmlessText($field, $v));

            return;
        }

        if (!\is_string($value)) {
            return;
        }

        $text = str_replace(['[{]', '[}]'], ['{{', '}}'], html_entity_decode(html_entity_decode($value, ENT_QUOTES | ENT_HTML5), ENT_QUOTES | ENT_HTML5));

        if (false !== stripos($text, 'form_session') || preg_match('/\{\{\s*form_|\{\{[^}:|?]*\{\{/i', $text)) {
            throw new ToolError($field.': Platzhalter mit Formulardaten sind für Claude gesperrt.');
        }
    }
}
