<?php

use Contao\BackendUser;
use Contao\DataContainer;
use Contao\DC_Table;

$GLOBALS['TL_DCA']['tl_rezept_sammlung'] = [
    'config' => ['dataContainer' => DC_Table::class, 'ctable' => ['tl_rezept'], 'enableVersioning' => true, 'sql' => ['keys' => ['id' => 'primary']], 'onload_callback' => [
        // Rechteprüfung, wie sie viele ältere Erweiterungen selbst mitbringen
        static function (): void {
            $user = BackendUser::getInstance();
            $user->isAdmin || $GLOBALS['TL_DCA']['tl_rezept_sammlung']['list']['sorting']['root'] = [1];
        },
    ]],
    'list' => ['sorting' => ['mode' => DataContainer::MODE_SORTED, 'fields' => ['title'], 'flag' => 1], 'label' => ['fields' => ['title']], 'operations' => ['edit' => ['href' => 'act=edit', 'icon' => 'edit.svg']]],
    'palettes' => ['default' => '{title_legend},title,api_key;{publish_legend},published'],
    'fields' => [
        'id' => ['sql' => 'int(10) unsigned NOT NULL auto_increment'],
        'tstamp' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'title' => ['inputType' => 'text', 'eval' => ['mandatory' => true, 'maxlength' => 255], 'sql' => "varchar(255) NOT NULL default ''"],
        'api_key' => ['inputType' => 'text', 'sql' => "varchar(255) NOT NULL default 'streng-geheim'"],
        'published' => ['inputType' => 'checkbox', 'toggle' => true, 'sql' => ['type' => 'boolean', 'default' => false]],
    ],
];
