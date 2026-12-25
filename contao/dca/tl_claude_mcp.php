<?php

// Tabelle des eigenen MCP-Zugangs: Zugriffsschlüssel, Anmeldecodes, Upload-Links.
// Gespeichert werden nur SHA-256-Prüfsummen, nie die Schlüssel selbst. Kein Backend-Modul.
$GLOBALS['TL_DCA']['tl_claude_mcp'] = [
    'config' => [
        'sql' => ['keys' => ['id' => 'primary', 'hash' => 'unique', 'family' => 'index', 'expires' => 'index']],
    ],
    'fields' => [
        'id' => ['sql' => 'int(10) unsigned NOT NULL auto_increment'],
        'tstamp' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'kind' => ['sql' => "varchar(16) NOT NULL default ''"],
        'hash' => ['sql' => "varchar(64) NOT NULL default ''"],
        'family' => ['sql' => "varchar(32) NOT NULL default ''"],
        'started' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'expires' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'used' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'user' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'client' => ['sql' => "varchar(255) NOT NULL default ''"],
        'scope' => ['sql' => "varchar(64) NOT NULL default ''"],
        'data' => ['sql' => 'text NULL'],
    ],
];
