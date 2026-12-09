<?php
/* test helper: adds a move to the journal in RAM, stamped now (as costrel-watch would).
   php journal-add.php <share> <from> <to> <0|1 folder>   |   php journal-add.php --clear */
declare(strict_types=1);
$inc = '/usr/local/emhttp/plugins/costrel/include';
foreach (['base', 'model', 'inventory', 'journal'] as $m) require_once "$inc/$m.php";
@mkdir(costrel_watch_dir(), 0755, true);
if (($argv[1] ?? '') === '--clear') { costrel_journal_save(costrel_journal_empty(), false); exit(0); }
[, $share, $from, $to, $dir] = $argv;
$j = costrel_journal_load();
$j['moves'][] = [time(), $share, $from, $to, $dir === '1'];
costrel_journal_save($j, false);
