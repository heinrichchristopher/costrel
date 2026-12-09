<?php
/* costrel - verify of one cold disk (docs/KONZEPT.md, Prüflauf and "Abweichungen im Prüflauf"):
   per unit `rsync -n --checksum` from the array against the read-only mounted disk, with the
   options of the run. costrel-verify (scripts/lib/verify.sh) does the I/O; the decisions are here.

   What a difference means, per file:
     differs   same size and mtime on both sides, other content: the copy cannot be the backup of
               the file as it is, and a run would never notice (rsync copies only on size or
               mtime). Bit rot on either side - XFS has no data checksums. Listed with size and
               mtime of both sides; never overwritten automatically.
     pending   new or changed on the array (size or mtime differ), or deleted there: not backed up
               yet, the next run takes care of it. Counted, not listed.
   Metadata only (mode, owner, mtime with equal content) does not count.

   Units: those whose disk is this one and that are present (a unit moving away or vanished is
   not maintained here any more). Folders on the disk that no unit explains: the run reports them.

   Resumable: the state counts in cycles. A cycle starts with the first verify after the last
   complete one (or --restart) and is complete when every unit of the disk was verified in it; a
   stopped or failed verify continues with the units still open. A unit's result is kept until it
   is verified again. A unit is done in a cycle by the cycle it records, not by its time: two
   verifies in one second would otherwise see the units of the last one as done; a new cycle is
   always greater than every earlier one.

   State: /var/local/costrel/verify/<disk>.json while running (every unit), on the flash
   (COSTREL_PLG/verify/<disk>.json) at the end and at most every VERIFY_SAVE_SECS in between - a
   verify of 8 TB has thousands of units, the flash is not written for each. After a crash the
   flash state is at most that old: those units are verified again.
     {version, cycle: <start of the open cycle, 0 = none>, last: <the newest cycle ever opened>,
      units: {<unit>: {at, cycle, status: ok|differs|vanished|error, files, bytes, pending, differs_n,
                       differs: [{path, array: {size, mtime}, cold: {size, mtime}}]}},
      complete: null | {started, finished, units, files, bytes, differs, pending}}
   Paths that are not UTF-8 are shown with U+FFFD and carry b64 with the exact bytes.

   Files of a verify in RAM, /var/local/costrel/verify/<disk>/:
     items.json   verify-prepare: the units to verify now, mount point, share
     <i>.out      rsync output of item i;  res/<i>  ok | differs | vanished | error */
declare(strict_types=1);
require_once __DIR__ . '/base.php';
require_once __DIR__ . '/model.php';
require_once __DIR__ . '/assign.php';
require_once __DIR__ . '/run.php';

const COSTREL_VERIFY_SAVE_SECS = 1800;
const COSTREL_VERIFY_LIST_MAX = 200;   // differences listed per unit (all are counted)

function costrel_verify_ram(string $disk): string { return COSTREL_VAR . "/verify/$disk.json"; }
function costrel_verify_flash(string $disk): string { return COSTREL_PLG . "/verify/$disk.json"; }
function costrel_verify_dir(string $disk): string { return COSTREL_VAR . "/verify/$disk"; }

function costrel_verify_empty(): array { return ['version' => 1, 'cycle' => 0, 'last' => 0, 'units' => [], 'complete' => null]; }

/* A retired disk was erased (cold-drop): its verify results are about content that is gone. */
function costrel_verify_forget(string $disk): array {
  if (!costrel_is_id($disk)) return ["bad disk id"];
  foreach ([costrel_verify_ram($disk), costrel_verify_flash($disk)] as $f) if (is_file($f) && !@unlink($f)) return ["cannot remove $f"];
  $d = costrel_verify_dir($disk);
  foreach (array_merge(glob("$d/res/*") ?: [], glob("$d/*") ?: []) as $f) if (is_file($f)) @unlink($f);
  @rmdir("$d/res"); @rmdir($d);
  return [];
}

/* The state: the RAM copy while it exists (it is newer), else the flash. */
function costrel_verify_load(string $disk): array {
  foreach ([costrel_verify_ram($disk), costrel_verify_flash($disk)] as $f) {
    $j = json_decode((string)@file_get_contents($f), true);
    if (is_array($j) && ($j['version'] ?? 0) === 1) {
      return ['version' => 1, 'cycle' => (int)($j['cycle'] ?? 0), 'last' => (int)($j['last'] ?? 0), 'units' => (array)($j['units'] ?? []),
              'complete' => is_array($j['complete'] ?? null) ? $j['complete'] : null, 'saved' => (int)($j['saved'] ?? 0)];
    }
  }
  return costrel_verify_empty() + ['saved' => 0];
}

/* Writes the RAM state; the flash too when $flash or the last flash write is older than
   COSTREL_VERIFY_SAVE_SECS. Throws on a failed write. */
function costrel_verify_save(string $disk, array $st, bool $flash, int $now): void {
  if ($flash || $now - (int)($st['saved'] ?? 0) >= COSTREL_VERIFY_SAVE_SECS) {
    $st['saved'] = $now;
    $out = $st; unset($out['saved']);
    $out['units'] = (object)$out['units'];
    costrel_write_if_changed(costrel_verify_flash($disk), costrel_json($out, true));
  }
  $out = $st; $out['units'] = (object)$out['units'];
  costrel_write_if_changed(costrel_verify_ram($disk), costrel_json($out, true));
}

/* The start of the open verify cycle of $disk, 0 = none. Cheap, for the status every few seconds:
   only the head of the state file, where costrel_verify_save writes "cycle" right after "version"
   (the units follow and may be megabytes). The RAM copy first, like costrel_verify_load. */
function costrel_verify_open(string $disk): int {
  foreach ([costrel_verify_ram($disk), costrel_verify_flash($disk)] as $f) {
    if (!is_file($f)) continue;
    $h = (string)@file_get_contents($f, false, null, 0, 256);
    if (preg_match('/^\{\s*"version":\s*1,\s*"cycle":\s*(\d+)/', $h, $x)) return (int)$x[1];
    return costrel_verify_load($disk)['cycle'];   // another layout: read it all
  }
  return 0;
}

/* Discards the open cycle of $disk (Overview, "Discard the open verify"): the next verify starts
   from the beginning. The results the units got in it stay (they are what was seen: a difference
   found is still listed by verify-show), so do the last complete cycle and last_verify. Not while a
   verify of the disk runs: costrel-verify discard stops it first. Returns [discarded, errors]. */
function costrel_verify_discard(string $disk, ?int $now = null): array {
  if (!costrel_is_id($disk)) return [false, ['bad disk id']];
  $st = costrel_verify_load($disk);
  if ($st['cycle'] === 0) return [false, []];
  $st['cycle'] = 0;
  try { costrel_verify_save($disk, $st, true, $now ?? time()); } catch (Throwable $t) { return [false, [$t->getMessage()]]; }
  return [true, []];
}

/* Pure. The units to verify on disk $disk: present, assigned to it, usable as a path; disk by disk
   like a run (costrel_order_by_slot; $slots: costrel_inv_unit_slots), else in name order. */
function costrel_verify_units(string $disk, array $entries, array $slots = []): array {
  $o = [];
  uksort($entries, 'costrel_unit_cmp');
  foreach ($entries as $u => $e) {
    $u = (string)$u;
    if ($e['disk'] !== $disk || $e['gone'] || !costrel_run_safe_unit($u)) continue;
    $o[] = ['unit' => $u, 'mode' => costrel_run_unit_mode($u), 'dir' => costrel_run_unit_dir($u)];
  }
  return costrel_order_by_slot($o, $slots)[0];
}

/* Pure. Is unit $u done in the open cycle of $st? */
function costrel_verify_done(array $st, string $u): bool {
  $r = $st['units'][$u] ?? null;
  return $st['cycle'] > 0 && $r && (int)($r['cycle'] ?? 0) === $st['cycle'] && in_array($r['status'], ['ok', 'differs', 'vanished'], true);
}

/* Pure. Opens a cycle when none is open (or $restart), drops units no longer on the disk, and
   returns [state, the units still open in the cycle]. */
function costrel_verify_todo(array $st, array $units, bool $restart, int $now): array {
  if ($restart || $st['cycle'] === 0) $st['cycle'] = $st['last'] = max($now, $st['last'] + 1);
  $keep = array_flip(array_column($units, 'unit'));
  foreach (array_keys($st['units']) as $u) if (!isset($keep[(string)$u])) unset($st['units'][$u]);
  $todo = array_values(array_filter($units, static fn($x) => !costrel_verify_done($st, $x['unit'])));
  return [$st, $todo];
}

/* Pure. The totals of the open cycle (or of all kept results with $all). */
function costrel_verify_totals(array $st, array $units): array {
  $t = ['units' => count($units), 'done' => 0, 'files' => 0, 'bytes' => 0, 'differs' => 0, 'pending' => 0, 'errors' => 0];
  foreach ($units as $x) {
    $r = $st['units'][$x['unit']] ?? null;
    if (!$r) continue;
    if (costrel_verify_done($st, $x['unit'])) {
      $t['done']++; $t['files'] += (int)$r['files']; $t['bytes'] += (int)$r['bytes'];
      $t['differs'] += (int)$r['differs_n']; $t['pending'] += (int)$r['pending'];
    } elseif ($r['status'] === 'error' && $st['cycle'] > 0 && (int)($r['cycle'] ?? 0) === $st['cycle']) {
      $t['errors']++;
    }
  }
  return $t;
}

/* Pure. Closes the cycle when every unit is done. */
function costrel_verify_close(array $st, array $units, int $now): array {
  $t = costrel_verify_totals($st, $units);
  if ($st['cycle'] === 0 || $t['done'] < $t['units']) return $st;
  $st['complete'] = ['started' => $st['cycle'], 'finished' => $now, 'units' => $t['units'], 'files' => $t['files'],
                     'bytes' => $t['bytes'], 'differs' => $t['differs'], 'pending' => $t['pending']];
  $st['cycle'] = 0;
  return $st;
}

/* rsync --stats (with --no-human-readable): regular files and their bytes on the array side. */
function costrel_verify_stats(array $lines): array {
  $files = 0; $bytes = 0;
  foreach ($lines as $l) {
    if (preg_match('/^Number of files: \d+ \(reg: (\d+)/', $l, $m)) $files = (int)$m[1];
    elseif (preg_match('/^Number of files: (\d+)$/', $l, $m)) $files = (int)$m[1];
    elseif (preg_match('/^Total file size: (\d+) bytes/', $l, $m)) $bytes = (int)$m[1];
  }
  return [$files, $bytes];
}

/* Pure. One unit's rsync output. $stat(side 'array'|'cold', path): [size, mtime] or null. */
function costrel_verify_eval(array $lines, callable $stat): array {
  [$files, $bytes] = costrel_verify_stats($lines);
  $r = ['status' => 'ok', 'files' => $files, 'bytes' => $bytes, 'pending' => 0, 'differs_n' => 0, 'differs' => []];
  foreach ($lines as $line) {
    $x = costrel_brake_parse((string)$line);
    if (!$x || $x['op'] === 'other' || $x['op'] === 'attr' || str_ends_with($x['path'], '/')) continue;
    if ($x['op'] !== 'chg') { $r['pending']++; continue; }                 // new or deleted on the array
    $a = $stat('array', $x['path']); $c = $stat('cold', $x['path']);
    if (!$a || !$c || $a[0] !== $c[0] || $a[1] !== $c[1]) { $r['pending']++; continue; }   // changed
    $r['differs_n']++;
    if (count($r['differs']) < COSTREL_VERIFY_LIST_MAX) {
      $d = ['path' => $x['path'], 'array' => ['size' => $a[0], 'mtime' => $a[1]], 'cold' => ['size' => $c[0], 'mtime' => $c[1]]];
      if (!costrel_utf8($x['path'])) $d['b64'] = base64_encode($x['path']);
      $r['differs'][] = $d;
    }
  }
  if ($r['differs_n'] > 0) $r['status'] = 'differs';
  return $r;
}

/* ---- the steps, called by lib/verify.sh through cli.php ---- */

function costrel_verify_context(string $disk): array {
  $m = costrel_model();
  if (($m['disks'][$disk]['state'] ?? '') !== 'active') return [null, ["disk $disk is not an active cold disk"]];
  $sid = (string)$m['disks'][$disk]['source'];
  $a = costrel_assign_load()['sources'][$sid] ?? ['units' => [], 'split' => []];
  $share = (string)$m['sources'][$sid]['share']; $depth = (int)$m['sources'][$sid]['depth'];
  $split = array_fill_keys($a['split'], true);
  $slots = costrel_inv_unit_slots($share, $depth, $split, costrel_excl_of($m['sources'][$sid]));
  return [['model' => $m, 'source' => $sid, 'label' => (string)$m['disks'][$disk]['label'], 'share' => $share,
           'depth' => $depth, 'split' => $split, 'units' => costrel_verify_units($disk, $a['units'], $slots)], []];
}

/* verify-prepare: opens or continues the cycle, writes items.json. */
function costrel_verify_prepare(string $disk, string $mnt, bool $restart, ?int $now = null): array {
  $now = $now ?? time();
  [$ctx, $e] = costrel_verify_context($disk);
  if ($e) return [null, $e];
  $st = costrel_verify_load($disk);
  $resumed = !$restart && $st['cycle'] > 0;
  [$st, $todo] = costrel_verify_todo($st, $ctx['units'], $restart, $now);
  $dir = costrel_verify_dir($disk);
  try {
    foreach (glob("$dir/*.out") ?: [] as $f) @unlink($f);
    foreach (glob("$dir/res/*") ?: [] as $f) @unlink($f);
    $res = "$dir/res";
    if (!is_dir($res) && !@mkdir($res, 0755, true)) throw new RuntimeException("cannot create $res");
    costrel_write_if_changed("$dir/items.json", costrel_json(['disk' => $disk, 'mnt' => $mnt, 'share' => $ctx['share'], 'items' => $todo]));
    // files the disk holds for another disk (run.php, held) are no pending deletion
    foreach (glob("$dir/hold/*") ?: [] as $f) @unlink($f);
    foreach (costrel_run_protect($todo, array_keys(costrel_held_load($disk)), $ctx['depth'], $ctx['split']) as $i => $rels) {
      costrel_write_if_changed("$dir/hold/$i", costrel_run_protect_rules($rels));
    }
    costrel_excl_write("$dir/excl", $todo, costrel_excl_of($ctx['model']['sources'][$ctx['source']]));
    costrel_verify_save($disk, $st, false, $now);
  } catch (Throwable $t) {
    return [null, [$t->getMessage()]];
  }
  return [['disk' => $disk, 'label' => $ctx['label'], 'cycle' => $st['cycle'], 'resumed' => $resumed,
           'units' => count($ctx['units']), 'todo' => count($todo)], []];
}

function costrel_verify_items_load(string $disk): ?array {
  $j = json_decode((string)@file_get_contents(costrel_verify_dir($disk) . '/items.json'), true);
  return is_array($j) ? $j : null;
}

/* verify-items: NUL records index, mode, source, target (like run-items copy). */
function costrel_verify_items(array $p): string {
  return costrel_run_items(['mnt' => $p['mnt'], 'share' => $p['share'], 'copy' => $p['items']], 'copy');
}

/* verify-unit: records the result of item $i (ok: evaluate <i>.out; vanished; error). Returns
   the unit's result and log lines (names escaped: one line each). */
function costrel_verify_unit(string $disk, int $i, string $result, ?int $now = null): array {
  $now = $now ?? time();
  $p = costrel_verify_items_load($disk);
  $it = $p['items'][$i] ?? null;
  if (!$it || !in_array($result, ['ok', 'vanished', 'error'], true)) return [null, ['no such item, or a bad result']];
  $dir = costrel_verify_dir($disk);
  $rel = $it['dir'] === '' ? '' : '/' . $it['dir'];
  $roots = ['array' => "/mnt/user/$p[share]$rel", 'cold' => "$p[mnt]/$p[share]$rel"];
  if ($result === 'ok') {
    $t = @file_get_contents("$dir/$i.out");
    if ($t === false) return [null, ["no output of item $i"]];
    $stat = static function (string $side, string $path) use ($roots): ?array {
      $s = @stat($roots[$side] . '/' . $path);
      return $s === false ? null : [(int)$s['size'], (int)$s['mtime']];
    };
    $r = costrel_verify_eval(explode("\n", $t), $stat);
  } else {
    $r = ['status' => $result, 'files' => 0, 'bytes' => 0, 'pending' => 0, 'differs_n' => 0, 'differs' => []];
  }
  $st = costrel_verify_load($disk);
  $r = ['at' => $now, 'cycle' => $st['cycle']] + $r;
  $st['units'][$it['unit']] = $r;
  try {
    costrel_verify_save($disk, $st, false, $now);
    costrel_write_if_changed("$dir/res/$i", $r['status'] . "\n");
  } catch (Throwable $t) {
    return [null, [$t->getMessage()]];
  }
  $log = [];
  $name = costrel_unit_log($it['unit']);
  foreach ($r['differs'] as $d) {
    $log[] = 'DIFFERS: ' . costrel_tsv_esc(($it['dir'] === '' ? '' : $it['dir'] . '/') . $d['path'])
           . " - array {$d['array']['size']} bytes " . date('Y-m-d H:i:s', $d['array']['mtime'])
           . ", cold {$d['cold']['size']} bytes " . date('Y-m-d H:i:s', $d['cold']['mtime']);
  }
  if ($r['differs_n'] > count($r['differs'])) $log[] = 'DIFFERS: ' . ($r['differs_n'] - count($r['differs'])) . " more in $name";
  if ($result === 'vanished') $log[] = "unit vanished from the array since the inventory, not verified: $name";
  return [['unit' => $it['unit'], 'status' => $r['status'], 'differs' => $r['differs_n'], 'pending' => $r['pending'], 'log' => $log], []];
}

/* verify-finish: closes the cycle when complete, writes the state to the flash, notes a complete
   cycle in the model (last_verify). Status: interrupted (disk lost) | error | differs | stopped | ok. */
function costrel_verify_finish(string $disk, bool $stopped, bool $lost, ?int $now = null): array {
  $now = $now ?? time();
  [$ctx, $e] = costrel_verify_context($disk);
  if ($e) return [null, $e];
  $p = costrel_verify_items_load($disk);
  $res = [];
  foreach (array_keys($p['items'] ?? []) as $i) { $v = trim((string)@file_get_contents(costrel_verify_dir($disk) . "/res/$i")); if ($v !== '') $res[] = $v; }
  $st = costrel_verify_load($disk);
  $tot = costrel_verify_totals($st, $ctx['units']);
  $open = $st['cycle'] > 0;
  $st = costrel_verify_close($st, $ctx['units'], $now);
  $complete = $open && $st['cycle'] === 0;
  $errors = [];
  try { costrel_verify_save($disk, $st, true, $now); } catch (Throwable $t) { $errors[] = $t->getMessage(); }
  $status = $lost ? 'interrupted' : (in_array('error', $res, true) ? 'error' : ($tot['differs'] > 0 ? 'differs' : ($stopped ? 'stopped' : ($complete ? 'ok' : 'stopped'))));
  if ($complete) {
    $c = $st['complete'];
    if ($e = costrel_model_update(static function (array $mm) use ($disk, $c) {
      if (isset($mm['disks'][$disk])) $mm['disks'][$disk]['last_verify'] = ['time' => $c['finished'], 'started' => $c['started'], 'status' => $c['differs'] > 0 ? 'differs' : 'ok',
                                                                            'units' => $c['units'], 'files' => $c['files'], 'bytes' => $c['bytes'], 'differs' => $c['differs']];
      return $mm;
    })) $errors[] = "model: {$e[0]}";
  }
  return [['disk' => $disk, 'label' => $ctx['label'], 'status' => $status, 'complete' => $complete, 'checked' => count($res),
           'units' => $tot['units'], 'done' => $tot['done'], 'files' => $tot['files'], 'bytes' => $tot['bytes'],
           'differs' => $tot['differs'], 'pending' => $tot['pending'], 'errors' => $errors], []];
}

/* verify-show: the state for people and the GUI: the open cycle or the last complete one, and
   every unit with differences. */
function costrel_verify_show(string $disk): array {
  [$ctx, $e] = costrel_verify_context($disk);
  if ($e) return [null, $e];
  $st = costrel_verify_load($disk);
  $diff = [];
  foreach ($ctx['units'] as $x) {
    $r = $st['units'][$x['unit']] ?? null;
    if ($r && ($r['status'] ?? '') === 'differs') $diff[] = ['unit' => $x['unit'], 'at' => (int)$r['at'], 'differs_n' => (int)$r['differs_n'], 'differs' => $r['differs']];
  }
  return [['disk' => $disk, 'label' => $ctx['label'], 'cycle' => $st['cycle'], 'progress' => costrel_verify_totals($st, $ctx['units']),
           'complete' => $st['complete'], 'differs' => $diff], []];
}
