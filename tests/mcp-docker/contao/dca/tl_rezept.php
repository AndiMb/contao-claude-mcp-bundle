<?php

use Contao\DataContainer;
use Contao\DC_Table;

$GLOBALS['TL_DCA']['tl_rezept'] = [
    'config' => ['dataContainer' => DC_Table::class, 'ptable' => 'tl_rezept_sammlung', 'ctable' => ['tl_content'], 'enableVersioning' => true, 'sql' => ['keys' => ['id' => 'primary', 'pid' => 'index']]],
    'list' => ['sorting' => ['mode' => DataContainer::MODE_PARENT, 'fields' => ['sorting'], 'headerFields' => ['title']], 'label' => ['fields' => ['name']]],
    'palettes' => ['default' => '{title_legend},name,portionen,zubereitung,geprueft_am;{publish_legend},versteckt'],
    'fields' => [
        'id' => ['sql' => 'int(10) unsigned NOT NULL auto_increment'],
        'pid' => ['foreignKey' => 'tl_rezept_sammlung.title', 'relation' => ['type' => 'belongsTo', 'load' => 'lazy'], 'sql' => 'int(10) unsigned NOT NULL default 0'],
        'sorting' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'tstamp' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'name' => ['inputType' => 'text', 'eval' => ['mandatory' => true, 'maxlength' => 255], 'sql' => "varchar(255) NOT NULL default ''"],
        'portionen' => ['inputType' => 'text', 'eval' => ['rgxp' => 'natural'], 'sql' => 'smallint(5) unsigned NOT NULL default 4'],
        'zubereitung' => ['inputType' => 'textarea', 'eval' => ['rte' => 'tinyMCE'], 'sql' => 'mediumtext NULL'],
        'geprueft_am' => ['inputType' => 'text', 'eval' => ['rgxp' => 'date', 'datepicker' => true], 'sql' => "varchar(10) NOT NULL default ''"],
        'versteckt' => ['inputType' => 'checkbox', 'reverseToggle' => true, 'sql' => ['type' => 'boolean', 'default' => false]],
    ],
];
