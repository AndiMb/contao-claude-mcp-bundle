<?php

// Eigenes Recht in Benutzern und Benutzergruppen, siehe contao/dca/tl_user_group.php
$GLOBALS['TL_PERMISSIONS'][] = 'claudemcp';

// Protokoll aller Änderungen über Claude, nur zum Lesen
$GLOBALS['BE_MOD']['system']['claude_mcp_log'] = ['tables' => ['tl_claude_mcp_log']];
