<?php

use Contao\BackendUser;
use Contao\DataContainer;
use Contao\DC_Table;

// Protokoll: wer über Claude was geändert hat oder ändern wollte. Inhalte stehen im Versionsverlauf, hier nur Eintrag und Feldnamen.
$GLOBALS['TL_DCA']['tl_claude_mcp_log'] = [
    'config' => [
        'dataContainer' => DC_Table::class,
        'closed' => true,
        'notEditable' => true,
        'notCopyable' => true,
        'notCreatable' => true,
        'notDeletable' => true,
        'notSortable' => true,
        // Wer kein Administrator ist, sieht nur eigene Einträge
        'onload_callback' => [static function (): void {
            $user = BackendUser::getInstance();
            $user->isAdmin || $GLOBALS['TL_DCA']['tl_claude_mcp_log']['list']['sorting']['filter'][] = ['username=?', $user->username];
        }],
        'sql' => ['keys' => ['id' => 'primary', 'tstamp' => 'index']],
    ],
    'list' => [
        'sorting' => ['mode' => DataContainer::MODE_SORTABLE, 'fields' => ['tstamp DESC'], 'panelLayout' => 'filter;sort,search,limit'],
        'label' => ['fields' => ['tstamp', 'username', 'tool', 'target', 'status'], 'showColumns' => true],
        'operations' => ['show' => ['href' => 'act=show', 'icon' => 'show.svg']],
    ],
    'fields' => [
        'id' => ['sql' => 'int(10) unsigned NOT NULL auto_increment'],
        'tstamp' => ['label' => &$GLOBALS['TL_LANG']['tl_claude_mcp_log']['tstamp'], 'sorting' => true, 'flag' => DataContainer::SORT_DAY_DESC, 'eval' => ['rgxp' => 'datim'], 'sql' => 'int(10) unsigned NOT NULL default 0'],
        'username' => ['label' => &$GLOBALS['TL_LANG']['tl_claude_mcp_log']['username'], 'filter' => true, 'sorting' => true, 'search' => true, 'sql' => "varchar(255) NOT NULL default ''"],
        'client' => ['label' => &$GLOBALS['TL_LANG']['tl_claude_mcp_log']['client'], 'filter' => true, 'sql' => "varchar(64) NOT NULL default ''"],
        'tool' => ['label' => &$GLOBALS['TL_LANG']['tl_claude_mcp_log']['tool'], 'filter' => true, 'sorting' => true, 'sql' => "varchar(64) NOT NULL default ''"],
        'target' => ['label' => &$GLOBALS['TL_LANG']['tl_claude_mcp_log']['target'], 'search' => true, 'sql' => "varchar(255) NOT NULL default ''"],
        'status' => ['label' => &$GLOBALS['TL_LANG']['tl_claude_mcp_log']['status'], 'filter' => true, 'reference' => &$GLOBALS['TL_LANG']['tl_claude_mcp_log']['states'], 'sql' => "varchar(16) NOT NULL default ''"],
        'details' => ['label' => &$GLOBALS['TL_LANG']['tl_claude_mcp_log']['details'], 'search' => true, 'sql' => 'text NULL'],
    ],
];
