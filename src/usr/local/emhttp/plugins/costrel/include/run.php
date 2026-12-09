<?php
/* costrel - backup run of one cold disk: what to copy, delete and keep, the brake, and what the
   run leaves behind. costrel-run (scripts/lib/run.sh) does the I/O; every decision is here.

   Per unit of the disk (docs/KONZEPT.md, Backup-Lauf and Löschregeln):
     copy    disk = this, present on the array: rsync --delete inside the unit (a file deleted in
             the unit is deleted here too and counts for the brake)
     delete  - a unit that moved to another disk whose new copy is complete (ready): the old copy
               goes, not counted for the brake
             - a unit that vanished from the array RUN_GONE_GRACE_DAYS ago (0 = at once), on this
               disk as its disk or as the disk it was moving away from
     keep    a vanished unit within the grace period; a unit moving away whose new copy is not
             complete yet
     unknown files on the disk no unit of this disk explains: reported, never deleted
     rename  before the dry runs (costrel_run_renames): files the journal saw renamed or moved since
             the disk's last run, and the copies of renamed units (assignment: renamed), are
             moved on the disk to their new name instead of being copied again - only into a unit
             this disk holds, never over something that is there. A braked run undoes them.
   The brake: lost = deleted files + files a run would overwrite (an overwrite destroys the cold
   version just as a deletion does), counted over the units that already have files on the disk
   and are not moving onto it, against everything on the disk. More than BRAKE_FILES_PCT of the
   files or BRAKE_BYTES_PCT of the data: the disk is not written at all. A disk without files (its
   first run) is never braked. "Release once" (costrel-run release) lets one braked run pass.
   A deletion the journal explains as a move inside the share (to a unit of another disk, or onto a
   name that is there already) is a recognised move and does not count.
     held    a file that moved into a unit of another disk (or of none yet) stays here, protected
             from --delete (rsync rule "P"), until that disk has it: its cold inventory has the
             file as it is here, or it had a complete run since the file is held. Then the copy
             here goes as a recognised move. Gone from the array meanwhile: an ordinary deletion.
             A unit holding such a file is not deleted as a whole either. The list stays on the
             flash (cold.php, held), so it outlives the journal's window of moves.

   Fast run (KONZEPT, Schnelllauf beim Einstecken): with the journal complete for the disk (the
   watcher alive, its "since" not after the disk's last complete run) only the units something
   happened in are compared - what the journal saw since that run, units new on the disk or moving
   onto it, the targets of renames, units with a rename mark, units a held file leaves. The others
   are unchanged since that run, so their array disks stay asleep. A unit assigned to the disk
   after that run is compared too (its first copy may have been cut short). A full run compares every unit:
   the first run, an incomplete journal, every RUN_FULL_EVERY-th run, and on request (--full).

   Files of a run in RAM, /var/local/costrel/run/<disk id>/:
     plan.json   run-prepare: items to copy and delete, units kept, unknown files, totals
     rename.list0  run-prepare: renames, NUL-separated pairs of paths below the share (from, to)
     exempt0     run-prepare: paths below the share whose deletion is a recognised move (NUL list)
     held0       run-prepare: the held files after this run's decision (cold.php format); run-finish
                 keeps those still on the disk on the flash
     hold/<i>    run-prepare: rsync rules protecting the held files of copy item i (NUL-separated)
     ren.done    lib/run.sh: the renames made (absolute pairs), for the undo of a braked run
     ren.ok      lib/run.sh: the renames are done and stay (the marks in the assignment go)
     ren.fail    lib/run.sh: some rename failed (the run ends with a warning, marks stay)
     dry/<i>.out rsync --dry-run --itemize-changes --out-format='%i %l %n' of copy item i
     dry/<i>.rc  its exit status
     brake.json  run-brake: verdict, per-item space need
     copy/<i>    result of copy item i: ok | warn | error | nospace | vanished | skipped
     del/<j>     result of delete item j: ok | error
     contents.txt  COSTREL-INHALT.txt for the disk (run-finish) */
declare(strict_types=1);
require_once __DIR__ . '/base.php';
require_once __DIR__ . '/model.php';
require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/assign.php';
require_once __DIR__ . '/cold.php';

const COSTREL_RUN_PARTIAL = '.costrel-partial';   // rsync --partial-dir, relative: inside each folder

function costrel_run_dir(string $disk): string { return COSTREL_VAR . "/run/$disk"; }

/* Bytes a run leaves free on a cold disk: the hard limit (KONZEPT: "Harte Grenze 98 % Belegung,
   darüber schreibt Costrel nicht"), the same ASSIGN_HARD_PCT the assignment keeps, of the space a
   fresh file system had (capacity). */
function costrel_run_reserve(int $capacity, array $cfg): int {
  return (int)ceil($capacity * (100 - (float)$cfg['ASSIGN_HARD_PCT']) / 100);
}
function costrel_run_release_flag(string $disk): string { return COSTREL_VAR . "/run/release-$disk"; }

/* The folder of a unit below the share: "A/B" -> "A/B", loose files "A/" -> "A", "/" -> "". */
function costrel_run_unit_dir(string $unit): string { return $unit === '/' ? '' : rtrim($unit, '/'); }
function costrel_run_unit_mode(string $unit): string { return substr($unit, -1) === '/' ? 'loose' : 'dir'; }

/* A unit that may become a path: valid UTF-8 (it travels through JSON), no empty, "." or ".."
   segment, no NUL. */
function costrel_run_safe_unit(string $unit): bool {
  if ($unit === '/') return true;
  $d = costrel_run_unit_dir($unit);
  if ($d === '' || str_contains($d, "\0") || !costrel_utf8($d)) return false;
  foreach (explode('/', $d) as $seg) if ($seg === '' || $seg === '.' || $seg === '..') return false;
  return true;
}

/* A path for an rsync filter rule: matched literally when it has no wildcard, else with *, ?, [
   and the backslash escaped (Shive, rdx_rule_escape). Read with --from0, so any byte but NUL. */
function costrel_rsync_rule_escape(string $path): string {
  return strpbrk($path, '*?[') === false ? $path : addcslashes($path, '\\*?[');
}

/* rsync escapes every unprintable byte (and a backslash before '#') as \#ooo in its output. */
function costrel_rsync_unesc(string $s): string {
  return (string)preg_replace_callback('/\\\\#([0-7]{3})/', static fn($m) => chr(octdec($m[1]) & 0xff), $s);
}

/* One line of --itemize-changes --out-format='%i %l %n'. null = nothing that counts. */
function costrel_brake_parse(string $line): ?array {
  $line = rtrim($line, "\r\n");
  if ($line === '') return null;
  if (str_starts_with($line, '*deleting')) {
    if (!preg_match('/^\*deleting\s+(\d+) (.*)$/s', $line, $m)) return null;
    return ['op' => 'del', 'size' => (int)$m[1], 'path' => costrel_rsync_unesc($m[2])];
  }
  if (!preg_match('/^([<>ch.*][fdLDS][^ ]{9}) (\d+) (.*)$/s', $line, $m)) return null;
  $i = $m[1]; $path = costrel_rsync_unesc($m[3]);
  if ($i[1] !== 'f') return ['op' => 'other', 'size' => 0, 'path' => $path];
  if ($i[0] !== '>' && $i[0] !== '<') return ['op' => 'attr', 'size' => (int)$m[2], 'path' => $path];
  if (substr($i, 2) === '+++++++++') return ['op' => 'new', 'size' => (int)$m[2], 'path' => $path];
  return ['op' => 'chg', 'size' => (int)$m[2], 'path' => $path];
}

/* Pure. The renames of a run (see the header). $paths: the files on the disk, below the share;
   $moves: the journal's moves of the share since the disk's last run (costrel_journal_moves).
   A file goes where the moves took it, then from a unit's old name on this disk to its new one
   (entries' renamed[disk]). $held: path => where it went, for the files this disk holds (see the
   header). Returns [ops: [[from, to]], exempt: [path => true], the paths after the renames (same
   order as $paths), away: [path => path on the array] for files now in a unit of another disk or
   of none]. */
function costrel_run_renames(string $disk, int $depth, array $split, array $entries, array $paths, array $moves, array $held = []): array {
  $map = [];   // old unit name on this disk => new unit
  foreach ($entries as $u => $e) {
    foreach ($e['renamed'] ?? [] as $d => $o) {
      if ((string)$d === $disk && (string)$o !== (string)$u) $map[(string)$o] = (string)$u;
    }
  }
  $have = [];
  foreach ($paths as $p) $have[(string)$p] = true;
  $ops = []; $exempt = []; $after = []; $taken = []; $away = [];
  foreach ($paths as $p) {
    $p = (string)$p;
    $q = isset($held[$p]) ? (string)$held[$p] : $p;
    $q = $moves ? costrel_journal_forward($moves, $q) : $q;
    if ($q !== null && $map) {
      $u = costrel_unit_of($q, $depth, $split);
      if (isset($map[$u]) && ($r = costrel_assign_rebase($q, $u, $map[$u])) !== '') $q = $r;
    }
    if ($q === null || $q === $p) { $after[] = $p; continue; }    // left the share: a deletion
    $tu = costrel_unit_of($q, $depth, $split);
    $te = $entries[$tu] ?? null;
    $mine = $te !== null && ((string)$te['disk'] === $disk || (string)$te['from'] === $disk);
    if ($mine && !isset($have[$q]) && !isset($taken[$q]) && costrel_run_safe_unit($tu)) {
      $ops[] = [$p, $q]; $taken[$q] = true; $after[] = $q;
    } elseif ($mine) {
      $exempt[$p] = true; $after[] = $p;      // copied where it is now; its deletion here is a move
    } else {
      $away[$p] = $q; $after[] = $p;          // another disk's (or no disk's yet): held until it has it
    }
  }
  return [$ops, $exempt, $after, $away];
}

/* Pure. Which copy item protects which held file: item index => [path relative to the item's
   folder, ...]. $items: run or verify items (unit, dir); $paths: held paths below the share. */
function costrel_run_protect(array $items, array $paths, int $depth, array $split): array {
  $ix = [];
  foreach ($items as $i => $it) $ix[(string)$it['unit']] = $i;
  $o = [];
  foreach ($paths as $path) {
    $path = (string)$path;
    $i = $ix[costrel_unit_of($path, $depth, $split)] ?? null;
    if ($i === null) continue;
    $pre = $items[$i]['dir'] === '' ? '' : $items[$i]['dir'] . '/';
    $o[$i][] = substr($path, strlen($pre));
  }
  return $o;
}

/* The rsync rules (--from0 merge file) that protect these paths of an item from --delete. */
function costrel_run_protect_rules(array $rels): string {
  return implode('', array_map(static fn($r) => 'P /' . costrel_rsync_rule_escape((string)$r) . "\0", $rels));
}

/* The exclusion rules of each copy item: <dir>/<i> (rsync --from0 merge file, see exclude.php);
   items without rules get none. Run and verify. */
function costrel_excl_write(string $dir, array $items, array $excl): void {
  foreach (glob("$dir/*") ?: [] as $x) @unlink($x);
  foreach ($items as $i => $it) {
    $r = costrel_excl_rules($excl, (string)$it['unit']);
    if ($r !== '') costrel_write_if_changed("$dir/$i", $r);
  }
}

/* Pure. Fast or full (see the header)? $lr: the disk's last_run; $j: the journal; $alive: the
   watcher runs; $exclAt: when the source's exclusions last changed (they change what is backed up
   without the journal seeing it). Returns ['mode' => 'fast'|'full', 'why' => text]. */
function costrel_run_mode(array $lr, array $j, bool $alive, array $cfg, bool $full, int $exclAt = 0): array {
  $synced = (int)($lr['synced'] ?? 0);
  if ($full) return ['mode' => 'full', 'why' => 'requested'];
  if ($synced === 0) return ['mode' => 'full', 'why' => 'no complete run yet'];
  if ($exclAt >= $synced) return ['mode' => 'full', 'why' => 'the exclusions changed since the last complete run'];
  if (!$alive || (int)$j['since'] === 0 || (int)$j['since'] > $synced) return ['mode' => 'full', 'why' => 'the journal is not complete since the last complete run'];
  $every = (int)$cfg['RUN_FULL_EVERY'];
  if ((int)($lr['fast_runs'] ?? 0) >= $every - 1) return ['mode' => 'full', 'why' => "one run in $every compares every unit"];
  $since = date('Y-m-d H:i', $synced);
  return ['mode' => 'fast', 'why' => "the journal is complete since $since"];
}

/* Pure. The plan of a run of disk $disk.
   $entries: the source's assignment entries; $scan: rows of the disk's share (costrel_inv_ingest);
   $split: the source's split units (unit => true); $moves: the journal's moves since the disk's
   last run (renames, see costrel_run_renames); $held: the disk's held files (path => [path on the
   array, since]); $fate(path on the array, its unit's entry, since, size, mtime): 'there' (its new
   disk has it), 'gone' (not on the array any more) or 'wait' - without it every one waits.
   $touched: null = a full run; else the units the journal saw changes in (a fast run, see the
   header: the units it compares besides these are added here).
   $slots: unit => its array disks (costrel_inv_unit_slots): the copies go disk by disk
   (costrel_order_by_slot, 'order' the groups); without it in name order. */
function costrel_run_plan(string $disk, array $m, array $entries, array $split, array $scan, array $cfg, int $now, array $moves = [],
                          array $held = [], ?callable $fate = null, ?array $touched = null, array $slots = []): array {
  $d = $m['disks'][$disk];
  $src = $m['sources'][$d['source']];
  $share = (string)$src['share']; $depth = (int)$src['depth'];
  $grace = (int)$cfg['RUN_GONE_GRACE_DAYS'] * 86400;
  $scan = array_values($scan);
  [$ops, $exempt, $renamed, $away] = costrel_run_renames($disk, $depth, $split, $entries, array_map(static fn($r) => (string)$r[1], $scan), $moves,
                                                         array_map(static fn($x) => (string)$x[0], $held));
  // files that left for a unit of another disk: held here until that disk has them
  $stat = [];
  foreach ($scan as $r) $stat[(string)$r[1]] = [(int)$r[2], (int)$r[3]];
  $keepHeld = []; $heldNow = [];
  foreach ($away as $path => $to) {
    $path = (string)$path;
    $since = (int)($held[$path][1] ?? $now);
    $f = $fate ? $fate((string)$to, $entries[costrel_unit_of((string)$to, $depth, $split)] ?? null, $since, ...$stat[$path]) : 'wait';
    if ($f === 'gone') continue;                         // not on the array any more: a deletion like any other
    $heldNow[$path] = [(string)$to, $since];
    if ($f === 'there') $exempt[$path] = true;           // its new disk has it: deleting it here is a move
    else $keepHeld[$path] = true;
  }
  // what is on the disk, per unit (after the renames)
  $on = []; $tot = ['files' => 0, 'bytes' => 0];
  foreach ($scan as $k => [$sh, $path, $size]) {
    $u = costrel_unit_of($renamed[$k], $depth, $split);
    $on[$u] = $on[$u] ?? ['files' => 0, 'bytes' => 0];
    $on[$u]['files']++; $on[$u]['bytes'] += $size;
    $tot['files']++; $tot['bytes'] += $size;
  }
  $p = ['disk' => $disk, 'label' => $d['label'], 'source' => (string)$d['source'], 'share' => $share, 'created' => $now,
        'totals' => $tot, 'copy' => [], 'delete' => [], 'keep' => [], 'unknown' => [], 'unsafe' => [],
        'rename' => $ops, 'exempt' => $exempt, 'marks' => [], 'held' => $heldNow, 'protect' => [], 'hold' => count($keepHeld),
        'mode' => $touched === null ? 'full' : 'fast', 'skipped' => 0];
  // a fast run compares the touched units, the targets of renames and the units a held file leaves
  if ($touched !== null) {
    foreach ($ops as [, $to]) $touched[costrel_unit_of((string)$to, $depth, $split)] = true;
    foreach (array_keys($exempt) as $x) $touched[costrel_unit_of((string)$x, $depth, $split)] = true;
  }
  $holdIn = [];   // unit => [path, ...] of the files held in it
  foreach (array_keys($keepHeld) as $path) $holdIn[costrel_unit_of((string)$path, $depth, $split)][] = (string)$path;
  // the old names this run takes care of: only these marks go when its renames are done
  foreach ($entries as $u => $e) if (isset($e['renamed'][$disk])) $p['marks'][(string)$u] = (string)$e['renamed'][$disk];
  $explained = [];
  uksort($entries, 'costrel_unit_cmp');
  foreach ($entries as $u => $e) {
    $u = (string)$u;
    if ($e['disk'] !== $disk && $e['from'] !== $disk) continue;
    $explained[$u] = true;
    if (!costrel_run_safe_unit($u)) { $p['unsafe'][] = $u; continue; }
    $item = ['unit' => $u, 'mode' => costrel_run_unit_mode($u), 'dir' => costrel_run_unit_dir($u)];
    if ($e['gone']) {
      if ($grace === 0 || $now - $e['gone'] >= $grace) $p['delete'][] = $item + ['why' => 'gone'];
      else $p['keep'][] = $item + ['why' => 'gone', 'gone' => $e['gone'], 'until' => $e['gone'] + $grace];
    } elseif ($e['disk'] === $disk) {
      $first = !isset($on[$u]);
      if ($touched !== null && !$first && $e['from'] === '' && !isset($e['renamed'][$disk]) && !isset($touched[$u])
          && (int)$e['since'] <= (int)($d['last_run']['synced'] ?? 0)) {
        $p['skipped']++;                                 // unchanged since the last complete run
        continue;
      }
      $p['copy'][] = $item + ['first' => $first, 'incoming' => $e['from'] !== '', 'exempt' => $first || $e['from'] !== '', 'size' => (int)($e['size'] ?? 0)];
    } elseif ($e['ready'] > 0) {
      $p['delete'][] = $item + ['why' => 'moved', 'to' => (string)$e['disk']];
    } else {
      $p['keep'][] = $item + ['why' => 'moving', 'to' => (string)$e['disk']];
    }
  }
  [$p['copy'], $p['order']] = costrel_order_by_slot($p['copy'], $slots);   // before the indexes count
  $p['protect'] = costrel_run_protect($p['copy'], array_keys($keepHeld), $depth, $split);
  // a unit that holds a file for another disk is not deleted as a whole either
  foreach ($p['delete'] as $j => $item) {
    if (!isset($holdIn[$item['unit']])) continue;
    $p['keep'][] = ['unit' => $item['unit'], 'mode' => $item['mode'], 'dir' => $item['dir'], 'why' => 'held', 'files' => count($holdIn[$item['unit']])];
    unset($p['delete'][$j]);
  }
  $p['delete'] = array_values($p['delete']);
  foreach ($on as $u => $x) if (!isset($explained[(string)$u])) $p['unknown'][] = ['unit' => (string)$u] + $x;
  usort($p['unknown'], static fn($a, $b) => costrel_unit_cmp($a['unit'], $b['unit']));
  return $p;
}

/* Pure. The brake over the dry runs. $dry: copy index => output lines; $oldSize(i, path): size
   of the file on the cold disk now; $exempt: paths below the share whose deletion is a recognised
   move. Returns the verdict and per item the space it needs at its peak: what grows (new files,
   changed files that get bigger) plus the biggest changed file (rsync builds it next to the old
   one and renames it over), minus what is deleted (the run deletes first, --delete-before).
   'idle': items whose dry run found nothing to do - the run does not touch them; 'data': items
   that transfer file data (new or changed files) - only they need the partial dir; 'xfer': the
   bytes each item sends (new and changed files), 'xfer_bytes' their sum (the run's progress). */
function costrel_run_brake_eval(array $plan, array $dry, callable $oldSize, array $cfg, bool $release, array $exempt = []): array {
  $r = ['verdict' => 'ok', 'first_run' => $plan['totals']['files'] === 0, 'lost_files' => 0, 'lost_bytes' => 0,
        'deleted_files' => 0, 'changed_files' => 0, 'moved_files' => 0, 'new_files' => 0, 'new_bytes' => 0, 'files_pct' => 0.0, 'bytes_pct' => 0.0,
        'reasons' => [], 'top' => [], 'need' => [], 'idle' => [], 'data' => [], 'xfer' => [], 'xfer_bytes' => 0];
  $top = [];
  foreach ($plan['copy'] as $i => $item) {
    $grow = 0; $freed = 0; $temp = 0; $any = false;
    foreach ($dry[$i] ?? [] as $line) {
      $x = costrel_brake_parse((string)$line);
      if ($x) $any = true;
      if ($x && ($x['op'] === 'new' || $x['op'] === 'chg')) {
        $r['data'][$i] = true;
        $r['xfer'][$i] = ($r['xfer'][$i] ?? 0) + $x['size']; $r['xfer_bytes'] += $x['size'];
      }
      if (!$x || $x['op'] === 'other' || $x['op'] === 'attr' || str_ends_with($x['path'], '/')) continue;
      if ($x['op'] === 'new') { $r['new_files']++; $r['new_bytes'] += $x['size']; $grow += $x['size']; continue; }
      $old = (int)$oldSize($i, $x['path']);
      if ($x['op'] === 'chg') { $grow += max(0, $x['size'] - $old); $temp = max($temp, $x['size']); }
      else $freed += $old;
      if ($item['exempt']) continue;
      $dir = (string)($item['dir'] ?? '');
      if ($x['op'] === 'del' && isset($exempt[($dir === '' ? '' : "$dir/") . $x['path']])) { $r['moved_files']++; continue; }
      $r[$x['op'] === 'del' ? 'deleted_files' : 'changed_files']++;
      $r['lost_files']++; $r['lost_bytes'] += $old;
      $top[$item['unit']] = ($top[$item['unit']] ?? 0) + 1;
    }
    $r['need'][$i] = $grow + $temp - $freed;
    if (!$any && isset($dry[$i])) $r['idle'][$i] = true;
  }
  arsort($top);
  foreach (array_slice($top, 0, 10, true) as $u => $n) $r['top'][] = ['unit' => (string)$u, 'files' => $n];
  $t = $plan['totals'];
  $r['files_pct'] = $t['files'] > 0 ? round($r['lost_files'] * 100 / $t['files'], 2) : 0.0;
  $r['bytes_pct'] = $t['bytes'] > 0 ? round($r['lost_bytes'] * 100 / $t['bytes'], 2) : 0.0;
  if (!$r['first_run']) {
    if ($r['files_pct'] > (float)$cfg['BRAKE_FILES_PCT']) $r['reasons'][] = "{$r['lost_files']} files would be deleted or overwritten ({$r['files_pct']} % of the files, limit {$cfg['BRAKE_FILES_PCT']} %)";
    if ($r['bytes_pct'] > (float)$cfg['BRAKE_BYTES_PCT']) $r['reasons'][] = "{$r['lost_bytes']} bytes would be deleted or overwritten ({$r['bytes_pct']} % of the data, limit {$cfg['BRAKE_BYTES_PCT']} %)";
  }
  if ($r['reasons']) $r['verdict'] = $release ? 'released' : 'stop';
  return $r;
}

/* Pure. What the run changes in the assignment: a complete copy on the new disk of a move makes
   it ready; a deleted old copy ends the move; a deleted vanished unit leaves this disk (and the
   table, once no copy is left); renames done ($renamed) end the old names on this disk that the
   plan knew (a mark set meanwhile stays). Only entries that still look as planned are touched. */
function costrel_run_commit(array $entries, array $plan, array $copy, array $del, int $now, bool $renamed = false): array {
  $disk = $plan['disk'];
  if ($renamed) {
    foreach ($plan['marks'] ?? [] as $u => $old) {
      $u = (string)$u;
      if ((string)($entries[$u]['renamed'][$disk] ?? '') !== (string)$old) continue;
      unset($entries[$u]['renamed'][$disk]);
      if (!$entries[$u]['renamed']) unset($entries[$u]['renamed']);
    }
  }
  foreach ($plan['copy'] as $i => $item) {
    $e = $entries[$item['unit']] ?? null;
    if (!$e || !in_array($copy[$i] ?? '', ['ok', 'warn'], true)) continue;
    if ($e['disk'] === $disk && $e['from'] !== '' && !$e['gone'] && !$e['ready']) $entries[$item['unit']]['ready'] = $now;
  }
  foreach ($plan['delete'] as $j => $item) {
    $u = $item['unit'];
    $e = $entries[$u] ?? null;
    if (!$e || ($del[$j] ?? '') !== 'ok') continue;
    if ($item['why'] === 'moved') {
      if ($e['from'] === $disk && $e['disk'] !== $disk) { $e['from'] = ''; $e['ready'] = 0; }
    } else {
      if ($e['disk'] === $disk) $e['disk'] = null;
      if ($e['from'] === $disk) { $e['from'] = ''; $e['ready'] = 0; }
    }
    unset($e['renamed'][$disk]);                     // no copy left on this disk
    if (isset($e['renamed']) && !$e['renamed']) unset($e['renamed']);
    if ($e['gone'] && $e['disk'] === null && $e['from'] === '') unset($entries[$u]);
    else $entries[$u] = $e;
  }
  return $entries;
}

/* Outcome of a run from its results. */
function costrel_run_status(array $plan, ?array $brake, array $copy, array $del, bool $stopped, bool $lost): string {
  if ($lost) return 'interrupted';
  if ($brake && $brake['verdict'] === 'stop') return 'brake';
  $c = array_count_values(array_merge(array_values($copy), array_values($del)));
  if (($c['error'] ?? 0) > 0) return 'error';
  if ($stopped) return 'stopped';
  if (($c['nospace'] ?? 0) > 0) return 'nospace';
  if (($c['warn'] ?? 0) + ($c['vanished'] ?? 0) > 0 || $plan['unknown'] || $plan['unsafe'] || ($brake && $brake['verdict'] === 'released')) return 'warning';
  return 'ok';
}

/* For people, German (COSTREL-INHALT.txt): "1,50 GB". */
function costrel_run_human(int $b): string {
  foreach (['TB' => 1e12, 'GB' => 1e9, 'MB' => 1e6, 'kB' => 1e3] as $u => $f) if ($b >= $f) return number_format($b / $f, 2, ',', '.') . " $u";
  return "$b B";
}

function costrel_run_unit_label(string $u): string {
  $u = costrel_tsv_esc($u);   // a newline in a name stays one line
  if ($u === '/') return '(Dateien im Share-Ordner)';
  return substr($u, -1) === '/' ? $u . '(Dateien)' : $u;
}

/* The same two for logs and messages, English: "1.5 GB" (a translated message writes the decimal
   comma: costrel_fill), "Filme/(files)". */
function costrel_size_log(int $b): string { return implode(' ', costrel_size_parts($b)); }
/* [number, unit]: a message that is translated names them apart ("%d %s"), so German gets "1,5 GB" */
function costrel_size_parts(int $b): array {
  foreach (['TB' => 1e12, 'GB' => 1e9, 'MB' => 1e6, 'kB' => 1e3] as $u => $f) if ($b >= $f) return [(string)(round($b / $f * 100) / 100), $u];
  return [(string)$b, 'B'];
}
function costrel_unit_log(string $u): string {
  $u = costrel_tsv_esc($u);
  if ($u === '/') return '(files in the share folder)';
  return substr($u, -1) === '/' ? $u . '(files)' : $u;
}

/* COSTREL-INHALT.txt: what is on the disk, for people (German, like LIESMICH.txt). */
function costrel_run_contents(array $plan, array $m, array $entries, array $split, array $scan, int $capacity, int $now): string {
  $depth = (int)$m['sources'][$plan['source']]['depth'];
  $on = []; $bytes = 0;
  foreach ($scan as [$sh, $path, $size]) {
    $u = costrel_unit_of((string)$path, $depth, $split);
    $on[$u] = $on[$u] ?? ['files' => 0, 'bytes' => 0];
    $on[$u]['files']++; $on[$u]['bytes'] += $size; $bytes += $size;
  }
  uksort($on, 'costrel_unit_cmp');
  $o = ["Costrel – Inhalt der Sicherung „{$plan['label']}“", '',
        'Stand: ' . date('d.m.Y H:i', $now) . ' (nach dem letzten Lauf)',
        "Freigabe: {$plan['share']}",
        'Belegt: ' . costrel_run_human($bytes) . ' in ' . array_sum(array_column($on, 'files')) . ' Dateien, ' . count($on) . ' Einheiten'
          . ($capacity > 0 ? ' (Sicherung: ' . costrel_run_human($capacity) . ' frei nach dem Einrichten)' : ''), ''];
  foreach ($on as $u => $x) {
    $u = (string)$u; $e = $entries[$u] ?? null; $note = '';
    if (!$e || ($e['disk'] !== $plan['disk'] && $e['from'] !== $plan['disk'])) $note = '  [keiner Einheit dieser Sicherung zugeordnet]';
    elseif ($e['gone']) $note = '  [auf dem Array gelöscht am ' . date('d.m.Y', $e['gone']) . ']';
    elseif ($e['disk'] !== $plan['disk']) $note = '  [zieht um auf ' . ($m['disks'][(string)$e['disk']]['label'] ?? '?') . ']';
    $o[] = str_pad(costrel_run_human($x['bytes']), 12, ' ', STR_PAD_LEFT) . '  ' . costrel_run_unit_label($u) . $note;
  }
  if (!$on) $o[] = 'Leer.';
  return implode("\n", $o) . "\n";
}

/* ---- the steps, called by lib/run.sh through cli.php ---- */

function costrel_run_load_plan(string $disk): ?array {
  $p = json_decode((string)@file_get_contents(costrel_run_dir($disk) . '/plan.json'), true);
  return is_array($p) ? $p : null;
}

/* The journal's moves a run of $disk replays: since the start of its last complete run, or of its
   last run that made its renames, whichever is later. */
function costrel_run_moves(array $m, string $disk, string $share, ?array $j = null): array {
  $lr = $m['disks'][$disk]['last_run'] ?? [];
  $after = max((int)($lr['synced'] ?? 0), (int)($lr['renamed_at'] ?? 0));
  if ($j === null) { costrel_watch_flush(); $j = costrel_journal_load(); }
  return costrel_journal_moves($j, $share, $after);
}

/* run-prepare: the plan from the assignment, the journal and a scan of the disk's share folder. */
function costrel_run_prepare(string $disk, string $mnt, string $scanData, ?int $now = null, bool $full = false): array {
  $now = $now ?? time();
  $m = costrel_model();
  if (($m['disks'][$disk]['state'] ?? '') !== 'active') return [null, ["disk $disk is not an active cold disk"]];
  $sid = (string)$m['disks'][$disk]['source'];
  $share = (string)$m['sources'][$sid]['share'];
  [$scan, $err] = costrel_inv_ingest($scanData, [$share => 1]);
  if ($err) return [null, ['the cold disk could not be read: ' . $err[0]]];
  $a = costrel_assign_load()['sources'][$sid] ?? ['units' => [], 'split' => []];
  // a held file's new disk has it: its cold inventory lists it as it is here, or it had a complete
  // run since the file is held (then it has the array's version)
  $cold = [];
  $fate = static function (string $to, ?array $te, int $since, int $size, int $mtime) use ($m, $disk, $share, &$cold): string {
    $abs = "/mnt/user/$share/$to";
    clearstatcache(true, $abs);
    if (!file_exists($abs) && !is_link($abs)) return 'gone';
    $d = (string)($te['disk'] ?? '');
    if ($d === '' || $d === $disk || ($m['disks'][$d]['state'] ?? '') !== 'active') return 'wait';
    if (!array_key_exists($d, $cold)) $cold[$d] = costrel_cold_index(costrel_cold_load($d) ?? ['rows' => []]);
    $c = $cold[$d]["$share\0$to"] ?? null;
    if ($c === null) return 'wait';
    if ($c[0] === $size && $c[1] === $mtime) return 'there';
    return (int)($m['disks'][$d]['last_run']['synced'] ?? 0) >= $since ? 'there' : 'wait';
  };
  $moves = costrel_run_moves($m, $disk, $share);          // flushes the journal first
  $j = costrel_journal_load();
  $lr = $m['disks'][$disk]['last_run'] ?? [];
  $excl = costrel_excl_of($m['sources'][$sid]);
  $mode = costrel_run_mode($lr, $j, costrel_watch_alive(), costrel_cfg(), $full, (int)($m['sources'][$sid]['excl_at'] ?? 0));
  $split = array_fill_keys($a['split'], true);
  $touched = $mode['mode'] === 'fast'
    ? costrel_journal_touched($j, $share, (int)$m['sources'][$sid]['depth'], $split, (int)$lr['synced'], $excl) : null;
  $p = costrel_run_plan($disk, $m, $a['units'], $split, $scan, costrel_cfg(), $now,
                        $moves, costrel_held_load($disk), $fate, $touched,
                        costrel_inv_unit_slots($share, (int)$m['sources'][$sid]['depth'], $split, $excl));
  $p['mode_why'] = $mode['why'];
  $p['mnt'] = $mnt;
  $dir = costrel_run_dir($disk);
  // names below a unit may be any bytes: the renames and the moves go to NUL lists, not to JSON
  $ren = ''; foreach ($p['rename'] as [$from, $to]) $ren .= "$from\0$to\0";
  $ex = ''; foreach (array_keys($p['exempt']) as $x) $ex .= "$x\0";
  $protect = $p['protect'];
  $held = costrel_held_serialize($p['held']);
  $p['rename'] = count($p['rename']); $p['exempt'] = count($p['exempt']); $p['held'] = count($p['held']);
  unset($p['protect']);
  try {
    costrel_write_if_changed("$dir/rename.list0", $ren);
    costrel_write_if_changed("$dir/exempt0", $ex);
    costrel_write_if_changed("$dir/held0", $held);
    foreach (glob("$dir/hold/*") ?: [] as $x) @unlink($x);
    foreach ($protect as $i => $rels) {
      costrel_write_if_changed("$dir/hold/$i", costrel_run_protect_rules($rels));
    }
    costrel_excl_write("$dir/excl", $p['copy'], $excl);
    // display: only the unknown units can have a name that is not UTF-8; items come from safe units
    costrel_write_if_changed("$dir/plan.json", costrel_json($p, true));
  } catch (Throwable $t) {
    return [null, [$t->getMessage()]];
  }
  return [$p, []];
}

/* Pure. The copy items whose dry run waits until right before their copy: the units with no
   file on this disk yet or moving onto it ('exempt': the brake never counts them). Their dry run
   would only tell what the copy needs; up front it would read their array disks at the start of
   the run and again for the copy, now each array disk wakes when its units are copied (a first
   run: once). Owner on the box, 08.12.2026: all four array disks woke for the comparison of a run
   onto an empty disk. */
function costrel_run_deferred(array $p): array {
  $o = [];
  foreach ($p['copy'] as $i => $it) if (!empty($it['exempt'])) $o[$i] = true;
  return $o;
}

/* run-items: NUL-separated records of four fields: index, mode, source, target (copy, and dry:
   the copy items compared up front) or index, mode, '', path (delete). Paths are absolute. */
function costrel_run_items(array $p, string $kind): string {
  $root = $p['mnt'] . '/' . $p['share'];
  $o = '';
  $skip = $kind === 'dry' ? costrel_run_deferred($p) : [];
  foreach ($p[$kind === 'dry' ? 'copy' : $kind] as $i => $it) {
    if (isset($skip[$i])) continue;
    $rel = $it['dir'] === '' ? '' : '/' . $it['dir'];
    $o .= $kind !== 'delete'
      ? "$i\0$it[mode]\0/mnt/user/$p[share]$rel\0$root$rel\0"
      : "$i\0$it[mode]\0\0$root$rel\0";
  }
  return $o;
}

/* run-brake: reads the dry runs, stats the cold disk for the old sizes. */
function costrel_run_brake(string $disk): array {
  $p = costrel_run_load_plan($disk);
  if (!$p) return [null, ['no run plan']];
  $dir = costrel_run_dir($disk);
  $dry = [];
  foreach ($p['copy'] as $i => $it) {
    $rc = trim((string)@file_get_contents("$dir/dry/$i.rc"));
    if ($rc !== '0' && $rc !== '24') continue;          // failed or skipped: not copied either
    $t = @file_get_contents("$dir/dry/$i.out");
    $dry[$i] = $t === false ? [] : explode("\n", $t);
  }
  $root = $p['mnt'] . '/' . $p['share'];
  $old = static function (int $i, string $path) use ($p, $root): int {
    $f = $root . ($p['copy'][$i]['dir'] === '' ? '' : '/' . $p['copy'][$i]['dir']) . '/' . $path;
    $s = @filesize($f);
    return $s === false ? 0 : $s;
  };
  $flag = costrel_run_release_flag($disk);
  $exempt = [];
  foreach (explode("\0", (string)@file_get_contents("$dir/exempt0")) as $x) if ($x !== '') $exempt[$x] = true;
  $r = costrel_run_brake_eval($p, $dry, $old, costrel_cfg(), is_file($flag), $exempt);
  if ($r['verdict'] === 'released') @unlink($flag);
  // deferred dry runs (costrel_run_deferred): until then the unit's size from the inventory
  $r['deferred'] = [];
  foreach (costrel_run_deferred($p) as $i => $_) {
    if (isset($dry[$i]) || is_file("$dir/dry/$i.rc")) continue;
    $sz = (int)($p['copy'][$i]['size'] ?? 0);
    $r['deferred'][$i] = true; $r['need'][$i] = $sz; $r['data'][$i] = true; $r['xfer'][$i] = $sz; $r['xfer_bytes'] += $sz;
    unset($r['idle'][$i]);
  }
  $r = costrel_run_brake_objects($r);
  try {
    costrel_write_if_changed("$dir/brake.json", costrel_json($r));
  } catch (Throwable $t) {
    return [null, [$t->getMessage()]];
  }
  return [$r, []];
}

function costrel_run_brake_objects(array $r): array {
  foreach (['need', 'idle', 'data', 'xfer', 'deferred'] as $k) $r[$k] = (object)($r[$k] ?? []);
  return $r;
}

/* run-dry: the dry run of a deferred item has run (dry/<i>.out): what its copy needs, whether it
   has anything to do, its bytes - into brake.json, which is returned. The item is exempt from the
   brake, so the verdict stays. */
function costrel_run_dry_item(string $disk, int $i): array {
  $p = costrel_run_load_plan($disk);
  $dir = costrel_run_dir($disk);
  $b = json_decode((string)@file_get_contents("$dir/brake.json"), true);
  if (!$p || !isset($p['copy'][$i]) || !is_array($b) || empty($b['deferred'][$i])) return [null, ['no deferred item ' . $i]];
  $t = @file_get_contents("$dir/dry/$i.out");
  $lines = $t === false ? [] : explode("\n", $t);
  $root = $p['mnt'] . '/' . $p['share'];
  $old = static function (int $j, string $path) use ($p, $root): int {
    $s = @filesize($root . ($p['copy'][$j]['dir'] === '' ? '' : '/' . $p['copy'][$j]['dir']) . '/' . $path);
    return $s === false ? 0 : $s;
  };
  $one = costrel_run_brake_eval(['copy' => [$i => $p['copy'][$i]], 'totals' => $p['totals']], [$i => $lines], $old, costrel_cfg(), false);
  foreach (['need', 'idle', 'data', 'xfer'] as $k) { $b[$k] = (array)($b[$k] ?? []); unset($b[$k][$i]); }
  $b['xfer_bytes'] = (int)$b['xfer_bytes'] - (int)($p['copy'][$i]['size'] ?? 0) + (int)($one['xfer'][$i] ?? 0);
  $b['need'][$i] = $one['need'][$i];
  if (!empty($one['idle'][$i])) $b['idle'][$i] = true;
  if (!empty($one['data'][$i])) $b['data'][$i] = true;
  if (isset($one['xfer'][$i])) $b['xfer'][$i] = $one['xfer'][$i];
  $b['deferred'] = (array)$b['deferred']; unset($b['deferred'][$i]);
  $b = costrel_run_brake_objects($b);
  try {
    costrel_write_if_changed("$dir/brake.json", costrel_json($b));
  } catch (Throwable $t) {
    return [null, [$t->getMessage()]];
  }
  return [$b, []];
}

/* run-finish: records the cold inventory (unless the disk is gone: $scanData null), commits the
   assignment, notes the run in the model and writes contents.txt. */
function costrel_run_finish(string $disk, ?string $scanData, bool $stopped, bool $lost, ?int $now = null): array {
  $now = $now ?? time();
  $p = costrel_run_load_plan($disk);
  if (!$p) return [null, ['no run plan']];
  $dir = costrel_run_dir($disk);
  $brake = json_decode((string)@file_get_contents("$dir/brake.json"), true);
  $res = static function (string $sub, array $items) use ($dir): array {
    $o = [];
    foreach ($items as $i => $_) { $v = trim((string)@file_get_contents("$dir/$sub/$i")); if ($v !== '') $o[$i] = $v; }
    return $o;
  };
  $copy = $res('copy', $p['copy']); $del = $res('del', $p['delete']);
  $status = costrel_run_status($p, is_array($brake) ? $brake : null, $copy, $del, $stopped, $lost);
  $renamed = is_file("$dir/ren.ok");                       // done and kept (not undone by the brake)
  $renFail = is_file("$dir/ren.fail");
  if ($renFail && $status === 'ok') $status = 'warning';
  $errors = [];
  $m = costrel_model();
  $scan = null;
  if ($scanData !== null) {
    if ($e = costrel_cold_record($disk, $scanData, $now)) $errors[] = "cold inventory: {$e[0]}";
    [$scan] = costrel_inv_ingest($scanData, [$p['share'] => 1]);
  }
  [, $e] = costrel_assign_update(static function (array $a) use ($p, $copy, $del, $now, $renamed) {
    if (!isset($a['sources'][$p['source']])) return [$a, null];
    $a['sources'][$p['source']]['units'] = costrel_run_commit($a['sources'][$p['source']]['units'], $p, $copy, $del, $now, $renamed);
    return [$a, null];
  });
  if ($e) $errors[] = "assignment: {$e[0]}";
  // the held files that are still on the disk stay on the flash (a braked run changed nothing)
  if (is_file("$dir/held0")) {
    $held = costrel_held_parse((string)file_get_contents("$dir/held0"));
    if ($scan !== null) {
      $on = [];
      foreach ($scan as $r) $on[(string)$r[1]] = true;
      $held = array_filter($held, static fn($k) => isset($on[(string)$k]), ARRAY_FILTER_USE_KEY);
    }
    try {
      costrel_held_save($disk, $held);
    } catch (Throwable $t) {
      $errors[] = "held files: {$t->getMessage()}";
    }
  }
  $count = static fn(array $r, string $v) => count(array_filter($r, static fn($x) => $x === $v));
  $summary = ['disk' => $disk, 'label' => $p['label'], 'status' => $status, 'time' => $now, 'started' => (int)($p['created'] ?? $now),
              'copied' => $count($copy, 'ok') + $count($copy, 'warn'), 'units' => count($p['copy']),
              'failed' => $count($copy, 'error'), 'nospace' => $count($copy, 'nospace'), 'vanished' => $count($copy, 'vanished'),
              'deleted' => $count($del, 'ok'), 'kept' => count($p['keep']), 'unknown' => count($p['unknown']), 'unsafe' => count($p['unsafe']),
              'mode' => (string)($p['mode'] ?? 'full'), 'skipped' => (int)($p['skipped'] ?? 0),
              'renamed' => (int)trim((string)@file_get_contents("$dir/ren.n")), 'held' => (int)($p['hold'] ?? 0), 'moved' => is_array($brake) ? (int)($brake['moved_files'] ?? 0) : 0,
              'brake' => is_array($brake) ? $brake['verdict'] : null, 'new_bytes' => is_array($brake) ? (int)$brake['new_bytes'] : 0,
              'files' => $scan === null ? null : count($scan), 'bytes' => $scan === null ? null : array_sum(array_column($scan, 2))];
  // synced: the start of the last run that handled every unit of the disk - what the journal saw
  // after it is pending for this disk (costrel-watch)
  $complete = in_array($status, ['ok', 'warning'], true) && $count($copy, 'warn') === 0 && $scanData !== null;
  // renamed_at: the start of the last run whose renames are done - the journal's moves before it are
  // on the disk (costrel_run_moves)
  if ($e = costrel_model_update(static function (array $mm) use ($disk, $summary, $complete, $renamed) {
    if (!isset($mm['disks'][$disk])) return $mm;
    $prev = (int)($mm['disks'][$disk]['last_run']['synced'] ?? 0);
    $prevRen = (int)($mm['disks'][$disk]['last_run']['renamed_at'] ?? 0);
    $prevFast = (int)($mm['disks'][$disk]['last_run']['fast_runs'] ?? 0);
    // fast runs in a row since the last complete full one (costrel_run_mode)
    $fast = $complete ? ($summary['mode'] === 'fast' ? $prevFast + 1 : 0) : $prevFast;
    $mm['disks'][$disk]['last_run'] = array_intersect_key($summary, array_flip(['time', 'started', 'status', 'copied', 'failed', 'deleted', 'files', 'bytes']))
                                      + ['synced' => $complete ? $summary['started'] : $prev, 'renamed_at' => $renamed ? $summary['started'] : $prevRen,
                                         'mode' => $summary['mode'], 'fast_runs' => $fast];
    return $mm;
  })) $errors[] = "model: {$e[0]}";
  if ($scan !== null) {
    $a = costrel_assign_load()['sources'][$p['source']] ?? ['units' => [], 'split' => []];
    $txt = costrel_run_contents($p, $m, $a['units'], array_fill_keys($a['split'], true), $scan, (int)($m['disks'][$disk]['capacity'] ?? 0), $now);
    try { costrel_write_if_changed("$dir/contents.txt", $txt); } catch (Throwable $t) { $errors[] = $t->getMessage(); }
  }
  $summary['errors'] = $errors;
  return [$summary, []];
}
