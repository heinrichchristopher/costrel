<?php
/* Cases for renames (docs/KONZEPT.md, Randfälle: Ordner werden umbenannt): the journal's moves,
   the assignment following a renamed unit, the renames of a run and the plan's names. Printed as
   JSON keyed by case; test/run.sh checks them. Disks: D = dddddd (this run), E = eeeeee. */
declare(strict_types=1);
$inc = '/usr/local/emhttp/plugins/costrel/include';
foreach (['base', 'model', 'inventory', 'journal', 'assign', 'cold', 'plan', 'run'] as $m) require_once "$inc/$m.php";
$out = [];
$mv = static fn(int $t, string $from, string $to, bool $dir) => [$t, 'm', $from, $to, $dir];

// ---- journal: forward through moves
$moves = [$mv(10, 'Filme/A', 'Filme/B', true), $mv(11, 'Filme/B/x.mkv', 'Filme/B/y.mkv', false),
          $mv(12, 'Filme', 'Movies', true), $mv(13, 'Movies/Weg', '', true)];
$out['fwd'] = [
  costrel_journal_forward($moves, 'Filme/A/x.mkv'),        // folder, file, parent: Movies/B/y.mkv
  costrel_journal_forward($moves, 'Filme/A/z.mkv'),        // Movies/B/z.mkv
  costrel_journal_forward($moves, 'Filme/A', true),        // Movies/B
  costrel_journal_forward($moves, 'Filme/Weg/w'),          // left the share: null
  costrel_journal_forward($moves, 'Filmeabc/q'),           // a name that only starts the same: unchanged
  costrel_journal_forward([$mv(1, 'F/x', 'F/y', false)], 'F/x', true),   // a file move never takes a folder
];
$jx = ['moves' => [[5, 'm', 'a', 'b', true], [6, 'n', 'a', 'b', true], [7, 'm', 'c', 'd', false]]];
$out['moves_after'] = array_column(costrel_journal_moves($jx, 'm', 6), 0);    // inclusive, one share: [7]

// ---- assignment: which renames
$ent = static fn(?string $d, string $from = '', int $gone = 0, array $ren = []) => ['disk' => $d, 'from' => $from, 'size' => 1, 'base' => 1, 'since' => 1, 'gone' => $gone, 'ready' => 0] + ($ren ? ['renamed' => $ren] : []);
$units = static fn(array $names) => array_fill_keys($names, ['used' => 1]);
$out['ren_journal'] = costrel_assign_renames_journal(
  ['Filme/A' => $ent('dddddd'), 'Filme/' => $ent('dddddd'), 'Serien/S' => $ent('dddddd'), 'Serien/T' => $ent('dddddd'),
   'Serien/U' => $ent('dddddd'), 'Serien/Hier' => $ent('dddddd'), 'Serien/Taken' => $ent('dddddd'), 'Serien/Z' => $ent('dddddd')],
  $units(['Movies/A', 'Movies/', 'Serien/S2', 'Serien/Deep/T', 'Serien/Hier', 'Serien/Taken', 'Serien/Z2']),
  [$mv(1, 'Filme', 'Movies', true), $mv(2, 'Serien/S', 'Serien/S2', true), $mv(3, 'Serien/T', 'Serien/Deep/T', true),
   $mv(4, 'Serien/U', '', true), $mv(5, 'Serien/Hier', 'Serien/Hier2', true), $mv(6, 'Serien/Z', 'Serien/Taken', true)],
  2, []);
$cold = ['Filme/Alt' => ['a.mkv' => [10, 100], 'sub/b.nfo' => [2, 20]], 'Filme/Other' => ['o.mkv' => [5, 50]]];
$new = ['Filme/Neu' => ['a.mkv' => [10, 100], 'sub/b.nfo' => [2, 20], 'extra.srt' => [1, 1]], 'Filme/Anders' => ['o.mkv' => [5, 51]],
        'Filme/Aaa' => ['a.mkv' => [10, 100]]];
$out['ren_same'] = costrel_assign_renames_same(
  ['Filme/Alt' => $ent('dddddd'), 'Filme/Other' => $ent('dddddd'), 'Filme/Da' => $ent('dddddd'), 'Filme/' => $ent('dddddd')],
  $units(['Filme/Neu', 'Filme/Anders', 'Filme/Aaa', 'Filme/Da']), [],
  static fn(string $u, array $e) => $cold[$u] ?? [], static fn(string $u) => $new[$u] ?? []);
$out['ren_same_taken'] = costrel_assign_renames_same(['Filme/Alt' => $ent('dddddd')], $units(['Filme/Neu']), ['Filme/Neu' => true],
  static fn(string $u, array $e) => $cold[$u] ?? [], static fn(string $u) => $new[$u] ?? []);
$out['split_follow'] = [
  costrel_assign_split_follow(['Serien/X'], [$mv(1, 'Serien/X', 'Serien/Y', true)], ['Serien/Y/Season 1/e']),
  costrel_assign_split_follow(['Serien/X'], [$mv(1, 'Serien/X', 'Serien/Y', true)], ['Serien/X/Season 1/e']),   // still something under X
];

// ---- assignment: the entry follows (disks of 1000 bytes; D, E active, P planned)
$cfg = ['ASSIGN_BUFFER_PCT' => '7.5', 'ASSIGN_HARD_PCT' => '98'];
$disk = fn($label, $state = 'active') => ['label' => $label, 'state' => $state, 'capacity' => 1000, 'order' => 0];
$set = ['dddddd' => $disk('D'), 'eeeeee' => $disk('E'), 'pppppp' => $disk('P', 'planned')];
$show = static fn(array $t) => array_map(static fn($e) => ($e['disk'] ?? 'null') . ($e['from'] !== '' ? "<$e[from]" : '') . ($e['gone'] ? ' gone' : '')
                                         . (isset($e['renamed']) ? ' ' . json_encode($e['renamed']) : ''), $t);
[$t, $r] = costrel_assign_source(
  ['A' => $ent('dddddd'), 'M' => $ent('eeeeee', 'dddddd'), 'P' => $ent('pppppp'), 'C' => $ent('dddddd', '', 0, ['dddddd' => 'C0']),
   'R' => $ent('dddddd', '', 0, ['dddddd' => 'R0']), 'G' => $ent('dddddd', '', 50), 'X' => $ent('dddddd'), 'Y' => $ent('eeeeee')],
  $units(['A2', 'M2', 'P2', 'C2', 'R0', 'G2', 'Y', 'X2']), $set, $cfg, 100, [],
  ['A' => ['A2', 'journal'], 'M' => ['M2', 'journal'], 'P' => ['P2', 'same files'], 'C' => ['C2', 'journal'], 'R' => ['R0', 'journal'],
   'G' => ['G2', 'journal'], 'X' => ['Y', 'journal'], 'Q' => ['X2', 'journal']]);
$out['follow'] = $show($t);
$out['follow_report'] = $r['renamed'];
// a mark only while that disk still holds the copy
[$t2] = costrel_assign_source(['B' => $ent('eeeeee', '', 0, ['dddddd' => 'B0', 'eeeeee' => 'B1'])], $units(['B']), $set, $cfg, 100);
$out['marks_kept'] = $show($t2);

// ---- run: the renames
$re = ['F/A2' => $ent('dddddd', '', 0, ['dddddd' => 'F/A']), 'F/' => $ent('dddddd'), 'G/' => $ent('dddddd', '', 0, ['dddddd' => 'H/']),
       'F/K' => $ent('dddddd'), 'F/L' => $ent('dddddd'), 'F/Away' => $ent('eeeeee'), 'F/Out' => $ent('eeeeee', 'dddddd'),
       'F/Old' => $ent('eeeeee', 'dddddd', 0, ['dddddd' => 'F/Older'])];
$paths = ['F/A/1.mkv', 'F/A/s/2.mkv', 'H/lose.nfo', 'F/K/a', "F/K/-x\ty", 'F/K/taken', 'F/K/t2', 'F/L/l', 'F/Gone/g', 'F/Older/o'];
$rmoves = [$mv(10, 'F/K/a', 'F/K/b', false), $mv(11, "F/K/-x\ty", "F/K/neu\nz", false), $mv(12, 'F/K/t2', 'F/K/taken', false),
           $mv(13, 'F/L/l', 'F/Away/l', false), $mv(14, 'F/Gone', '', true)];
[$ops, $exempt, $after, $away] = costrel_run_renames('dddddd', 2, [], $re, $paths, $rmoves);
$out['run_ops'] = $ops;
$out['run_exempt'] = array_map('strval', array_keys($exempt));
$out['run_away'] = $away;
$out['run_after'] = $after;
$m = ['sources' => ['ssssss' => ['share' => 'm', 'depth' => 2, 'excludes' => []]],
      'disks' => ['dddddd' => ['label' => 'm1', 'source' => 'ssssss', 'state' => 'active', 'capacity' => 1000, 'order' => 0],
                  'eeeeee' => ['label' => 'm2', 'source' => 'ssssss', 'state' => 'active', 'capacity' => 1000, 'order' => 1]]];
$rcfg = ['BRAKE_FILES_PCT' => '2', 'BRAKE_BYTES_PCT' => '5', 'RUN_GONE_GRACE_DAYS' => '30'];
$scan = array_map(static fn($p) => ['m', $p, 1, 1, 0], $paths);
$plan = costrel_run_plan('dddddd', $m, $re, [], $scan, $rcfg, 1000, $rmoves);
$out['plan_copy'] = array_map(static fn($x) => $x['unit'] . ($x['first'] ? ':first' : ''), $plan['copy']);
$out['plan_unknown'] = array_column($plan['unknown'], 'unit');
$out['plan_marks'] = $plan['marks'];
// brake: a deletion the journal explains as a move does not count
$bp = ['disk' => 'dddddd', 'totals' => ['files' => 100, 'bytes' => 100], 'copy' => [['unit' => 'F/L', 'dir' => 'F/L', 'exempt' => false]]];
$out['brake_moved'] = costrel_run_brake_eval($bp, [0 => ['*deleting   0 l', '*deleting   0 m', '*deleting   0 n']], fn($i, $p) => 1, $rcfg, false, ['F/L/l' => true, 'F/L/m' => true]);
// commit: the marks the plan knew go when the renames are done; a mark set meanwhile stays
$now = $re; $now['F/L']['renamed'] = ['dddddd' => 'F/L0'];
$c = costrel_run_commit($now, $plan, [], [], 1000, true);
$out['commit_marks'] = array_map(static fn($e) => $e['renamed'] ?? null, array_intersect_key($c, array_flip(['F/A2', 'G/', 'F/Old', 'F/L'])));
$out['commit_kept'] = costrel_run_commit($re, $plan, [], [], 1000, false) === $re;

// ---- plan: a renamed unit's file is found on the cold disk under its old name, restored there
$pm = ['sources' => ['aaaaab' => ['share' => 'm', 'depth' => 1, 'excludes' => []]],
       'disks' => ['kkkkkk' => ['label' => 'k1', 'source' => 'aaaaab', 'state' => 'active', 'capacity' => 1000, 'order' => 1]], 'retired_slots' => []];
$pg = ['created' => 1, 'slots' => ['disk3' => ['id' => 'B', 'scanned' => 1000, 'files' => 2, 'bytes' => 2]],
       'rows' => ['disk3' => [['m', 'Neu/a', 1, 10, 1], ['m', 'Zwei/b', 1, 10, 1]]]];
$pcold = ['kkkkkk' => ['rows' => [['m', 'Alt/a', 1, 10], ['m', 'Zwei/b', 1, 10]]]];
$pa = ['version' => 1, 'sources' => ['aaaaab' => ['split' => [], 'units' => ['Neu' => $ent('kkkkkk', '', 0, ['kkkkkk' => 'Alt']), 'Zwei' => $ent('kkkkkk')]]]];
[$rep, $lists] = costrel_plan_compute($pg, ['disk3'], ['m' => []], $pm, $pa, $pcold);
$out['plan_old_name'] = ['lists' => $lists, 'ok' => $rep['sources']['aaaaab']['cold'][0]['files'] ?? 0, 'none' => $rep['sources']['aaaaab']['none']['files']];
[$rep2] = costrel_plan_compute($pg, ['disk3'], ['m' => ['Alt/a' => true, 'Zwei/b' => true]], $pm, $pa, $pcold);
$out['plan_restored_old_name'] = $rep2['sources']['aaaaab']['lost']['files'];

// ---- held: a file that moved into a unit of another disk stays until that disk has it
// on D: F/K (copy unit), F/G (vanished long ago, would be deleted), F/ (loose files); E holds F/Away
$he = ['F/K' => $ent('dddddd'), 'F/G' => $ent('dddddd', '', 1), 'F/' => $ent('dddddd'), 'F/Away' => $ent('eeeeee'), 'F/None' => $ent(null)];
$hpaths = ['F/K/a', "F/K/[REC] *x?\n", 'F/K/c', 'F/K/d', 'F/G/g', 'F/lose', 'F/K/back', 'F/K/keep'];
$hmoves = [$mv(20, 'F/K/a', 'F/Away/a', false), $mv(21, "F/K/[REC] *x?\n", "F/Away/[REC] *x?\n", false), $mv(22, 'F/K/c', 'F/Away/c', false),
           $mv(23, 'F/G/g', 'F/Away/g', false), $mv(24, 'F/lose', 'F/None/lose', false), $mv(25, 'F/K/old2', 'F/Away/old2b', false)];
$hheld = ['F/K/d' => ['F/Away/d', 5], 'F/K/back' => ['F/K/back', 6], 'F/K/keep' => ['F/K/old2', 7]];
$fate = static function (string $to, ?array $te, int $since, int $size, int $mtime) {
  return ['F/Away/a' => 'there', 'F/Away/c' => 'gone'][$to] ?? 'wait';
};
$hscan = array_map(static fn($p) => ['m', $p, 1, 1, 0], $hpaths);
$hp = costrel_run_plan('dddddd', $m, $he, [], $hscan, ['RUN_GONE_GRACE_DAYS' => '0'] + $rcfg, 1000, $hmoves, $hheld, $fate);
$out['held'] = $hp['held'];
$out['held_exempt'] = array_map('strval', array_keys($hp['exempt']));
$out['held_protect'] = array_combine(array_map(static fn($i) => $hp['copy'][$i]['unit'], array_keys($hp['protect'])), array_values($hp['protect']));
$out['held_keep'] = array_map(static fn($x) => "$x[unit]:$x[why]", $hp['keep']);
$out['held_delete'] = array_column($hp['delete'], 'unit');
$out['held_count'] = $hp['hold'];
$out['held_rules'] = costrel_run_protect_rules(['a', '[REC] *x?', 'b\\c']);
$out['held_roundtrip'] = costrel_held_parse(costrel_held_serialize(["F/K/x\ny" => ['F/Away/x', 9], 'F/K/a' => ['F/Away/a', 8]]));
// the plan finds a held file on the old disk under its old name
$pa2 = ['version' => 1, 'sources' => ['aaaaab' => ['split' => [], 'units' => ['Neu' => $ent('kkkkkk'), 'Alt' => $ent('kkkkkk')]]]];
$pm2 = $pm; $pm2['disks']['llllll'] = ['label' => 'k2', 'source' => 'aaaaab', 'state' => 'active', 'capacity' => 1000, 'order' => 2];
$pa2['sources']['aaaaab']['units']['Neu'] = $ent('llllll');
$pg2 = ['created' => 1, 'slots' => ['disk3' => ['id' => 'B', 'scanned' => 1000, 'files' => 1, 'bytes' => 1]], 'rows' => ['disk3' => [['m', 'Neu/f', 1, 10, 1]]]];
[$rep4, $lists4] = costrel_plan_compute($pg2, ['disk3'], ['m' => []], $pm2, $pa2, ['kkkkkk' => ['rows' => [['m', 'Alt/f', 1, 10]]], 'llllll' => ['rows' => []]],
                                        null, [], [], ['kkkkkk' => ['Alt/f' => ['Neu/f', 5]]]);
$out['plan_held'] = $lists4;

// ---- fast run: which mode, which units
$cfgF = ['RUN_FULL_EVERY' => '5'];
$jF = costrel_journal_empty(); $jF['since'] = 100;
$out['mode'] = [
  costrel_run_mode(['synced' => 200, 'fast_runs' => 0], $jF, true, $cfgF, false)['mode'],
  costrel_run_mode(['synced' => 200, 'fast_runs' => 3], $jF, true, $cfgF, false)['mode'],
  costrel_run_mode(['synced' => 200, 'fast_runs' => 4], $jF, true, $cfgF, false)['why'],
  costrel_run_mode(['synced' => 200], $jF, false, $cfgF, false)['mode'],                     // watcher not running
  costrel_run_mode(['synced' => 50], $jF, true, $cfgF, false)['mode'],                       // journal younger than the run
  costrel_run_mode([], $jF, true, $cfgF, false)['why'],
  costrel_run_mode(['synced' => 200], $jF, true, $cfgF, true)['why'],
  costrel_run_mode(['synced' => 200], $jF, true, ['RUN_FULL_EVERY' => '1'], false)['mode'],
];
$jF['files']['m'] = ['F/W/x' => ['w', 300, 1, 1], 'F/D/y' => ['d', 300, 0, 0], 'F/Old/z' => ['w', 150, 1, 1]];
$jF['moves'] = [[300, 'm', 'F/A', 'F/B', true], [300, 'n', 'F/C', 'F/E', true], [150, 'm', 'F/P', 'F/Q', true]];
$out['touched'] = array_keys(costrel_journal_touched($jF, 'm', 2, [], 200));
// the plan of a fast run: touched + new on the disk + moving here + rename targets/marks + held leaving
$fe = ['F/W' => $ent('dddddd'), 'F/Q' => $ent('dddddd'), 'F/New' => $ent('dddddd'), 'F/In' => $ent('dddddd', 'eeeeee'),
       'F/Mk' => $ent('dddddd', '', 0, ['dddddd' => 'F/Mk0']), 'F/R2' => $ent('dddddd'), 'F/H' => $ent('dddddd'), 'F/Away' => $ent('eeeeee'),
       'F/Late' => ['since' => 600] + $ent('dddddd')];
$fscan = array_map(static fn($p) => ['m', $p, 1, 1, 0], ['F/W/x', 'F/Q/q', 'F/In/i', 'F/Mk0/k', 'F/R/r', 'F/H/h', 'F/Late/l']);
$mF = $m; $mF['disks']['dddddd']['last_run'] = ['synced' => 500];
$fp = costrel_run_plan('dddddd', $mF, $fe, [], $fscan, $rcfg, 1000, [$mv(400, 'F/R/r', 'F/R2/r', false)],
                       ['F/H/h' => ['F/Away/h', 5]], static fn() => 'there', ['F/W' => true]);
$out['fast_copy'] = array_column($fp['copy'], 'unit');
$out['fast_skipped'] = $fp['skipped'];
$out['fast_mode'] = $fp['mode'];
$out['full_copy'] = count(costrel_run_plan('dddddd', $mF, $fe, [], $fscan, $rcfg, 1000)['copy']);

echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
