<?php
/* Cases for the pure parts of include/run.php, printed as JSON keyed by case; test/run.sh checks
   them. Disk D = dddddd (this run), E = eeeeee (another disk of the set). */
declare(strict_types=1);
$inc = '/usr/local/emhttp/plugins/costrel/include';
foreach (['base', 'model', 'inventory', 'assign', 'cold', 'run'] as $m) require_once "$inc/$m.php";
date_default_timezone_set('UTC');
$cfg = ['BRAKE_FILES_PCT' => '2', 'BRAKE_BYTES_PCT' => '5', 'RUN_GONE_GRACE_DAYS' => '30'];
$m = ['sources' => ['ssssss' => ['share' => 'media', 'depth' => 2, 'excludes' => []]],
      'disks' => ['dddddd' => ['label' => 'm1', 'source' => 'ssssss', 'state' => 'active', 'capacity' => 1000, 'order' => 0],
                  'eeeeee' => ['label' => 'm2', 'source' => 'ssssss', 'state' => 'active', 'capacity' => 1000, 'order' => 1]]];
$e = fn($d, $from = '', $gone = 0, $ready = 0) => ['disk' => $d, 'from' => $from, 'size' => 1, 'base' => 1, 'since' => 1, 'gone' => $gone, 'ready' => $ready];
$now = 100 * 86400;
$entries = [
  'F/a'   => $e('dddddd'),                    // copy, has files on the disk
  'F/new' => $e('dddddd'),                    // copy, first run
  'F/in'  => $e('dddddd', 'eeeeee'),          // copy, moving onto D: exempt
  'F/'    => $e('dddddd'),                    // loose files of F
  'F/out' => $e('eeeeee', 'dddddd', 0, 50),   // moved away, new copy ready: delete here
  'F/wait'=> $e('eeeeee', 'dddddd'),          // moving away, not ready: keep
  'F/old' => $e('dddddd', '', $now - 31 * 86400),   // vanished 31 days ago: delete
  'F/young' => $e('dddddd', '', $now - 2 * 86400),  // vanished 2 days ago: keep
  'F/elsewhere' => $e('eeeeee'),              // not this disk's business
  'F/..'  => $e('dddddd'),                    // never a path
];
$scan = [['media', 'F/a/1.mkv', 100, 1, 0], ['media', 'F/a/2.mkv', 100, 1, 0], ['media', 'F/in/x', 5, 1, 0],
         ['media', 'F/top.nfo', 1, 1, 0], ['media', 'X/stray/s', 7, 1, 0], ['media', 'F/out/o', 3, 1, 0]];
$plan = costrel_run_plan('dddddd', $m, $entries, [], $scan, $cfg, $now);
$names = fn(array $l) => array_map(fn($x) => $x['unit'] . (isset($x['why']) ? ":$x[why]" : '') . (!empty($x['first']) ? ':first' : '') . (!empty($x['exempt']) ? ':exempt' : ''), $l);

// brake: 1000 files of 1 byte on the disk (totals faked), dry runs per copy index
$bp = ['disk' => 'dddddd', 'totals' => ['files' => 1000, 'bytes' => 1000],
       'copy' => [['unit' => 'A', 'exempt' => false], ['unit' => 'B', 'exempt' => true]]];
$size = fn($i, $p) => 1;
$del = fn(int $n) => array_map(fn($k) => "*deleting   0 f$k.mkv", range(1, $n));
$out = [
  'plan_copy'    => $names($plan['copy']),
  'plan_delete'  => $names($plan['delete']),
  'plan_keep'    => $names($plan['keep']),
  'plan_unknown' => $plan['unknown'],
  'plan_unsafe'  => $plan['unsafe'],
  'plan_totals'  => $plan['totals'],
  'plan_dirs'    => array_map(fn($x) => [$x['mode'], $x['dir']], $plan['copy']),
  'parse_newline'=> costrel_brake_parse('>f+++++++++ 1 a\#012b.mkv'),
  'parse_utf8'   => costrel_brake_parse('>f+++++++++ 2 Am\#303\#251lie \#134#012 [REC] \#302\#267.mkv'),
  'parse_del'    => costrel_brake_parse('*deleting   0 Season 1/x.mkv'),
  'parse_chg'    => costrel_brake_parse('>f.st...... 9 x.mkv'),
  'parse_dir'    => costrel_brake_parse('cd+++++++++ 60 sub/'),
  'brake_under'  => costrel_run_brake_eval($bp, [0 => $del(20)], $size, $cfg, false),
  'brake_over'   => costrel_run_brake_eval($bp, [0 => $del(21)], $size, $cfg, false),
  'brake_exempt' => costrel_run_brake_eval($bp, [1 => $del(500)], $size, $cfg, false),
  'brake_first'  => costrel_run_brake_eval(['totals' => ['files' => 0, 'bytes' => 0]] + $bp, [0 => $del(500)], $size, $cfg, false),
  'brake_overwrite' => costrel_run_brake_eval($bp, [0 => array_map(fn($k) => ">f.st...... 1 f$k", range(1, 30))], $size, $cfg, false),
  'brake_bytes'  => costrel_run_brake_eval($bp, [0 => ['*deleting   0 big.mkv']], fn($i, $p) => 60, $cfg, false),
  'brake_release'=> costrel_run_brake_eval($bp, [0 => $del(21)], $size, $cfg, true),
  'brake_need'   => costrel_run_brake_eval($bp, [0 => ['>f+++++++++ 50 n.mkv', '>f.st...... 30 c.mkv', '*deleting   0 d.mkv']], fn($i, $p) => 10, $cfg, false)['need'],
  'brake_idle'   => [costrel_run_brake_eval($bp, [0 => ['>f+++++++++ 50 n.mkv'], 1 => ['']], fn($i, $p) => 0, $cfg, false)['idle'],
                     costrel_run_brake_eval($bp, [0 => ['.d..t...... 4096 ./']], fn($i, $p) => 0, $cfg, false)['idle']],
  // a changed file of the same size: rsync needs its full size until it renames the new one over
  'brake_need_same' => costrel_run_brake_eval($bp, [0 => ['>f.st...... 500 big.mkv', '>f.st...... 5 small.mkv']], fn($i, $p) => $p === 'big.mkv' ? 500 : 9, $cfg, true)['need'],
];
// commit: every item succeeded
$copy = array_fill_keys(array_keys($plan['copy']), 'ok');
$delr = array_fill_keys(array_keys($plan['delete']), 'ok');
$after = costrel_run_commit($entries, $plan, $copy, $delr, $now);
$out['commit'] = array_map(fn($x) => ($x['disk'] ?? 'null') . ($x['from'] !== '' ? "<$x[from]" : '') . ($x['ready'] ? ' ready' : '') . ($x['gone'] ? ' gone' : ''), $after);
$out['commit_failed'] = costrel_run_commit($entries, $plan, array_fill_keys(array_keys($plan['copy']), 'error'), [], $now) === $entries;
$out['status'] = [
  'ok'      => costrel_run_status(['unknown' => [], 'unsafe' => []], ['verdict' => 'ok'], ['ok'], [], false, false),
  'warning' => costrel_run_status($plan, ['verdict' => 'ok'], ['ok'], [], false, false),
  'brake'   => costrel_run_status($plan, ['verdict' => 'stop'], [], [], false, false),
  'error'   => costrel_run_status($plan, ['verdict' => 'ok'], ['ok', 'error'], [], false, false),
  'nospace' => costrel_run_status(['unknown' => [], 'unsafe' => []], ['verdict' => 'ok'], ['ok', 'nospace'], [], false, false),
  'stopped' => costrel_run_status($plan, null, [], [], true, false),
  'lost'    => costrel_run_status($plan, null, ['ok'], [], false, true),
];
echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
