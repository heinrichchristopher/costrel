<?php
/* test helper: php test/t.php '<php code returning a value>' -> the value as JSON.
   Loads the installed plugin's modules (the suite copies src/ to / first). */
declare(strict_types=1);
$inc = '/usr/local/emhttp/plugins/costrel/include';
foreach (['base', 'array', 'model', 'inventory', 'assign', 'cold', 'plan', 'setup', 'run', 'verify', 'restore', 'journal', 'auto', 'gui', 'progress', 'status'] as $m) require_once "$inc/$m.php";
date_default_timezone_set('UTC');
$r = eval('return ' . $argv[1] . ';');
echo json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
