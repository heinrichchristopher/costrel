<?php
/* costrel - restore from the cold disks (docs/KONZEPT.md, Restore-Assistent and Restore-Details).
   costrel-restore (scripts/lib/restore.sh) does the I/O; the decisions are here.

   A restore is open while the array check names a failed and replaced disk. It runs once Unraid's
   part is done (new disk assigned, New Config, array started, disk formatted): every problem of the
   check is then a replaced or emptied disk that is mounted (the target), or a slot that left the
   array (no target: only through /mnt/user). Backup runs are refused meanwhile (array check).

   One cold disk at a time: costrel-plan (present mode, fresh) says which lost files lie on it; each
   goes back to the slot it was on (/mnt/diskN/<share>/<path>), or with --user through
   /mnt/user/<share> (Unraid places it; for a smaller replacement disk or a slot that is gone).
     copy   per unit: rsync -aH --update --files-from (no --delete, never over a newer file)
     check  per unit: rsync -n --checksum --update --existing, cold unit folder against the target
            unit folder, after both were dropped from the page cache: every restored file is read
            back from the disks. A file that differs is listed; it is not deleted.
   Resumable without a list of its own: a restored file is present, so the next plan no longer
   counts it as lost. Only the check needs to remember: a unit whose copy began is "copying" (then
   "copied") until it is checked, and checked first when its cold disk comes back. Files the copy
   could not read stay lost: the next restore tries them again.

   Space: the files of this cold disk per target, by their size on the cold disk, plus a slack
   (COSTREL_RESTORE_SLACK, at least 1 %), must fit the target's free space, else nothing starts.

   State (one restore, every cold disk): /var/local/costrel/restore/state.json after every unit, on
   the flash (COSTREL_PLG/restore/state.json) at the end and at most every COSTREL_RESTORE_SAVE_SECS.
     {version, started, slots, disks: {<disk>: {units: {"<target>/<unit>": {unit, target, status:
      copying|copied|checked|differs, at, restored, bytes, missing, differs_n, differs: [{path, b64?}]}}}}}
   Files of the restore in RAM, /var/local/costrel/restore/<disk>/: items.json, <i>.files0 (paths
   below the share, NUL-terminated), <i>.out (rsync output of the check), res/<i> (JSON result).

   Finish (costrel-restore finish): refused while files are still to be restored from a cold disk,
   or units are unchecked or differ (--force: finish anyway). The report and the re-acquire list (never
   backed up; finished anyway: also what was not restored, Costrel forgets it now and the next run
   removes it from the cold disk) go to COSTREL_PLG/restore/done/<started>.json and
   <started>-none.txt; slots that left the array are
   retired; then the inventory takes the new disks' ids (costrel-inventory --accept) and the array
   check is ok again: the restore mode ends. */
declare(strict_types=1);
require_once __DIR__ . '/base.php';
require_once __DIR__ . '/array.php';
require_once __DIR__ . '/model.php';
require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/assign.php';
require_once __DIR__ . '/cold.php';
require_once __DIR__ . '/plan.php';
require_once __DIR__ . '/run.php';

const COSTREL_RESTORE_SAVE_SECS = 1800;
const COSTREL_RESTORE_SLACK = 1073741824;     // bytes kept free on a target (at least 1 % of the files)
const COSTREL_RESTORE_PLAN_AGE = 600;         // a plan older than this is not acted on
const COSTREL_RESTORE_LIST_MAX = 200;         // differences listed per unit (all are counted)

function costrel_restore_dir(string $disk): string { return COSTREL_VAR . "/restore/$disk"; }
function costrel_restore_done_dir(): string { return COSTREL_PLG . '/restore/done'; }

function costrel_restore_empty(): array { return ['version' => 1, 'started' => 0, 'slots' => [], 'disks' => []]; }

/* The state: the RAM copy while it exists (it is newer), else the flash. */
function costrel_restore_load(): array {
  foreach ([costrel_restore_ram(), costrel_restore_flash()] as $f) {
    $j = json_decode((string)@file_get_contents($f), true);
    if (is_array($j) && ($j['version'] ?? 0) === 1) {
      $disks = [];
      foreach ((array)($j['disks'] ?? []) as $d => $x) {
        $units = [];
        foreach ((array)($x['units'] ?? []) as $k => $r) if (is_array($r)) $units[(string)$k] = $r;
        $disks[(string)$d] = ['units' => $units];
      }
      return ['version' => 1, 'started' => (int)($j['started'] ?? 0), 'slots' => array_values(array_map('strval', (array)($j['slots'] ?? []))),
              'disks' => $disks, 'saved' => (int)($j['saved'] ?? 0)];
    }
  }
  return costrel_restore_empty() + ['saved' => 0];
}

/* Writes the RAM state; the flash too when $flash or the last flash write is older than
   COSTREL_RESTORE_SAVE_SECS. Throws on a failed write. */
function costrel_restore_save(array $st, bool $flash, int $now): void {
  // the RAM copy also carries when the flash was written last
  $enc = static function (array $s, bool $saved): string {
    if (!$saved) unset($s['saved']);
    foreach ($s['disks'] as &$x) $x['units'] = (object)$x['units'];
    unset($x);
    $s['disks'] = (object)$s['disks'];
    return costrel_json($s, true);
  };
  if ($flash || $now - (int)($st['saved'] ?? 0) >= COSTREL_RESTORE_SAVE_SECS) {
    $st['saved'] = $now;
    costrel_write_if_changed(costrel_restore_flash(), $enc($st, false));
  }
  costrel_write_if_changed(costrel_restore_ram(), $enc($st, true));
}

/* Pure. Can a restore run now? $chk: costrel_array_check(); $array: costrel_array_read().
   open: a failed disk is known; ready: Unraid's part is done. targets: slot => mount point of a
   replaced or emptied, mounted disk; gone: slots that left the array; accept: the slots whose new
   disk the inventory takes at the finish. why: what is missing, for people. */
function costrel_restore_ready(array $chk, array $array): array {
  $r = ['open' => (bool)$chk['restore'], 'ready' => false, 'stage' => $chk['stage'], 'slots' => [], 'targets' => [],
        'gone' => [], 'accept' => [], 'why' => ''];
  // the array check's first message names the state (a stage is a code, not for people)
  $first = (string)($chk['problems'][0]['msg'] ?? '');
  if (!$chk['restore']) {
    $r['why'] = $chk['ok'] ? 'no failed disk: there is nothing to restore' : ($first !== '' ? "no replaced disk: $first" : 'the array is stopped, no replaced disk');
    return $r;
  }
  if (($array['md_state'] ?? '') !== 'STARTED') {
    $r['why'] = "the array is not started ($first): first Unraid's part - assign the new disk, Tools > New Config, start the array, format the new disk";
    return $r;
  }
  foreach ($chk['problems'] as $p) {
    $s = (string)$p['slot'];
    if (in_array($p['code'], ['replaced', 'disk_empty', 'restoring'], true) && isset($array['disks'][$s])) {
      $r['targets'][$s] = $array['disks'][$s]['mountpoint']; $r['accept'][] = $s;
    } elseif ($p['code'] === 'slot_gone') {
      $r['gone'][] = $s;
    } elseif ($p['code'] === 'replaced_unformatted') {
      $r['why'] = "$s is not formatted yet: format it in Unraid (Main, Array Operation)"; return $r;
    } else {
      $r['why'] = $p['msg']; return $r;
    }
  }
  $r['slots'] = array_values(array_unique(array_merge(array_keys($r['targets']), $r['gone'])));
  $r['ready'] = true;
  return $r;
}

/* The restore check against the system now. $wake false: no inventory copy of a sleeping disk
   (the GUI asks often; the flash holds the newest generation first). */
function costrel_restore_check(bool $wake = true): array {
  $array = costrel_array_read();
  [$g] = costrel_inv_latest($array, $wake);
  return costrel_restore_ready(costrel_inv_array_check($array, $g), $array) + ['inventory' => $g['created']];
}

/* restore-mark: restore mode for a slot by hand (KONZEPT, Restore-Assistent: "disk3 was replaced"),
   for a disk Unraid does not report as failed but that lost files (xfs_repair, a disk copied with
   gaps). The state begins with the slot, as after the first restored piece: the array check keeps it
   in restore mode, the plan compares the inventory with /mnt/user, costrel-restore finish ends it.
   A disk marked by mistake loses nothing: the plan finds nothing missing, the finish ends it.
   $chk: costrel_inv_array_check(); $g: the inventory. */
function costrel_restore_mark(string $slot, array $chk, array $array, array $g, ?int $now = null): array {
  $now = $now ?? time();
  if (preg_match('/^disk[1-9][0-9]{0,2}$/', $slot) !== 1) return [null, ['unknown array disk']];
  if ($chk['restore'] || costrel_restore_slots()) return [null, ['a restore is open already']];
  if (($array['md_state'] ?? '') !== 'STARTED') return [null, ['the array is not started']];
  if (!$chk['ok']) return [null, [(string)($chk['problems'][0]['msg'] ?? 'the array check fails')]];
  if (!isset($g['slots'][$slot])) return [null, ["$slot is not in the array inventory"]];
  if ((string)($array['disks'][$slot]['mountpoint'] ?? '') === '') return [null, ["$slot is not a mounted array disk"]];
  $st = costrel_restore_empty();
  $st['started'] = $now; $st['slots'] = [$slot];
  try { costrel_restore_save($st, true, $now); } catch (Throwable $t) { return [null, [$t->getMessage()]]; }
  return [['slot' => $slot, 'started' => $now], []];
}

/* The newest plan (plan.json in RAM), if it is fit to act on: present mode, made from the newest
   inventory, at most COSTREL_RESTORE_PLAN_AGE old. */
function costrel_restore_plan(int $inventory, int $now): ?array {
  $p = json_decode((string)@file_get_contents(costrel_plan_dir() . '/plan.json'), true);
  if (!is_array($p) || ($p['mode'] ?? '') !== 'present' || (int)($p['inventory'] ?? -1) !== $inventory
      || (int)($p['created'] ?? 0) < $now - COSTREL_RESTORE_PLAN_AGE) return null;
  return $p;
}

/* The restore list of a cold disk from the plan: "share/path" each. */
function costrel_restore_list(string $disk): array {
  $t = @file_get_contents(costrel_plan_dir() . "/$disk.files0");
  return $t === false ? [] : array_values(array_filter(explode("\0", $t), static fn($x) => $x !== ''));
}

/* The slot each listed file was on, from the plan ("share/path" => slot; '' = unknown, left out). */
function costrel_restore_list_slots(string $disk): array {
  $l = costrel_restore_list($disk);
  $t = @file_get_contents(costrel_plan_dir() . "/$disk.slots0");
  $s = $t === false ? [] : explode("\0", $t);
  $o = [];
  foreach ($l as $i => $p) if (($s[$i] ?? '') !== '') $o[$p] = (string)$s[$i];
  return $o;
}

function costrel_restore_context(string $disk): array {
  $m = costrel_model();
  if (($m['disks'][$disk]['state'] ?? '') !== 'active') return [null, ["disk $disk is not an active cold disk"]];
  $sid = (string)$m['disks'][$disk]['source'];
  $src = $m['sources'][$sid] ?? null;
  if (!$src) return [null, ["disk $disk has no source"]];
  $a = costrel_assign_load()['sources'][$sid] ?? ['units' => [], 'split' => []];
  return [['model' => $m, 'label' => (string)$m['disks'][$disk]['label'], 'share' => (string)$src['share'],
           'depth' => (int)$src['depth'], 'split' => array_fill_keys($a['split'], true)], []];
}

/* Pure. What to do for one cold disk. $list: "share/path" of the plan; $slotOf: path => slot it
   was on (a file that came after the inventory has none: it goes to the only failed slot, if
   there is one); $targets: slot => mount point; $user: everything through /mnt/user; $sizes: path =>
   size on the cold disk; $pending: the disk's units of the state. Returns [items, need per target,
   gone: slot => files, unsafe units]. Items: key => {unit, target, mode, dir, copy: [paths], bytes};
   units still to check come first. */
function costrel_restore_items(array $ctx, array $list, array $slotOf, array $targets, bool $user, array $sizes, array $pending): array {
  $share = $ctx['share'];
  $items = []; $need = []; $gone = []; $unsafe = [];
  $only = count($ctx['failed'] ?? []) === 1 ? (string)$ctx['failed'][0] : '';
  foreach ($list as $sp) {
    $sp = (string)$sp;
    if (!str_starts_with($sp, "$share/")) continue;
    $path = substr($sp, strlen($share) + 1);
    $slot = (string)($slotOf[$path] ?? $only);
    if (!$user && !isset($targets[$slot])) { $gone[$slot] = ($gone[$slot] ?? 0) + 1; continue; }
    $target = $user ? 'user' : $slot;
    $unit = costrel_unit_of($path, $ctx['depth'], $ctx['split']);
    if (!costrel_run_safe_unit($unit)) { $unsafe[$unit] = true; continue; }
    $size = (int)($sizes[$path] ?? 0);
    $k = "$target/$unit";
    $items[$k] = $items[$k] ?? ['unit' => $unit, 'target' => $target, 'copy' => [], 'bytes' => 0];
    $items[$k]['copy'][] = $path;
    $items[$k]['bytes'] += $size;
    $need[$target] = ($need[$target] ?? 0) + $size;
  }
  foreach ($pending as $k => $r) {
    if (!in_array($r['status'] ?? '', ['copying', 'copied'], true)) continue;
    if ((string)$r['target'] !== 'user' && !isset($targets[(string)$r['target']])) continue;   // its slot is no target any more
    $items[(string)$k] = $items[(string)$k] ?? ['unit' => (string)$r['unit'], 'target' => (string)$r['target'], 'copy' => [], 'bytes' => 0];
  }
  uasort($items, static fn($a, $b) => [$a['copy'] !== [], costrel_unit_cmp($a['unit'], $b['unit']), $a['target']]
                                    <=> [$b['copy'] !== [], 0, $b['target']]);
  foreach ($items as &$it) { $it['mode'] = costrel_run_unit_mode($it['unit']); $it['dir'] = costrel_run_unit_dir($it['unit']); }
  unset($it);
  return [$items, $need, $gone, array_keys($unsafe)];
}

/* Pure. Targets whose free space is short: [{target, need, avail}]. $avail: target => bytes. */
function costrel_restore_space(array $need, array $avail): array {
  $short = [];
  foreach ($need as $t => $b) {
    $a = $avail[(string)$t] ?? null;
    if ($a === null || $b + max(COSTREL_RESTORE_SLACK, intdiv($b, 100)) > $a) $short[] = ['target' => (string)$t, 'need' => $b, 'avail' => (int)($a ?? 0)];
  }
  return $short;
}

/* restore-targets: where the files of this disk may go, "target<TAB>path" for the free space. */
function costrel_restore_targets(string $disk): array {
  [$ctx, $e] = costrel_restore_context($disk);
  if ($e) return [null, $e];
  $r = costrel_restore_check();
  if (!$r['ready']) return [null, [$r['why']]];
  $t = $r['targets'];
  $t['user'] = "/mnt/user/$ctx[share]";
  return [$t, []];
}

/* restore-prepare: the items of this cold disk (writes items.json and the lists), or why not.
   Returns [summary, errors]; summary.refused is set (and nothing written) when a file has no
   target or a target is short of space. */
function costrel_restore_prepare(string $disk, string $mnt, bool $user, array $avail, ?int $now = null): array {
  $now = $now ?? time();
  [$ctx, $e] = costrel_restore_context($disk);
  if ($e) return [null, $e];
  $array = costrel_array_read();
  [$g] = costrel_inv_latest($array);
  $ready = costrel_restore_ready(costrel_inv_array_check($array, $g), $array);
  if (!$ready['ready']) return [null, [$ready['why']]];
  if (!costrel_restore_plan((int)$g['created'], $now)) return [null, ['no current restore plan (costrel-plan)']];
  $failed = array_flip($ready['slots']);
  $slotOf = [];
  foreach ($g['rows'] as $slot => $rows) {
    if (!isset($failed[(string)$slot])) continue;
    foreach ($rows as $r) if ((string)$r[0] === $ctx['share'] && !isset($slotOf[$r[1]])) $slotOf[$r[1]] = (string)$slot;
  }
  // the plan knows the slot of a file it lists under another name (renamed since the inventory)
  foreach (costrel_restore_list_slots($disk) as $sp => $slot) {
    if (str_starts_with((string)$sp, "$ctx[share]/") && isset($failed[$slot])) $slotOf[substr((string)$sp, strlen($ctx['share']) + 1)] = $slot;
  }
  $sizes = [];
  foreach (costrel_cold_load($disk)['rows'] ?? [] as $r) if ((string)$r[0] === $ctx['share']) $sizes[$r[1]] = (int)$r[2];
  $st = costrel_restore_load();
  $resumed = $st['started'] > 0;
  if (!$resumed) { $st['started'] = $now; $st['slots'] = $ready['slots']; }
  $ctx['failed'] = $ready['slots'];
  [$items, $need, $gone, $unsafe] = costrel_restore_items($ctx, costrel_restore_list($disk), $slotOf, $ready['targets'], $user,
                                                          $sizes, $st['disks'][$disk]['units'] ?? []);
  $short = costrel_restore_space($need, $avail);
  $files = array_sum(array_map(static fn($x) => count($x['copy']), $items));
  $sum = ['disk' => $disk, 'label' => $ctx['label'], 'started' => $st['started'], 'resumed' => $resumed, 'user' => $user,
          'units' => count($items), 'copy' => count(array_filter($items, static fn($x) => $x['copy'] !== [])),
          'check' => count(array_filter($items, static fn($x) => $x['copy'] === [])), 'files' => $files,
          'bytes' => array_sum(array_column($items, 'bytes')), 'need' => (object)$need,
          'unsafe' => array_map('costrel_tsv_esc', $unsafe), 'refused' => null];
  $dir = costrel_restore_dir($disk);
  try {
    foreach (array_merge(glob("$dir/*.files0") ?: [], glob("$dir/*.out") ?: [], glob("$dir/*.err") ?: [], glob("$dir/res/*") ?: []) as $f) @unlink($f);
    @unlink("$dir/items.json");
    if ($gone || $short) {
      $sum['refused'] = ['gone' => array_map(static fn($s, $n) => ['slot' => (string)$s, 'files' => $n], array_keys($gone), $gone), 'space' => $short];
      return [$sum, []];
    }
    $res = "$dir/res";
    if (!is_dir($res) && !@mkdir($res, 0755, true)) throw new RuntimeException("cannot create $res");
    $list = [];
    foreach (array_values($items) as $i => $it) {
      if ($it['copy']) costrel_write_if_changed("$dir/$i.files0", implode("\0", $it['copy']) . "\0");
      $list[] = ['unit' => $it['unit'], 'target' => $it['target'], 'mode' => $it['mode'], 'dir' => $it['dir'],
                 'copy' => count($it['copy']), 'bytes' => $it['bytes']];
    }
    $roots = $ready['targets'] + ['user' => '/mnt/user'];
    costrel_write_if_changed("$dir/items.json", costrel_json(['disk' => $disk, 'mnt' => $mnt, 'share' => $ctx['share'], 'roots' => $roots, 'items' => $list]));
    if ($items) costrel_restore_save($st, !$resumed, $now);
  } catch (Throwable $t) {
    return [null, [$t->getMessage()]];
  }
  return [$sum, []];
}

function costrel_restore_items_load(string $disk): ?array {
  $j = json_decode((string)@file_get_contents(costrel_restore_dir($disk) . '/items.json'), true);
  return is_array($j) ? $j : null;
}

/* restore-items: NUL records index, copy (number of files to copy, 0 = check only), mode, cold
   root (<mnt>/<share>), target root (<target>/<share>), unit folder below the share ('' = the
   share folder). */
function costrel_restore_items_out(array $p): string {
  $o = '';
  foreach ($p['items'] as $i => $it) {
    $root = $p['roots'][$it['target']] ?? null;
    if ($root === null) continue;
    $o .= "$i\0$it[copy]\0$it[mode]\0$p[mnt]/$p[share]\0$root/$p[share]\0$it[dir]\0";
  }
  return $o;
}

/* Pure. The check of one unit: every file rsync would transfer differs (--existing: only files
   on both sides; --update: a newer file on the target is left alone). Paths below the unit. */
function costrel_restore_eval(array $lines): array {
  $r = ['differs_n' => 0, 'differs' => []];
  foreach ($lines as $line) {
    $x = costrel_brake_parse((string)$line);
    if (!$x || !in_array($x['op'], ['new', 'chg'], true) || str_ends_with($x['path'], '/')) continue;
    $r['differs_n']++;
    if (count($r['differs']) < COSTREL_RESTORE_LIST_MAX) {
      $d = ['path' => $x['path']];
      if (!costrel_utf8($x['path'])) $d['b64'] = base64_encode($x['path']);
      $r['differs'][] = $d;
    }
  }
  return $r;
}

/* restore-step: records one step of item $i.
     start               the copy begins: the unit needs a check from now on
     copied ok|partial|error|stopped   after the copy: which listed files are there now (stopped:
                         rsync was ended; a file is there only once it is whole)
     checked ok|error    after the check (ok: evaluate <i>.out)
   Returns the item's result and log lines (names escaped: one line each). */
function costrel_restore_step(string $disk, int $i, string $step, string $result, ?int $now = null): array {
  $now = $now ?? time();
  $p = costrel_restore_items_load($disk);
  $it = $p['items'][$i] ?? null;
  $okres = ['start' => [''], 'copied' => ['ok', 'partial', 'error', 'stopped'], 'checked' => ['ok', 'error']];
  if (!$it || !in_array($result, $okres[$step] ?? [], true)) return [null, ['no such item, or a bad step']];
  $dir = costrel_restore_dir($disk);
  $k = "$it[target]/$it[unit]";
  $st = costrel_restore_load();
  $rec = $st['disks'][$disk]['units'][$k] ?? ['unit' => $it['unit'], 'target' => $it['target'], 'status' => 'copying', 'at' => $now,
                                              'restored' => 0, 'bytes' => 0, 'missing' => 0, 'differs_n' => 0, 'differs' => []];
  $res = json_decode((string)@file_get_contents("$dir/res/$i"), true);
  $res = is_array($res) ? $res : ['v' => 'copied', 'restored' => 0, 'bytes' => 0, 'missing' => (int)$rec['missing'], 'differs' => 0];
  $name = costrel_unit_log($it['unit']);
  $to = $it['target'] === 'user' ? '/mnt/user' : $it['target'];
  $log = [];
  $base = ($p['roots'][$it['target']] ?? '') . "/$p[share]";
  if ($step === 'start') {
    $rec['status'] = 'copying'; $rec['at'] = $now;
  } elseif ($step === 'copied') {
    $paths = array_values(array_filter(explode("\0", (string)@file_get_contents("$dir/$i.files0")), static fn($x) => $x !== ''));
    $there = 0; $bytes = 0;
    foreach ($paths as $path) {
      $s = @lstat("$base/$path");
      if ($s !== false) { $there++; $bytes += (int)$s['size']; }
    }
    $missing = count($paths) - $there;
    $rec['status'] = 'copied'; $rec['at'] = $now;
    $rec['restored'] += $there; $rec['bytes'] += $bytes;
    if ($result === 'stopped') {   // the rest is not missing: the next restore lists it again
      $res = ['v' => 'stopped', 'restored' => $there, 'bytes' => $bytes, 'missing' => 0, 'differs' => 0];
      $log[] = "$name -> $to: $there of " . count($paths) . ' files restored before the stop (' . costrel_size_log($bytes) . ')';
    } else {
      $rec['missing'] = $missing;
      $res = ['v' => $result === 'error' ? 'error' : ($missing > 0 ? 'partial' : 'copied'), 'restored' => $there, 'bytes' => $bytes, 'missing' => $missing, 'differs' => 0];
      $log[] = "$name -> $to: $there of " . count($paths) . ' files restored (' . costrel_size_log($bytes) . ')'
             . ($missing > 0 ? ", $missing not restored (see the rsync messages)" : '') . ($result === 'error' ? ' - rsync failed' : '');
    }
  } else {   // checked
    if ($result === 'error') {
      $res['v'] = 'error';
      $log[] = "$name: the check failed, it is checked again with the next restore from this disk";
    } else {
      $t = @file_get_contents("$dir/$i.out");
      if ($t === false) return [null, ["no output of item $i"]];
      $ev = costrel_restore_eval(explode("\n", $t));
      $rec['status'] = $ev['differs_n'] > 0 ? 'differs' : 'checked'; $rec['at'] = $now;
      $rec['differs_n'] = $ev['differs_n']; $rec['differs'] = $ev['differs'];
      $res['differs'] = $ev['differs_n'];
      $res['v'] = $ev['differs_n'] > 0 ? 'differs' : ((int)$rec['missing'] > 0 ? 'partial' : 'ok');
      $pre = $it['dir'] === '' ? '' : $it['dir'] . '/';
      foreach ($ev['differs'] as $d) $log[] = 'DIFFERS after the restore: ' . costrel_tsv_esc($pre . $d['path']) . " ($to)";
      if ($ev['differs_n'] > count($ev['differs'])) $log[] = 'DIFFERS after the restore: ' . ($ev['differs_n'] - count($ev['differs'])) . " more in $name";
    }
  }
  $st['disks'][$disk]['units'][$k] = $rec;
  try {
    costrel_restore_save($st, false, $now);
    if ($step !== 'start') costrel_write_if_changed("$dir/res/$i", costrel_json($res));
  } catch (Throwable $t) {
    return [null, [$t->getMessage()]];
  }
  return [['unit' => $it['unit'], 'target' => $it['target'], 'status' => $rec['status'], 'result' => $res['v'], 'log' => $log], []];
}

/* Pure. What the plan still has: per cold disk files and bytes, never backed up, excluded on
   purpose, unclear. */
function costrel_restore_plan_left(array $plan): array {
  $o = ['cold' => [], 'none' => 0, 'none_bytes' => 0, 'excluded' => 0, 'unclear' => 0];
  foreach ($plan['sources'] ?? [] as $s) {
    foreach ($s['cold'] ?? [] as $c) {
      $d = (string)$c['disk'];
      $o['cold'][$d] = $o['cold'][$d] ?? ['disk' => $d, 'label' => (string)$c['label'], 'files' => 0, 'bytes' => 0];
      $o['cold'][$d]['files'] += (int)$c['files']; $o['cold'][$d]['bytes'] += (int)$c['bytes'];
    }
    $o['none'] += (int)($s['none']['files'] ?? 0); $o['none_bytes'] += (int)($s['none']['bytes'] ?? 0);
    $o['excluded'] += (int)($s['excluded']['files'] ?? 0);
    $o['unclear'] += (int)($s['unclear']['files'] ?? 0);
  }
  $o['cold'] = array_values($o['cold']);
  return $o;
}

/* restore-finish: the result of this restore from one cold disk; the state to the flash.
   Status: interrupted (disk lost) | error | differs | stopped | partial (files not readable) | ok. */
function costrel_restore_finish(string $disk, bool $stopped, bool $lost, ?int $now = null): array {
  $now = $now ?? time();
  [$ctx, $e] = costrel_restore_context($disk);
  if ($e) return [null, $e];
  $p = costrel_restore_items_load($disk) ?? ['items' => []];
  $dir = costrel_restore_dir($disk);
  $t = ['units' => count($p['items']), 'done' => 0, 'restored' => 0, 'bytes' => 0, 'missing' => 0, 'differs' => 0, 'failed' => 0, 'unchecked' => 0];
  foreach (array_keys($p['items']) as $i) {
    $r = json_decode((string)@file_get_contents("$dir/res/$i"), true);
    if (!is_array($r)) continue;
    // the messages say "restored and checked": a unit copied but not checked yet is not counted
    if (!in_array($r['v'], ['copied', 'stopped'], true)) { $t['restored'] += (int)$r['restored']; $t['bytes'] += (int)$r['bytes']; }
    $t['missing'] += (int)$r['missing']; $t['differs'] += (int)$r['differs'];
    if ($r['v'] === 'error') $t['failed']++;
    elseif (in_array($r['v'], ['ok', 'partial', 'differs'], true)) $t['done']++;
    else $t['unchecked']++;
  }
  $errors = [];
  $st = costrel_restore_load();
  try { if ($st['started'] > 0) costrel_restore_save($st, true, $now); } catch (Throwable $x) { $errors[] = $x->getMessage(); }
  $status = $lost ? 'interrupted' : ($t['failed'] > 0 ? 'error' : ($t['differs'] > 0 ? 'differs'
          : ($stopped || $t['done'] < $t['units'] ? 'stopped' : ($t['missing'] > 0 ? 'partial' : 'ok'))));
  $plan = json_decode((string)@file_get_contents(costrel_plan_dir() . '/plan.json'), true);
  $left = costrel_restore_plan_left(is_array($plan) ? $plan : []);
  $others = array_values(array_filter($left['cold'], static fn($c) => $c['disk'] !== $disk));
  return [['disk' => $disk, 'label' => $ctx['label'], 'status' => $status] + $t
          + ['others' => $others, 'none' => $left['none'], 'unclear' => $left['unclear'], 'errors' => $errors], []];
}

/* restore-show: the open restore for people and the GUI. */
function costrel_restore_show(): array {
  $st = costrel_restore_load();
  $m = costrel_model();
  $plan = json_decode((string)@file_get_contents(costrel_plan_dir() . '/plan.json'), true);
  $disks = [];
  foreach ($st['disks'] as $d => $x) {
    $o = ['disk' => (string)$d, 'label' => (string)($m['disks'][$d]['label'] ?? $d), 'units' => count($x['units']), 'checked' => 0,
          'unchecked' => 0, 'restored' => 0, 'bytes' => 0, 'missing' => 0, 'differs' => []];
    foreach ($x['units'] as $r) {
      $o['restored'] += (int)$r['restored']; $o['bytes'] += (int)$r['bytes']; $o['missing'] += (int)$r['missing'];
      if (in_array($r['status'], ['copying', 'copied'], true)) $o['unchecked']++; else $o['checked']++;
      if ($r['status'] === 'differs') $o['differs'][] = ['unit' => $r['unit'], 'target' => $r['target'], 'differs_n' => (int)$r['differs_n'], 'differs' => $r['differs']];
    }
    $disks[] = $o;
  }
  $r = costrel_restore_check();
  return ['open' => $r['open'], 'ready' => $r['ready'], 'why' => $r['why'], 'slots' => $r['slots'], 'started' => $st['started'],
          'disks' => $disks, 'plan' => is_array($plan) ? ['created' => (int)($plan['created'] ?? 0), 'mode' => (string)($plan['mode'] ?? '')]
                                                       + costrel_restore_plan_left($plan) : null];
}

/* Pure. What still keeps the restore from its finish, per cold disk: files to restore (files,
   bytes), units restored but unchecked, restored files that differ. */
function costrel_restore_blockers(array $left, array $st, array $labels): array {
  $o = [];
  $at = static function (string $d, string $label) use (&$o): void {
    $o[$d] = $o[$d] ?? ['disk' => $d, 'label' => $label, 'files' => 0, 'bytes' => 0, 'unchecked' => 0, 'differs' => 0];
  };
  foreach ($left['cold'] as $c) if ($c['files'] > 0) { $at((string)$c['disk'], (string)$c['label']); $o[$c['disk']]['files'] = (int)$c['files']; $o[$c['disk']]['bytes'] = (int)$c['bytes']; }
  foreach ($st['disks'] as $d => $x) {
    $un = count(array_filter($x['units'], static fn($r) => in_array($r['status'], ['copying', 'copied'], true)));
    $df = array_sum(array_map(static fn($r) => $r['status'] === 'differs' ? (int)$r['differs_n'] : 0, $x['units']));
    if (!$un && !$df) continue;
    $at((string)$d, (string)($labels[$d] ?? $d));
    $o[$d]['unchecked'] = $un; $o[$d]['differs'] = $df;
  }
  return array_values($o);
}

/* Pure. Why the restore may not be finished yet, in words (empty: it may). One sentence per fact,
   with its own text for 1 (the log; the history's reason of a refused finish, translated). */
function costrel_restore_open_items(array $left, array $st, array $labels): array {
  $o = [];
  foreach (costrel_restore_blockers($left, $st, $labels) as $b) {
    $l = $b['label']; $n = $b['files']; $u = $b['unchecked']; $df = $b['differs'];
    [$sz, $su] = costrel_size_parts($b['bytes']);
    if ($n) $o[] = $n === 1 ? "$l: 1 file still to restore ($sz $su)" : "$l: $n files still to restore ($sz $su)";
    if ($u) $o[] = $u === 1 ? "$l: 1 unit restored but not checked yet (plug it in and run the restore again)"
                            : "$l: $u units restored but not checked yet (plug it in and run the restore again)";
    if ($df) $o[] = $df === 1 ? "$l: 1 restored file differs from the cold disk (costrel-restore show)"
                              : "$l: $df restored files differ from the cold disk (costrel-restore show)";
  }
  return $o;
}

/* restore-close: may the restore end? Then the report and the re-acquire list to the flash, slots
   that left the array retired. Returns [{accept, retired, archive, open}, errors]; with open items
   and no $force: [{refused: [...]}, []]. */
function costrel_restore_close(bool $force, ?int $now = null): array {
  $now = $now ?? time();
  $r = costrel_restore_check();
  if (!$r['ready']) return [null, [$r['why']]];
  $plan = costrel_restore_plan((int)$r['inventory'], $now);
  if (!$plan) return [null, ['no current restore plan (costrel-plan)']];
  $st = costrel_restore_load();
  $m = costrel_model();
  $labels = array_map(static fn($d) => (string)$d['label'], $m['disks']);
  $left = costrel_restore_plan_left($plan);
  $open = costrel_restore_open_items($left, $st, $labels);
  if ($open && !$force) return [['refused' => $open], []];
  $started = $st['started'] > 0 ? $st['started'] : $now;
  $dir = costrel_restore_done_dir();
  $arch = "$dir/$started.json";
  $reacq = "$dir/$started-none.txt";
  // the re-acquire list: never backed up, and (finished anyway) what was not restored - Costrel
  // forgets it now, and the next run removes it from the cold disk
  $lines = [];
  $none = @file_get_contents(costrel_plan_dir() . '/none.txt');
  foreach ($none === false ? [] : explode("\n", $none) as $l) if ($l !== '') $lines[] = $l;
  $never = count($lines);
  foreach ($left['cold'] as $c) foreach (costrel_restore_list($c['disk']) as $sp) $lines[] = costrel_tsv_esc($sp);
  try {
    $disks = $st['disks'];
    foreach ($disks as &$x) $x['units'] = (object)$x['units'];
    unset($x);
    // written once: a finish that is run again (the inventory failed) would see nothing lost
    if (!is_file($arch)) costrel_write_if_changed($arch, costrel_json(['started' => $started, 'finished' => $now, 'slots' => $r['slots'], 'forced' => $open !== [],
                                                  'open' => $open, 'never_backed_up' => $never, 'not_restored' => count($lines) - $never,
                                                  'plan' => $plan, 'disks' => (object)$disks], true));
    if ($lines && !is_file($reacq)) costrel_write_if_changed($reacq, implode("\n", $lines) . "\n");
  } catch (Throwable $t) {
    return [null, [$t->getMessage()]];
  }
  if ($r['gone']) {
    $e = costrel_model_update(static function (array $mm) use ($r) {
      $mm['retired_slots'] = array_values(array_unique(array_merge($mm['retired_slots'], $r['gone'])));
      return $mm;
    });
    if ($e) return [null, ['model: ' . $e[0]]];
  }
  return [['accept' => $r['accept'], 'retired' => $r['gone'], 'archive' => $arch, 'open' => $open,
           'reacquire' => is_file($reacq) ? $reacq : '', 'never_backed_up' => $never, 'not_restored' => count($lines) - $never], []];
}

/* restore-clear: the restore has ended (the inventory took the new disks): its state goes. */
function costrel_restore_clear(): array {
  foreach ([costrel_restore_ram(), costrel_restore_flash()] as $f) if (is_file($f) && !@unlink($f)) return ["cannot remove $f"];
  foreach (glob(COSTREL_VAR . '/restore/*', GLOB_ONLYDIR) ?: [] as $d) {
    foreach (array_merge(glob("$d/res/*") ?: [], glob("$d/*") ?: []) as $f) if (is_file($f)) @unlink($f);
    @rmdir("$d/res"); @rmdir($d);
  }
  return [];
}

/* ---- The Restore tab (api.php restore): what it shows, from what is there; it wakes no disk. */

const COSTREL_RESTORE_STEPS = ['assign', 'new_config', 'start', 'format', 'costrel'];
const COSTREL_RESTORE_VIEW_UNITS = 500;      // units listed per group (all are counted)
const COSTREL_RESTORE_VIEW_DIFFS = 50;       // differing files listed per unit

/* Pure. Unraid's part of a restore and Costrel's (docs/KONZEPT.md, Restore-Assistent 1), as steps:
   [{step, state: done|now|todo}]. The step to do now follows from the array check's stage: a disk
   missing -> assign the new one; a different disk -> Tools > New Config; New Config done -> start
   the array; new disk unformatted -> format it; replaced and mounted -> Costrel restores. Any other
   problem (an unhealthy disk, an array error) names no step: every step is todo, the check's
   messages say what is wrong. No failed disk: no steps. */
function costrel_restore_steps(bool $open, string $stage, string $md, bool $ready): array {
  if (!$open) return [];
  $now = match ($stage) {
    'disk_missing' => 'assign', 'disk_wrong' => 'new_config', 'new_config' => 'start', 'replaced_unformatted' => 'format',
    'replaced', 'disk_empty', 'slot_gone', 'restoring' => $md !== 'STARTED' ? 'start' : ($ready ? 'costrel' : ''),
    default => '',
  };
  $i = $now === '' ? -1 : array_search($now, COSTREL_RESTORE_STEPS, true);
  $o = [];
  foreach (COSTREL_RESTORE_STEPS as $j => $k) $o[] = ['step' => $k, 'state' => $i < 0 ? 'todo' : ($j < $i ? 'done' : ($j === $i ? 'now' : 'todo'))];
  return $o;
}

/* Pure. The units of a plan group as the tab lists them: share/unit, files, bytes; at most
   COSTREL_RESTORE_VIEW_UNITS, the rest counted in 'more'. */
function costrel_restore_view_units(array $groups): array {
  $u = [];
  foreach ($groups as [$share, $units]) foreach ($units as $x) $u[] = ['unit' => "$share/" . $x['unit'], 'files' => (int)$x['files'], 'bytes' => (int)$x['bytes']];
  return ['units' => array_slice($u, 0, COSTREL_RESTORE_VIEW_UNITS), 'more' => max(0, count($u) - COSTREL_RESTORE_VIEW_UNITS)];
}

/* Pure. Everything the Restore tab shows.
   $ready: costrel_restore_ready(); $chk: the array check; $array: costrel_array_read(); $g: the
   newest inventory; $st: the restore state; $plan: plan.json or null; $m: the model; $attached:
   disk id => true; $hist: the history (oldest first); $done: the finished restores (archives:
   [{id, finished, slots, forced, never, not_restored, list}]); $finishing: costrel-restore finish
   runs; $job: the job that runs or null.
   plan: the plan that fits the situation - a failed disk: made for those slots from this
   inventory, present mode once the array runs (provisional, from the flash, before); no failed
   disk: the last "what if" (slots mode). Per cold disk its part of the plan, its restore state,
   the space its files need on each target, and its last restore since the last finish. */
function costrel_restore_view_build(array $ready, array $chk, array $array, array $g, array $st, ?array $plan, array $m,
                                    array $attached, array $hist, array $done, bool $finishing, ?array $job): array {
  $md = (string)($array['md_state'] ?? '');
  $open = $ready['open'] || $st['started'] > 0;
  // the slots the plan is made for: costrel-plan takes the check's slots once it suspects a restore
  $failed = $chk['restore'] ? array_values(array_map('strval', $chk['slots'])) : [];
  sort($failed, SORT_NATURAL);
  $want = $open ? costrel_plan_mode($array) : 'slots';
  $pslots = $plan ? array_map('strval', (array)($plan['slots'] ?? [])) : [];
  sort($pslots, SORT_NATURAL);
  $fits = $plan !== null && ($plan['mode'] ?? '') === $want && (int)($plan['inventory'] ?? -1) === (int)$g['created']
          && (!$open || $pslots === $failed);
  // the history since the last finished restore: this restore's events
  $since = 0;
  foreach ($hist as $e) if ($e['kind'] === 'finish' && $e['status'] === 'finished') $since = max($since, (int)$e['t']);
  $last = []; $finish = null;
  foreach ($hist as $e) {
    if ((int)$e['t'] <= $since) continue;
    if ($e['kind'] === 'restore') $last[(string)$e['disk']] = ['t' => (int)$e['t'], 'status' => (string)$e['status'], 'reason' => (string)($e['reason'] ?? '')]
      + array_intersect_key($e, array_flip(['restored', 'bytes', 'missing', 'differs']));
    if ($e['kind'] === 'finish') $finish = ['t' => (int)$e['t'], 'status' => (string)$e['status'], 'reason' => (string)($e['reason'] ?? '')];
  }
  // the plan per cold disk, over the sources
  $cold = []; $none = []; $unclear = []; $excluded = ['files' => 0, 'bytes' => 0];
  $tot = ['lost' => 0, 'lost_bytes' => 0, 'deleted' => 0, 'after' => 0, 'none' => 0, 'none_bytes' => 0, 'unclear' => 0];
  if ($fits) {
    foreach ($plan['sources'] ?? [] as $s) {
      $share = (string)$s['share'];
      $tot['lost'] += (int)($s['lost']['files'] ?? 0); $tot['lost_bytes'] += (int)($s['lost']['bytes'] ?? 0);
      $tot['deleted'] += (int)($s['deleted'] ?? 0); $tot['after'] += (int)($s['after']['files'] ?? 0);
      $tot['none'] += (int)($s['none']['files'] ?? 0); $tot['none_bytes'] += (int)($s['none']['bytes'] ?? 0);
      $tot['unclear'] += (int)($s['unclear']['files'] ?? 0);
      $excluded['files'] += (int)($s['excluded']['files'] ?? 0); $excluded['bytes'] += (int)($s['excluded']['bytes'] ?? 0);
      $none[] = [$share, $s['none']['units'] ?? []]; $unclear[] = [$share, $s['unclear']['units'] ?? []];
      foreach ($s['cold'] ?? [] as $c) {
        $d = (string)$c['disk'];
        $cold[$d] = $cold[$d] ?? ['files' => 0, 'bytes' => 0, 'changed' => 0, 'groups' => [], 'need' => []];
        $cold[$d]['files'] += (int)$c['files']; $cold[$d]['bytes'] += (int)$c['bytes']; $cold[$d]['changed'] += (int)$c['changed'];
        $cold[$d]['groups'][] = [$share, $c['units']];
        // the room its files need on each target (a unit of several slots counts on each: a hint;
        // costrel-restore checks it file by file)
        foreach ($c['units'] as $u) foreach ($u['slots'] ?? [] as $slot) $cold[$d]['need'][(string)$slot] = ($cold[$d]['need'][(string)$slot] ?? 0) + (int)$u['bytes'];
      }
    }
  }
  $restoreTargets = $ready['ready'] ? $ready['targets'] : [];
  $disks = [];
  foreach ($m['disks'] as $id => $d) {
    $id = (string)$id;
    if (($d['state'] ?? '') !== 'active') continue;
    $p = $cold[$id] ?? null;
    $x = $st['disks'][$id]['units'] ?? [];
    $state = ['units' => count($x), 'checked' => 0, 'unchecked' => 0, 'restored' => 0, 'bytes' => 0, 'missing' => 0, 'differs' => []];
    foreach ($x as $r) {
      $state['restored'] += (int)$r['restored']; $state['bytes'] += (int)$r['bytes']; $state['missing'] += (int)$r['missing'];
      if (in_array($r['status'], ['copying', 'copied'], true)) $state['unchecked']++; else $state['checked']++;
      if ($r['status'] === 'differs') $state['differs'][] = ['unit' => (string)$r['unit'], 'target' => (string)$r['target'], 'n' => (int)$r['differs_n'],
        'paths' => array_slice(array_map(static fn($f) => (string)$f['path'], $r['differs'] ?? []), 0, COSTREL_RESTORE_VIEW_DIFFS)];
    }
    $space = [];
    foreach ($p['need'] ?? [] as $slot => $need) {
      if (!isset($restoreTargets[$slot])) continue;
      $free = (int)($array['disks'][$slot]['fs_free'] ?? 0);
      $space[] = ['slot' => $slot, 'need' => $need, 'free' => $free, 'short' => $need + max(COSTREL_RESTORE_SLACK, intdiv($need, 100)) > $free];
    }
    $gone = $p ? array_values(array_intersect(array_keys($p['need']), $ready['gone'])) : [];
    $disks[] = ['id' => $id, 'label' => (string)$d['label'], 'source' => (string)($m['sources'][$d['source']]['share'] ?? ''),
                'attached' => !empty($attached[$id]), 'running' => $job !== null && $job['disk'] === $id,
                'plan' => $p ? ['files' => $p['files'], 'bytes' => $p['bytes'], 'changed' => $p['changed']] + costrel_restore_view_units($p['groups']) : null,
                'state' => $state, 'space' => $space, 'gone' => $gone, 'last' => $last[$id] ?? null];
  }
  // cold disks with something to restore first, in the plan's order, then the others by label
  $order = array_flip(array_keys($cold));
  usort($disks, static fn($a, $b) => [isset($order[$a['id']]) ? 0 : 1, $order[$a['id']] ?? 0, $a['label']] <=> [isset($order[$b['id']]) ? 0 : 1, $order[$b['id']] ?? 0, $b['label']]);
  $blockers = null;
  if ($fits && $want === 'present' && $ready['ready']) {
    $labels = array_map(static fn($d) => (string)$d['label'], $m['disks']);
    $blockers = costrel_restore_blockers(costrel_restore_plan_left($plan), $st, $labels);
  }
  $slots = [];
  foreach ($g['slots'] as $s => $x) $slots[] = ['slot' => (string)$s, 'files' => (int)$x['files'], 'bytes' => (int)$x['bytes']];
  usort($slots, static fn($a, $b) => strnatcmp($a['slot'], $b['slot']));
  return [
    'open' => $open, 'ready' => $ready['ready'], 'why' => $ready['why'], 'stage' => (string)$chk['stage'], 'md_state' => $md,
    'problems' => array_values(array_map(static fn($p) => ['code' => $p['code'], 'slot' => $p['slot'], 'msg' => $p['msg']], $chk['problems'])),
    'failed' => $failed, 'targets' => array_keys($restoreTargets), 'gone' => $ready['gone'],
    'steps' => costrel_restore_steps($open, (string)$chk['stage'], $md, $ready['ready']),
    'started' => (int)$st['started'], 'inventory' => (int)$g['created'],
    'plan' => $plan === null ? null : ['fits' => $fits, 'mode' => (string)($plan['mode'] ?? ''), 'provisional' => !empty($plan['provisional']),
              'slots' => $pslots, 'created' => (int)($plan['created'] ?? 0), 'inventory' => (int)($plan['inventory'] ?? 0),
              'journal' => is_array($plan['journal'] ?? null) ? ['complete' => !empty($plan['journal']['complete'])] : null] + ($fits ? $tot + [
              'excluded' => $excluded, 'none_units' => costrel_restore_view_units($none), 'unclear_units' => costrel_restore_view_units($unclear)] : []),
    'disks' => $disks, 'blockers' => $blockers, 'finish' => $finish, 'finishing' => $finishing, 'job' => $job,
    'done' => $done, 'slots' => $slots,
  ];
}

/* The finished restores, newest first (their reports on the flash). */
function costrel_restore_archives(): array {
  $o = [];
  foreach (glob(costrel_restore_done_dir() . '/*.json') ?: [] as $f) {
    if (!preg_match('/^(\d+)\.json$/', basename($f), $mm)) continue;
    $j = json_decode((string)@file_get_contents($f), true);
    if (!is_array($j)) continue;
    $o[] = ['id' => $mm[1], 'started' => (int)($j['started'] ?? 0), 'finished' => (int)($j['finished'] ?? 0), 'slots' => array_values(array_map('strval', (array)($j['slots'] ?? []))),
            'forced' => !empty($j['forced']), 'never' => (int)($j['never_backed_up'] ?? 0), 'not_restored' => (int)($j['not_restored'] ?? 0),
            'list' => is_file(costrel_restore_done_dir() . "/$mm[1]-none.txt")];
  }
  usort($o, static fn($a, $b) => $b['finished'] <=> $a['finished']);
  return $o;
}

/* Does costrel-restore finish run now? (It holds no disk, so the job progress does not show it.) */
function costrel_restore_finishing(): bool {
  foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $f) {
    $c = explode("\0", (string)@file_get_contents($f));
    foreach ($c as $k => $arg) if (str_ends_with($arg, '/costrel-restore') && ($c[$k + 1] ?? '') === 'finish') return true;
  }
  return false;
}

/* The re-acquire list a person can download: 'current' (the plan of the open restore: never backed
   up) or the id of a finished restore. Returns the file or null; never a path from outside. */
function costrel_restore_reacquire_file(string $id): ?string {
  if ($id === 'current') $f = costrel_plan_dir() . '/none.txt';
  elseif (preg_match('/^\d{1,12}$/', $id)) $f = costrel_restore_done_dir() . "/$id-none.txt";
  else return null;
  return is_file($f) ? $f : null;
}

/* The Restore tab's data now. */
function costrel_restore_view(): array {
  require_once __DIR__ . '/status.php';
  require_once __DIR__ . '/history.php';
  require_once __DIR__ . '/progress.php';
  $array = costrel_array_read();
  [$g] = costrel_inv_latest($array, false);
  $chk = costrel_inv_array_check($array, $g);
  $ready = costrel_restore_ready($chk, $array);
  $plan = json_decode((string)@file_get_contents(costrel_plan_dir() . '/plan.json'), true);
  $m = costrel_model();
  $serials = [];
  foreach ($m['disks'] as $id => $d) if (($d['state'] ?? '') === 'active') $serials[(string)$id] = (string)($d['serial'] ?? '');
  return costrel_restore_view_build($ready, $chk, $array, $g, costrel_restore_load(), is_array($plan) ? $plan : null, $m,
                                    costrel_status_attached($serials), costrel_history_load(), costrel_restore_archives(),
                                    costrel_restore_finishing(), costrel_progress());
}
