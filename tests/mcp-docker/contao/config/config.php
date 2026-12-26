<?php

// Erweiterung zum Testen: Sammlung (mit Veröffentlichen) > Rezept (sortiert), dazu eine Tabelle ohne Veröffentlichen
$GLOBALS['BE_MOD']['content']['rezepte'] = ['tables' => ['tl_rezept_sammlung', 'tl_rezept', 'tl_content']];
$GLOBALS['BE_MOD']['content']['zutaten'] = ['tables' => ['tl_rezept_zutat']];
$GLOBALS['BE_MOD']['content']['geheim'] = ['tables' => ['tl_geheim']];
$GLOBALS['TL_PERMISSIONS'][] = 'rezepte';
