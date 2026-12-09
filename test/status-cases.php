<?php
/* Cases for the Overview's state (include/status.php, pure) and the job's progress
   (include/progress.php). Printed as JSON keyed by case; test/run.sh checks them. */
declare(strict_types=1);
$inc = '/usr/local/emhttp/plugins/costrel/include';
foreach (['base', 'model', 'assign', 'journal', 'status', 'progress'] as $mod) require_once "$inc/$mod.php";
$out = [];
$day = 86400; $now = 1000 * $day;
$cfg = costrel_cfg_spec();
$cfg = array_map(static fn($x) => $x[0], $cfg);   // the defaults: REMIND_PENDING_DAYS 14, REMIND_UNSEEN_DAYS 90, INVENTORY_WARN_DAYS 14
$G = 1000000000;
$m = ['sources' => ['ssssss' => ['share' => 'media', 'depth' => 2, 'excludes' => []]],
      'disks' => [
        'aaaaaa' => ['label' => 'm1', 'source' => 'ssssss', 'state' => 'active', 'order' => 1, 'capacity' => 8000 * $G, 'serial' => 'S1', 'registered' => $now - 300 * $day,
                     'last_run' => ['time' => $now - 2 * $day, 'status' => 'ok', 'synced' => $now - 2 * $day, 'bytes' => 6000 * $G, 'mode' => 'fast']],
        'bbbbbb' => ['label' => 'm2', 'source' => 'ssssss', 'state' => 'active', 'order' => 2, 'capacity' => 8000 * $G, 'serial' => 'S2', 'registered' => $now - 300 * $day,
                     'last_run' => ['time' => $now - 1 * $day, 'status' => 'brake', 'synced' => $now - 50 * $day, 'bytes' => 7000 * $G]],
        'cccccc' => ['label' => 'm3', 'source' => 'ssssss', 'state' => 'planned', 'order' => 3, 'capacity' => 8000 * $G],
        'dddddd' => ['label' => 'm4', 'source' => 'ssssss', 'state' => 'active', 'order' => 4, 'capacity' => 4000 * $G, 'serial' => 'S4', 'registered' => $now - 200 * $day],
        'eeeeee' => ['label' => 'old', 'source' => 'ssssss', 'state' => 'retired', 'order' => 5, 'capacity' => 1],
      ]];
$e = static fn(?string $d, int $size, int $gone = 0) => ['disk' => $d, 'from' => '', 'size' => $size, 'base' => $size, 'since' => 0, 'gone' => $gone, 'ready' => 0];
$assign = ['sources' => ['ssssss' => ['split' => [], 'units' => [
  'Filme/A' => $e('aaaaaa', 100 * $G), 'Filme/B' => $e('aaaaaa', 50 * $G), 'Filme/C' => $e('bbbbbb', 70 * $G),
  'Filme/D' => $e('cccccc', 30 * $G), 'Filme/E' => $e('dddddd', 20 * $G), 'Filme/F' => $e(null, 5 * $G), 'Filme/G' => $e('aaaaaa', 9 * $G, $now),
]]]];
$u = static fn(string $unit, string $kind, int $bytes, int $last, bool $busy = false) => ['unit' => $unit, 'kind' => $kind, 'bytes' => $bytes, 'last' => $last, 'busy' => $busy, 'files' => 1, 'deleted' => 0, 'moved' => 0];
$pending = ['running' => true, 'complete' => true, 'since' => $now - 400 * $day, 'why' => '',
  'disks' => [
    ['disk' => 'aaaaaa', 'new' => 1, 'changed' => 1, 'bytes' => 8 * $G, 'busy' => 1, 'complete' => true,
     'units' => [$u('Filme/A', 'changed', 6 * $G, $now - 20 * $day), $u('Filme/H', 'new', 2 * $G, $now - 3 * $day), $u('Filme/I', 'new', 1 * $G, $now - 60, true)]],
    ['disk' => 'bbbbbb', 'new' => 0, 'changed' => 0, 'bytes' => 0, 'busy' => 0, 'complete' => true, 'units' => []],
    ['disk' => 'dddddd', 'new' => 0, 'changed' => 0, 'bytes' => 0, 'busy' => 0, 'complete' => false, 'units' => []],
  ],
  'unassigned' => [['share' => 'media', 'unit' => 'Serien/X', 'planned' => '', 'bytes' => 3 * $G, 'busy' => false],
                   ['share' => 'media', 'unit' => 'Serien/Y', 'planned' => 'm3', 'bytes' => 4 * $G, 'busy' => false]]];
$in = ['m' => $m, 'assign' => $assign, 'pending' => $pending, 'cfg' => $cfg, 'job' => null, 'queue' => ['dddddd'], 'attached' => ['aaaaaa' => true],
       'check' => ['ok' => true, 'stage' => 'ok'], 'array' => ['md_state' => 'STARTED'], 'inv' => ['created' => $now - 3600, 'scans' => ['disk1' => $now - 3600, 'disk2' => $now - 20 * $day]],
       'restore' => [], 'brakes' => ['bbbbbb' => ['reasons' => ['x'], 'top' => [], 'files_pct' => 6.0, 'bytes_pct' => 1.0]], 'now' => $now];
$s = costrel_status_build($in);
$by = [];
foreach ($s['disks'] as $d) $by[$d['label']] = $d;
$out['disks'] = array_keys($by);                                          // set order, the retired one left out
$out['health'] = array_map(static fn($d) => [$d['health'], $d['notes']], $by);
$out['m1'] = ['fill' => $by['m1']['fill_pct'], 'units' => $by['m1']['assigned_units'], 'bytes' => $by['m1']['assigned_bytes'], 'oldest' => $by['m1']['pending']['oldest'] === $now - 20 * $day,
              'attached' => $by['m1']['attached'], 'missing' => $by['m1']['missing']];
$out['m4'] = ['waiting' => $by['m4']['waiting'], 'missing' => $by['m4']['missing']];
$out['m2_brake'] = $by['m2']['brake']['files_pct'] ?? null;
// not in the cold backup: m1's pending 8 G + m3 (planned) 30 G + m4 (never ran) 20 G + Serien/X 3 G (Serien/Y is m3's) + Filme/F without disk 5 G
$out['not_backed'] = $s['not_backed'] / $G;
$out['overall'] = [$s['health'], $s['alerts']];
$out['unprotected'] = [$s['unprotected_n'], $s['unprotected'][0]['unit'] ?? ''];
$out['new_units'] = array_column($s['new_units'], 'unit');
// a restore, a failed check, the watcher off, the array stopped
$s2 = costrel_status_build(['restore' => ['disk3'], 'check' => ['ok' => false, 'stage' => 'replaced']] + $in);
$out['restore'] = array_column($s2['alerts'], 0);
$s3 = costrel_status_build(['check' => ['ok' => false, 'stage' => 'disk_missing', 'restore' => true], 'pending' => ['running' => false] + $pending] + $in);
$out['array_fails'] = array_slice($s3['alerts'], 0, 1);
$out['watch_off'] = in_array(['watch_off', null], $s3['alerts'], true);
$s4 = costrel_status_build(['check' => ['ok' => false, 'stage' => 'stopped'], 'array' => ['md_state' => 'STOPPED'], 'pending' => ['running' => false] + $pending] + $in);
$out['stopped'] = array_column($s4['alerts'], 0);
$out['array_restore'] = [$s3['array']['check']['restore'], $s4['array']['check']['restore']];   // a failed disk or not
$s5 = costrel_status_build(['pending' => ['complete' => false] + $pending] + $in);
$out['incomplete'] = in_array(['journal_incomplete', null], $s5['alerts'], true);
$s6 = costrel_status_build(['m' => ['sources' => [], 'disks' => []], 'assign' => ['sources' => []], 'pending' => ['running' => false, 'complete' => false, 'disks' => [], 'unassigned' => []] + $pending] + $in);
$out['no_source'] = array_column($s6['alerts'], 0);   // the watcher has nothing to watch yet

// an inventory that never read a mounted array disk (asleep when it was made): said, with the slots
$ad = static fn(string $id, bool $asleep, string $fs = 'Mounted') => ['id' => $id, 'fs_status' => $fs, 'spundown' => $asleep];
$arr = ['md_state' => 'STARTED', 'disks' => ['disk1' => $ad('D1', false), 'disk2' => $ad('D2', true), 'disk3' => $ad('D3', false), 'disk4' => $ad('D4', false, 'Unmountable'), 'disk5' => $ad('', false)]];
$s7 = costrel_status_build(['array' => $arr, 'inv' => ['created' => $now - 3600, 'scans' => ['disk1' => $now - 3600]]] + $in);
$out['partial'] = [in_array(['inventory_partial', 'disk2, disk3'], $s7['alerts'], true), $s7['inventory']['missing']];
$out['partial_pure'] = costrel_inv_missing($arr, ['disk1' => 1, 'disk2' => 1]);
$s7b = costrel_status_build(['array' => $arr, 'inv' => ['created' => $now, 'scans' => ['disk1' => 1, 'disk2' => 1, 'disk3' => 1]]] + $in);
$out['partial_none'] = [array_column($s7b['alerts'], 0) === array_column($s['alerts'], 0), $s7b['inventory']['missing']];
$s7c = costrel_status_build(['m' => ['sources' => [], 'disks' => []], 'assign' => ['sources' => []], 'array' => $arr, 'inv' => ['created' => 0, 'scans' => []],
                             'pending' => ['running' => false, 'complete' => false, 'disks' => [], 'unassigned' => []] + $pending] + $in);
$out['partial_nosource'] = [in_array('inventory_partial', array_column($s7c['alerts'], 0), true), $s7c['inventory']['missing']];
// before the first complete run of a cold disk the journal is no warning: a watcher that is off or
// incomplete is expected; the chip needs "watch.needed" to say it
$mf = $m; foreach ($mf['disks'] as &$dd) unset($dd['last_run']); unset($dd);
$s8 = costrel_status_build(['m' => $mf, 'pending' => ['running' => false, 'complete' => false] + $pending] + $in);
$s8b = costrel_status_build(['pending' => ['running' => false, 'complete' => false] + $pending] + $in);
$al = static fn(array $x) => array_values(array_intersect(array_column($x['alerts'], 0), ['watch_off', 'journal_incomplete']));
$out['unbacked'] = [$al($s8), $s8['watch']['needed'], $al($s8b), $s8b['watch']['needed']];

// a source with no cold disk yet: units without one are not "the set is full", but still in no backup
$s9 = costrel_status_build(['m' => ['sources' => $m['sources'], 'disks' => []], 'assign' => ['sources' => ['ssssss' => ['split' => [], 'units' => ['Filme/F' => $e(null, 5 * $G)]]]]] + $in);
$out['no_set'] = [in_array('unprotected', array_column($s9['alerts'], 0), true), $s9['not_backed'] / $G, $s9['unprotected_n']];

// attached: by-id names of whole disks; a partition or a longer serial is no match
$dir = sys_get_temp_dir() . '/costrel-byid-' . getmypid();
@mkdir($dir);
foreach (['usb-WD_My_Book_S1-0:0', 'usb-WD_My_Book_S1-0:0-part1', 'ata-ST8000_S22', 'usb-X_S4-0:0-part1'] as $n) touch("$dir/$n");
$out['attached'] = costrel_status_attached(['aaaaaa' => 'S1', 'bbbbbb' => 'S2', 'dddddd' => 'S4', 'ffffff' => 'S22', 'gggggg' => 'a b'], $dir);
foreach (glob("$dir/*") as $f) unlink($f);
rmdir($dir);

// rsync --info=progress2: the newest report at the end, with and without separators
$f = sys_get_temp_dir() . '/costrel-prog-' . getmypid();
file_put_contents($f, "\r          1024B   1%    0B/s    0:00:00\r      52428800B  43%   40.00MB/s    0:00:02  ");
$out['rsync'][] = costrel_progress_rsync($f);
file_put_contents($f, "\r     1,234,567  12%   10.00MB/s    0:00:01 (xfr#1, to-chk=5/10)\n");
$out['rsync'][] = costrel_progress_rsync($f);
file_put_contents($f, "");
$out['rsync'][] = costrel_progress_rsync($f);
unlink($f);
echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
