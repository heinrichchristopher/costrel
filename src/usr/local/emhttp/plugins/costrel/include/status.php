<?php
/* costrel - the state for the Overview and the dashboard tile (api.php op=status). Asked every
   few seconds while the page is open, so it reads only what is in RAM or on the flash and never
   wakes a disk: the inventory from the flash or spinning disks, whether a cold disk is attached
   from /dev/disk/by-id, the job from run/active.json.

   costrel_status_build() is pure (test/run.sh feeds it); costrel_status() gathers its inputs.
   Health per cold disk and overall: ok | warn | err | off (planned). Notes and alerts are codes
   with a value ([code, value]); the GUI words them. They are kept out of api.php's translation
   on the way out (no key of COSTREL_TR_KEYS) (KONZEPT, WebUI: Ampel):
     err:  last run brake/nospace/error, a verify found differences, pending longer than
           REMIND_PENDING_DAYS (overdue); overall also restore mode, a failed array check, units
           without a disk (the set is full)
     warn: never backed up, last run warning/stopped/interrupted, not plugged in for
           REMIND_UNSEEN_DAYS; overall also journal incomplete or watcher off (only once a cold
           disk had a complete run: 'watch.needed'), inventory older than INVENTORY_WARN_DAYS,
           inventory partial (a mounted array disk was never read: 'inventory.missing') */
declare(strict_types=1);
require_once __DIR__ . '/base.php';
require_once __DIR__ . '/array.php';
require_once __DIR__ . '/model.php';
require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/assign.php';
require_once __DIR__ . '/journal.php';
require_once __DIR__ . '/run.php';
require_once __DIR__ . '/progress.php';
require_once __DIR__ . '/history.php';
require_once __DIR__ . '/verify.php';

const COSTREL_STATUS_UNITS_MAX = 200;   // pending units listed per disk (the rest is counted)

/* Pure. $in: m, assign, pending (costrel_journal_pending + complete), cfg, job, queue (disk ids
   waiting), attached (disk id => true), check (costrel_inv_array_check), array (state), inv
   (created, scans: slot => time), restore (slots in restore mode), brakes (disk => brake.json of
   its braked last run), seen (disk => its last event in the history: plugged in; optional),
   verify_open (disk => start of its open verify cycle; optional), now. */
function costrel_status_build(array $in): array {
  $m = $in['m']; $cfg = $in['cfg']; $now = (int)$in['now']; $p = $in['pending'];
  $day = 86400;
  $pend = [];
  foreach ($p['disks'] ?? [] as $x) $pend[(string)$x['disk']] = $x;
  // what the assignment puts on each disk, and what has no disk at all
  $asg = []; $unprot = [];
  foreach ($in['assign']['sources'] ?? [] as $sid => $src) {
    if (!isset($m['sources'][$sid])) continue;   // a removed source: the next assignment drops it
    foreach ($src['units'] as $u => $e) {
      if (!empty($e['gone'])) continue;
      if ($e['disk'] === null) { $unprot[] = ['source' => (string)$sid, 'unit' => (string)$u, 'bytes' => (int)$e['size']]; continue; }
      $a = &$asg[(string)$e['disk']];
      $a = $a ?? ['units' => 0, 'bytes' => 0];
      $a['units']++; $a['bytes'] += (int)$e['size'];
      unset($a);
    }
  }
  $disks = []; $notBacked = 0; $anyErr = false; $anyWarn = false;
  foreach ($m['sources'] as $sid => $src) {
    foreach (costrel_set($m, (string)$sid) as $id => $d) {
      $id = (string)$id; $state = (string)$d['state'];
      $lr = is_array($d['last_run'] ?? null) ? $d['last_run'] : null;
      $lv = is_array($d['last_verify'] ?? null) ? $d['last_verify'] : null;
      $cap = (int)$d['capacity'];
      $used = $lr !== null && isset($lr['bytes']) ? (int)$lr['bytes'] : null;
      $x = $pend[$id] ?? null;
      $synced = (int)($lr['synced'] ?? 0);
      $oldest = 0; $units = [];
      if ($x !== null) {
        foreach ($x['units'] as $r) {
          if (empty($r['busy'])) $oldest = $oldest === 0 ? (int)$r['last'] : min($oldest, (int)$r['last']);
          if (count($units) < COSTREL_STATUS_UNITS_MAX) $units[] = $r;
        }
      }
      $assigned = $asg[$id] ?? ['units' => 0, 'bytes' => 0];
      // not in the cold backup: a disk that never had a complete run holds nothing of its units
      $missing = ($state === 'planned' || $synced === 0) ? $assigned['bytes'] : (int)($x['bytes'] ?? 0);
      $notBacked += $missing;
      $seen = max((int)($lr['time'] ?? 0), (int)($lv['time'] ?? 0), (int)($d['registered'] ?? 0), (int)($in['seen'][$id] ?? 0));
      $notes = []; $health = 'ok';
      $err = static function (string $c, $v = null) use (&$notes, &$health) { $notes[] = [$c, $v]; $health = 'err'; };
      $warn = static function (string $c, $v = null) use (&$notes, &$health) { $notes[] = [$c, $v]; if ($health === 'ok') $health = 'warn'; };
      if ($state === 'planned') {
        $health = 'off'; $notes[] = ['planned', null];
      } else {
        $st = (string)($lr['status'] ?? '');
        if (in_array($st, ['brake', 'nospace', 'error'], true)) $err('run_' . $st);
        elseif (in_array($st, ['warning', 'stopped', 'interrupted'], true)) $warn('run_' . $st);
        if (($lv['status'] ?? '') === 'differs') $err('verify_differs', (int)($lv['differs'] ?? 0));
        $pd = (int)$cfg['REMIND_PENDING_DAYS'];
        if ($oldest > 0 && $pd > 0 && $now - $oldest >= $pd * $day) $err('overdue', intdiv($now - $oldest, $day));
        if ($lr === null) $warn('never_run');
        $ud = (int)$cfg['REMIND_UNSEEN_DAYS'];
        if ($seen > 0 && $ud > 0 && $now - $seen >= $ud * $day) $warn('unseen', intdiv($now - $seen, $day));
      }
      if ($health === 'err') $anyErr = true; elseif ($health === 'warn') $anyWarn = true;
      $job = $in['job'] !== null && $in['job']['disk'] === $id ? $in['job'] : null;
      $disks[] = [
        'id' => $id, 'label' => (string)$d['label'], 'source' => (string)$sid, 'share' => (string)$src['share'], 'state' => $state,
        'serial' => (string)($d['serial'] ?? ''), 'capacity' => $cap, 'registered' => (int)($d['registered'] ?? 0),
        'used' => $used, 'fill_pct' => $used !== null && $cap > 0 ? round($used * 100 / $cap, 1) : null,
        'assigned_units' => $assigned['units'], 'assigned_bytes' => $assigned['bytes'],
        'assigned_pct' => $cap > 0 ? round($assigned['bytes'] * 100 / $cap, 1) : null,
        'last_run' => $lr, 'last_verify' => $lv, 'seen' => $seen, 'verify_open' => (int)($in['verify_open'][$id] ?? 0),
        'attached' => !empty($in['attached'][$id]), 'running' => $job !== null, 'waiting' => in_array($id, $in['queue'], true),
        'pending' => $x === null ? null : ['new' => (int)$x['new'], 'changed' => (int)$x['changed'], 'bytes' => (int)$x['bytes'], 'busy' => (int)$x['busy'],
                                            'complete' => (bool)$x['complete'], 'excl' => (bool)($x['excl_changed'] ?? false), 'oldest' => $oldest, 'units' => $units, 'more' => max(0, count($x['units']) - count($units))],
        'missing' => $missing, 'brake' => $in['brakes'][$id] ?? null, 'health' => $health, 'notes' => $notes,
      ];
    }
  }
  // units the watcher saw that have no disk yet (placed at the next assignment) count as well
  $new = [];
  foreach ($p['unassigned'] ?? [] as $u) if (($u['planned'] ?? '') === '') { $new[] = $u; $notBacked += (int)$u['bytes']; }
  foreach ($unprot as $u) $notBacked += $u['bytes'];
  $chk = $in['check'];
  $started = ($in['array']['md_state'] ?? '') === 'STARTED';
  $alerts = []; $health = 'ok';
  $err = static function (string $c, $v = null) use (&$alerts, &$health) { $alerts[] = [$c, $v]; $health = 'err'; };
  $warn = static function (string $c, $v = null) use (&$alerts, &$health) { $alerts[] = [$c, $v]; if ($health === 'ok') $health = 'warn'; };
  if ($in['restore']) $err('restore_mode', implode(', ', $in['restore']));
  elseif (!$chk['ok'] && $chk['stage'] !== 'stopped') $err('array', (string)$chk['stage']);
  // "the set is full" only when there is a set: with no cold disk yet, units without one are just not placed
  $hasSet = false;
  foreach ($m['disks'] as $d) if (($d['state'] ?? '') !== 'retired') $hasSet = true;
  if ($unprot && $hasSet) $err('unprotected', count($unprot));
  if ($anyErr) $err('disk_err');
  $wd = (int)$cfg['INVENTORY_WARN_DAYS'];
  $stale = [];
  foreach ($in['inv']['scans'] as $slot => $t) if ((int)$t > 0 && $now - (int)$t >= $wd * $day) $stale[] = (string)$slot;
  // the journal matters from the first complete run of a cold disk on (a disk without one copies
  // everything, journal or not): before, a watcher that waits or is incomplete is no warning
  $backed = false;
  foreach ($m['disks'] as $d) if (($d['state'] ?? '') === 'active' && (int)($d['last_run']['synced'] ?? 0) > 0) $backed = true;
  $missing = $m['sources'] ? costrel_inv_missing($in['array'], $in['inv']['scans']) : [];
  if ($started && $missing) $warn('inventory_partial', implode(', ', array_keys($missing)));
  if ($backed && $started && $m['sources'] && !$p['running']) $warn('watch_off');   // without a source it has nothing to watch
  elseif ($backed && $started && $m['sources'] && !$p['complete']) $warn('journal_incomplete');
  if ($stale) $warn('inventory_stale', implode(', ', $stale));
  if ($anyWarn) $warn('disk_warn');
  if (!$m['sources']) $warn('no_source');
  return [
    'ok' => true, 'now' => $now, 'health' => $health, 'alerts' => $alerts,
    'auto' => $cfg['AUTO_RUN'] === 'yes', 'hard' => (float)$cfg['ASSIGN_HARD_PCT'],
    'array' => ['started' => $started, 'state' => (string)($in['array']['md_state'] ?? ''), 'check' => ['ok' => (bool)$chk['ok'], 'stage' => (string)$chk['stage'], 'restore' => (bool)($chk['restore'] ?? false)]],
    'restore' => $in['restore'],
    'watch' => ['running' => (bool)$p['running'], 'complete' => (bool)$p['complete'], 'since' => (int)($p['since'] ?? 0), 'cause' => (string)($p['why'] ?? ''),
                'needed' => $backed],
    // scanned: when the inventory was read, the oldest disk's scan (every disk at least as fresh);
    // created only moves when a scan finds a change, so it said "4 days ago" after every press
    'inventory' => ['created' => (int)$in['inv']['created'], 'scans' => (object)$in['inv']['scans'], 'stale' => $stale,
                    'scanned' => ($sc = array_filter(array_map('intval', $in['inv']['scans']))) ? min($sc) : 0, 'last' => $in['inv']['last'] ?? null,
                    'missing' => array_map(static fn($s, $x) => ['slot' => (string)$s, 'asleep' => $x['asleep']], array_keys($missing), $missing)],
    'job' => $in['job'], 'queue' => $in['queue'],
    'sources' => array_values(array_map(static fn($sid, $s) => ['id' => (string)$sid, 'share' => (string)$s['share'], 'depth' => (int)$s['depth']],
                                        array_keys($m['sources']), $m['sources'])),
    'disks' => $disks, 'not_backed' => $notBacked, 'new_units' => array_slice($new, 0, COSTREL_STATUS_UNITS_MAX), 'new_more' => max(0, count($new) - COSTREL_STATUS_UNITS_MAX),
    'unprotected' => array_slice($unprot, 0, COSTREL_STATUS_UNITS_MAX), 'unprotected_n' => count($unprot),
  ];
}

/* Is a disk with this serial attached? /dev/disk/by-id names a whole disk "<bus>-<model>_<serial>"
   (USB docks add "-0:0"); partitions end in -partN. Display only: the scripts check for real. */
function costrel_status_attached(array $serials, string $dir = '/dev/disk/by-id'): array {
  $out = [];
  $names = array_filter(@scandir($dir) ?: [], static fn($n) => $n[0] !== '.' && !preg_match('/-part\d+$/', $n));
  foreach ($serials as $id => $s) {
    if (!costrel_valid_serial((string)$s)) continue;
    $re = '/[_-]' . preg_quote((string)$s, '/') . '(?:-\d+:\d+)?$/';
    foreach ($names as $n) if (preg_match($re, $n)) { $out[(string)$id] = true; break; }
  }
  return $out;
}

/* Cold disks whose costrel-auto job waits for its turn (scripts/costrel-auto: one at a time). */
function costrel_status_queue(?string $running): array {
  $q = [];
  foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $f) {
    $c = explode("\0", (string)@file_get_contents($f));
    foreach ($c as $k => $arg) {
      if (str_ends_with($arg, '/costrel-auto') && isset($c[$k + 1]) && costrel_is_id($c[$k + 1]) && $c[$k + 1] !== $running) $q[$c[$k + 1]] = true;
    }
  }
  return array_keys($q);
}

/* What the inventory button started (costrel-inventory --report, inventory-last.json in RAM): null
   before the first press; running while its process lives and has not finished (one that died
   without a result is no longer running and has finished 0). */
function costrel_status_inv_last(): ?array {
  $r = json_decode((string)@file_get_contents(COSTREL_VAR . '/inventory-last.json'), true);
  if (!is_array($r)) return null;
  $pid = (int)($r['pid'] ?? 0);
  $alive = $pid > 0 && str_contains((string)@file_get_contents("/proc/$pid/cmdline"), 'costrel-inventory');
  $list = static fn($k) => array_values(array_map('strval', is_array($r[$k] ?? null) ? $r[$k] : []));
  return ['started' => (int)($r['started'] ?? 0), 'finished' => (int)($r['finished'] ?? 0), 'running' => (int)($r['finished'] ?? 0) === 0 && $alive,
          'rc' => isset($r['rc']) ? (int)$r['rc'] : null, 'refused' => !empty($r['refused']),
          'read' => $list('read'), 'failed' => $list('failed'), 'changed' => $list('changed')];
}
function costrel_status(?int $now = null): array {
  $now = $now ?? time();
  $m = costrel_model();
  $array = costrel_array_read();
  [$g] = costrel_inv_latest($array, false);
  $cfg = costrel_cfg();
  $assign = costrel_assign_load();
  $p = costrel_watch_status($now);   // pending per cold disk and whether the journal is complete
  $scans = [];
  foreach (array_keys($g['slots']) as $slot) $scans[(string)$slot] = costrel_inv_scanned_at($g, (string)$slot);
  $job = costrel_progress($now);
  $serials = []; $brakes = []; $vopen = [];
  foreach ($m['disks'] as $id => $d) {
    if (($d['state'] ?? '') !== 'active') continue;
    $serials[(string)$id] = (string)($d['serial'] ?? '');
    if ($c = costrel_verify_open((string)$id)) $vopen[(string)$id] = $c;
    if (($d['last_run']['status'] ?? '') === 'brake') {
      $b = json_decode((string)@file_get_contents(costrel_run_dir((string)$id) . '/brake.json'), true);
      if (is_array($b)) $brakes[(string)$id] = array_intersect_key($b, array_flip(['reasons', 'top', 'files_pct', 'bytes_pct', 'lost_files', 'deleted_files', 'changed_files']));
    }
  }
  return costrel_status_build([
    'm' => $m, 'assign' => $assign, 'pending' => $p, 'cfg' => $cfg, 'job' => $job, 'queue' => costrel_status_queue($job['disk'] ?? null),
    'attached' => costrel_status_attached($serials), 'check' => costrel_inv_array_check($array, $g), 'array' => $array,
    'inv' => ['created' => (int)$g['created'], 'scans' => $scans, 'last' => costrel_status_inv_last()], 'restore' => costrel_restore_slots(), 'brakes' => $brakes,
    'seen' => costrel_history_seen(), 'verify_open' => $vopen, 'now' => $now,
  ]);
}
