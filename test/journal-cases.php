<?php
/* Cases for the journal of costrel-watch (include/journal.php) and its use in the plan and the
   restore, printed as JSON keyed by case; test/run.sh checks them. No disk, no inotifywait: stat
   and walk are fakes. */
declare(strict_types=1);
$inc = '/usr/local/emhttp/plugins/costrel/include';
foreach (['base', 'model', 'inventory', 'assign', 'cold', 'plan', 'run', 'restore', 'journal'] as $m) require_once "$inc/$m.php";
$out = [];

// ---- format: hostile names (tab, newline, backslash, not UTF-8) survive; damage is refused
$j = costrel_journal_empty();
$j['since'] = 7; $j['why'] = 'start';
$j['files']['m']["Filme/a\tb\nc\\d/\xff.mkv"] = ['w', 10, 5, 3];
$j['files']['m']['Filme/x'] = ['d', 11, 0, 0];
$j['moves'][] = [12, 'm', "Alt\tA", 'Neu', true];
$t = costrel_journal_serialize($j);
$back = costrel_journal_parse($t);
$out['roundtrip'] = $back === $j;
$out['truncated'] = costrel_journal_parse(implode("\n", array_slice(explode("\n", $t), 0, 3)) . "\n") === null;
$out['badcount'] = costrel_journal_parse(str_replace('#end 3', '#end 4', $t)) === null;

// ---- events
$files = [   // what stat and walk see
  '/mnt/user/m/A/a' => [10, 100], '/mnt/user/m/A/h' => [20, 200], '/mnt/user/m/F/f' => [30, 300],
  '/mnt/user/n/G/g' => [40, 400],
];
$ctx = [
  'roots' => ['m' => '/mnt/user/m', 'n' => '/mnt/user/n'],
  'stat' => static fn(string $abs): ?array => $files[$abs] ?? null,
  'walk' => static fn(string $abs): array => $abs === '/mnt/user/m/B' ? [['x', 3, 9], ['s/y', 4, 8]] : [],
];
$j = costrel_journal_empty(); $hold = []; $msgs = [];
$ev = static function (string $e, string $c, string $p, int $t) use (&$j, &$hold, &$msgs, $ctx) {
  $m = costrel_journal_event($j, $hold, $e, $c, $p, $t, $ctx);
  if ($m !== '') $msgs[] = $m;
};
$ev('CLOSE_WRITE,CLOSE', '0', '/mnt/user/m/A/a', 100);
$ev('CREATE', '0', '/mnt/user/m/A/h', 101);                     // a hard link: no CLOSE_WRITE
$ev('CREATE,ISDIR', '0', '/mnt/user/m/B', 102);                 // files written before its watch
$ev('MOVED_FROM,ISDIR', '1a', '/mnt/user/m/B', 103);
$ev('MOVED_TO,ISDIR', '1a', '/mnt/user/m/C', 103);
$ev('MOVED_FROM', '1b', '/mnt/user/m/A/a', 104);
$ev('MOVED_TO', '1b', '/mnt/user/m/A/b', 104);
$ev('DELETE', '0', '/mnt/user/m/D/old', 105);
$ev('MOVED_FROM', '1c', '/mnt/user/m/D/tmp', 106);              // renamed over the deleted name
$ev('MOVED_TO', '1c', '/mnt/user/m/D/old', 106);
$ev('DELETE', '0', '/mnt/user/m/A/h', 107);
$ev('MOVED_FROM,ISDIR', '1d', '/mnt/user/m/E', 108);            // moved out of the share
$ev('MOVED_TO', '0', '/mnt/user/m/F/f', 109);                   // moved in from outside
$ev('MOVED_FROM', '1e', '/mnt/user/m/G/g', 110);                // to another source share
$ev('MOVED_TO', '1e', '/mnt/user/n/G/g', 110);
$ev('CLOSE_WRITE,CLOSE', '0', '/mnt/user/other/z', 111);        // not a source
$ev('DELETE,ISDIR', '0', '/mnt/user/m/C', 112);                 // its files went one by one
$ev('MOVED_FROM', '1f', '/mnt/user/m/H/h', 113);                // no MOVED_TO arrives
costrel_journal_flush_hold($j, $hold, 120, 2);
$ev('Q_OVERFLOW', '0', '', 121);
$out['events'] = ['files' => $j['files'], 'moves' => $j['moves'], 'since' => $j['since'], 'why' => $j['why'], 'msgs' => $msgs, 'hold' => $hold];

// ---- a new folder listed again: only what changed is written anew
$l = costrel_journal_empty();
$l['files']['m'] = ['N/a' => ['w', 5, 786432, 7], 'N/b' => ['w', 5, 3, 8]];
$c1 = costrel_journal_list($l, 'm', 'N', [['a', 5242880, 9], ['b', 3, 8], ['c', 1, 1]], 50);
$c2 = costrel_journal_list($l, 'm', 'N', [['a', 5242880, 9], ['b', 3, 8], ['c', 1, 1]], 60);
$out['relist'] = ['changed' => [$c1, $c2], 'files' => $l['files']['m']];

// ---- resolve: an inventory path after the moves later than its scan
$r = costrel_journal_empty();
$r['moves'] = [[50, 'm', 'Old', 'New', true], [60, 'm', 'New/a', 'New/b', false], [70, 'm', 'Out', '', true], [20, 'm', 'Early', 'Late', true]];
$r['files']['m'] = ['New/b' => ['w', 61, 9, 99], 'Del/x' => ['d', 80, 0, 0], 'Old/d' => ['d', 30, 0, 0]];
$out['resolve'] = [
  costrel_journal_resolve($r, 'm', 'Old/a', 40),      // -> New/a -> New/b, written after
  costrel_journal_resolve($r, 'm', 'Out/z', 40),      // moved out: gone
  costrel_journal_resolve($r, 'm', 'Del/x', 40),      // deleted after the scan
  costrel_journal_resolve($r, 'm', 'Early/e', 40),    // the move was before the scan
  costrel_journal_resolve($r, 'm', 'Old/d', 40),      // deleted before the scan: not this file
  costrel_journal_resolve($r, 'other', 'Old/a', 40),
];

// ---- prune: older than the keep time, shares that are no longer sources
$p = costrel_journal_empty();
$p['files'] = ['m' => ['a' => ['w', 10, 1, 1], 'b' => ['d', 30, 0, 0]], 'gone' => ['c' => ['w', 40, 1, 1]]];
$p['moves'] = [[10, 'm', 'x', 'y', true], [30, 'm', 'y', 'z', true]];
$p = costrel_journal_prune($p, 20, ['m' => true], 100);
$out['prune'] = ['files' => $p['files'], 'moves' => $p['moves']];
$kg = ['created' => 1, 'slots' => ['disk1' => ['id' => 'A', 'scanned' => 5000, 'files' => 0, 'bytes' => 0]], 'rows' => []];
$km = ['disks' => ['aaaaaa' => ['state' => 'active', 'last_run' => ['synced' => 3000]], 'bbbbbb' => ['state' => 'active'],
                   'cccccc' => ['state' => 'retired', 'last_run' => ['synced' => 10]]]];
$out['keep_after'] = costrel_journal_keep_after($kg, $km);

// ---- units only the journal knows (new since the last scan)
$u = costrel_journal_empty();
$u['files']['m'] = ['Filme/Neu/a' => ['w', 5, 1, 1], 'Filme/Neu/b' => ['w', 9, 5000, 1], 'Filme/Alt/c' => ['w', 5, 1, 1], 'Filme/Weg/d' => ['d', 5, 0, 0]];
$out['units'] = costrel_journal_units($u, 'm', 2, [], ['Filme/Alt' => true]);

// ---- pending per cold disk
$m = ['sources' => ['aaaaab' => ['share' => 'm', 'depth' => 1, 'excludes' => []]],
      'disks' => ['d1d1d1' => ['label' => 'm1', 'source' => 'aaaaab', 'state' => 'active', 'capacity' => 1000, 'order' => 1, 'last_run' => ['synced' => 100]],
                  'd2d2d2' => ['label' => 'm2', 'source' => 'aaaaab', 'state' => 'active', 'capacity' => 1000, 'order' => 2],
                  'd3d3d3' => ['label' => 'm3', 'source' => 'aaaaab', 'state' => 'planned', 'capacity' => 1000, 'order' => 3]],
      'retired_slots' => []];
$ent = static fn(?string $d, int $since = 1) => ['disk' => $d, 'from' => '', 'size' => 1, 'base' => 1, 'since' => $since, 'gone' => 0, 'ready' => 0];
$assign = ['version' => 1, 'sources' => ['aaaaab' => ['split' => [], 'units' => [
  'A' => $ent('d1d1d1'), 'Q' => $ent('d1d1d1'), 'M' => $ent('d1d1d1', 150), 'R' => $ent('d1d1d1'), 'S' => $ent('d1d1d1'),
  'C' => $ent('d2d2d2'), 'P' => $ent('d3d3d3')]]]];
$g = ['created' => 1, 'slots' => ['disk1' => ['id' => 'X', 'scanned' => 90, 'files' => 3, 'bytes' => 3]],
      'rows' => ['disk1' => [['m', 'A/1', 1, 1, 1], ['m', 'M/1', 700, 1, 700], ['m', 'C/1', 1, 1, 1], ['m', 'R/1', 1, 1, 1]]]];
$pj = costrel_journal_empty();
$pj['since'] = 80;
$pj['files']['m'] = ['A/new' => ['w', 150, 10, 1], 'A/old' => ['w', 50, 99, 1], 'Q/busy' => ['w', 995, 5, 1],
                     'M/x' => ['w', 160, 3, 1], 'C/y' => ['w', 10, 1, 1], 'C/z' => ['d', 20, 0, 0],
                     'N/n' => ['w', 170, 4, 1], 'P/p' => ['w', 170, 6, 1], 'S/gone' => ['d', 170, 0, 0]];
$pj['moves'] = [[180, 'm', 'R', 'R2', true], [181, 'm', 'A/.tmp.x', 'A/x', false]];
$out['pending'] = costrel_journal_pending($pj, true, $m, $assign, $g, 1000, 600);
$out['pending_late'] = costrel_journal_pending(['since' => 120] + $pj, true, $m, $assign, $g, 1000, 600)['disks'][0]['complete'];
$out['pending_off'] = costrel_journal_pending($pj, false, $m, $assign, $g, 1000, 600)['disks'][0]['complete'];

// ---- the plan with the journal (present mode, disk3 failed; cold disk kkkkkk)
$pm = ['sources' => ['aaaaab' => ['share' => 'm', 'depth' => 1, 'excludes' => []]],
       'disks' => ['kkkkkk' => ['label' => 'k1', 'source' => 'aaaaab', 'state' => 'active', 'capacity' => 1000, 'order' => 1]], 'retired_slots' => []];
$pg = ['created' => 1, 'slots' => ['disk1' => ['id' => 'A', 'scanned' => 900, 'files' => 1, 'bytes' => 1], 'disk3' => ['id' => 'B', 'scanned' => 1000, 'files' => 5, 'bytes' => 5]],
       'rows' => ['disk1' => [['m', 'S/surv', 1, 1, 1]],
                  'disk3' => [['m', 'C/c', 1, 1, 1], ['m', 'Gone/g', 1, 1, 1], ['m', 'X/x', 5, 50, 5], ['m', 'R/r', 2, 20, 2], ['m', 'Keep/k', 3, 30, 3]]]];
$cold = ['kkkkkk' => ['rows' => [['m', 'Neu/n', 4, 40], ['m', 'X/x', 7, 70], ['m', 'R/r', 2, 20], ['m', 'Keep/k', 3, 30]]]];
$jj = costrel_journal_empty();
$jj['since'] = 50;
$jj['moves'] = [[1100, 'm', 'C', 'Moved', true], [1100, 'm', 'R/r', 'R/r2', false], [500, 'm', 'Keep/k', 'Keep/k2', false]];
$jj['files']['m'] = ['Gone/g' => ['d', 1100, 0, 0], 'X/x' => ['w', 1100, 7, 70], 'Neu/n' => ['w', 1100, 4, 40], 'Pres/p' => ['w', 1100, 1, 1], 'Old/o' => ['w', 10, 1, 1]];
$present = ['m' => ['Moved/c' => true, 'Pres/p' => true]];
$after = ['disk1' => 900, 'disk3' => 1000];
[$rep, $lists] = costrel_plan_compute($pg, ['disk3'], $present, $pm, ['version' => 1, 'sources' => []], $cold, $jj, $after, ['complete' => true]);
$out['plan'] = ['rep' => $rep['sources']['aaaaab'], 'lists' => $lists, 'journal' => $rep['journal']];
[$rep2, $lists2] = costrel_plan_compute($pg, ['disk3'], null, $pm, ['version' => 1, 'sources' => []], $cold, $jj, $after, []);
$out['plan_slots'] = ['rep' => $rep2['sources']['aaaaab'], 'lists' => $lists2];
[$rep3] = costrel_plan_compute($pg, ['disk3'], $present, $pm, ['version' => 1, 'sources' => []], $cold);
$out['plan_nojournal'] = $rep3['sources']['aaaaab']['lost'];

// ---- restore: a file that came after the inventory goes to the only failed slot
$rctx = ['share' => 'm', 'depth' => 1, 'split' => [], 'failed' => ['disk3']];
$out['restore_one'] = costrel_restore_items($rctx, ['m/Neu/n', 'm/X/x'], ['X/x' => 'disk3'], ['disk3' => '/mnt/disk3'], false, [], []);
$out['restore_two'] = costrel_restore_items(['failed' => ['disk3', 'disk4']] + $rctx, ['m/Neu/n'], [], ['disk3' => '/mnt/disk3', 'disk4' => '/mnt/disk4'], false, [], []);

echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
