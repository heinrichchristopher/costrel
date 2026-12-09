<?php
/* costrel - restore plan: what is lost and where each part of it lies.

   Lost = every file the newest array inventory knows minus what is in /mnt/user/<share> today
   ("present" mode, array started); the slot a file was last seen on is shown for orientation only,
   so a unit moved onto the dead disk after the last inventory is not missed and a disk emptied on
   purpose raises nothing. Before the array runs again (and for "what if diskN fails") the plan is
   provisional: the files of the given slots per inventory ("slots" mode).
   The journal of costrel-watch adds what changed after each slot's scan: a renamed file counts
   under its new name (present = not lost; lost = restored under the name the cold disk has), a
   file it saw deleted is not lost ("deleted"), and a file that came after the scan and is missing
   now is lost ("after": its slot is unknown - in slots mode it is only counted).
   A lost file is shown under its current name (after the journal's moves) and looked for on a cold
   disk under that name, under the old name of a renamed unit that disk still has (assignment:
   renamed), and under the inventory's name; it is restored under the name the cold disk has.

   Each lost file is
     ok        on a cold disk of its source, same size and mtime  -> restored from that disk
     changed   on a cold disk, but in another version (size/mtime) -> restored from it, with a hint
     none      in no cold inventory: never backed up              -> list to re-acquire
     excluded  in no cold inventory, and excluded by the source's patterns: not backed up on
               purpose (include/exclude.php) - shown, not listed to re-acquire; an excluded file
               a cold disk still has is restored like any other
     unclear   (present mode) it was on an array disk that did not fail: deleted or moved on
               purpose since the last inventory, most likely - shown, not restored
   A file is taken from the disk it is assigned to, else from the disk it is moving away from, else
   from any disk of the set that has it. */
declare(strict_types=1);
require_once __DIR__ . '/base.php';
require_once __DIR__ . '/model.php';
require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/assign.php';
require_once __DIR__ . '/cold.php';
require_once __DIR__ . '/journal.php';

function costrel_plan_dir(): string { return COSTREL_VAR . '/plan'; }

/* A restore's plan compares with /mnt/user (present mode) once Unraid has started the array
   completely - not while a disk is being formatted; before, it is provisional (slots mode). One rule
   for costrel-plan (cli plan-mode) and the Restore tab. */
function costrel_plan_mode(array $array): string {
  return ($array['md_state'] ?? '') === 'STARTED' && ($array['fs_state'] ?? '') === 'Started' ? 'present' : 'slots';
}

/* Pure. $present: null (slots mode) or share => [path => true]. $cold: disk id => cold inventory.
   $j: the journal or null; $after: slot => time its scan began (journal events later than that
   count); $jmeta: what the report says about the journal.
   $held: disk id => its held files (cold.php: path there => [path on the array, since]).
   Returns [report, lists]; lists: disk id => ["share/path" => slot ('' unknown), ...] to restore
   (sorted), 'none' => ["share/path" => ''] to re-acquire. */
function costrel_plan_compute(array $g, array $slots, ?array $present, array $m, array $assign, array $cold,
                              ?array $j = null, array $after = [], array $jmeta = [], array $held = []): array {
  $slotset = array_flip($slots);
  $ix = [];
  foreach ($cold as $id => $c) $ix[(string)$id] = costrel_cold_index($c);
  $report = ['mode' => $present === null ? 'slots' : 'present', 'provisional' => $present === null,
             'slots' => array_values($slots), 'inventory' => $g['created'], 'journal' => $j === null ? false : (object)$jmeta, 'sources' => []];
  $lists = [];
  $minAfter = $after ? min($after) : 0;
  foreach ($m['sources'] as $sid => $src) {
    $sid = (string)$sid; $share = (string)$src['share'];
    $a = $assign['sources'][$sid] ?? ['units' => [], 'split' => []];
    $split = array_fill_keys($a['split'], true);
    $set = costrel_set($m, $sid);
    $depth = (int)$src['depth'];
    $excl = costrel_excl_of($src);
    $agg = [];     // class/disk => unit => [files, bytes]
    $tot = ['files' => 0, 'bytes' => 0];
    $deleted = 0; $added = ['files' => 0, 'bytes' => 0];
    $known = [];   // inventory paths (and where the journal moved them): not "after the inventory"
    $todo = [];    // [slot, inventory path, size, mtime, current path] of the lost files
    // files a disk of this source holds for another disk, by where they are on the array now
    $heldBy = [];
    foreach ($held as $d => $h) {
      if ((string)($m['disks'][(string)$d]['source'] ?? '') !== $sid) continue;
      foreach ($h as $old => [$to]) $heldBy[(string)$d][(string)$to][] = (string)$old;
    }
    // the names a path has on cold disks that still hold a renamed unit under its old name, or
    // hold the file where it was before it moved to another disk's unit
    $aliases = static function (string $path, ?string $disk = null) use ($a, $depth, $split, $heldBy): array {
      $u = costrel_unit_of($path, $depth, $split);
      $o = [];
      foreach ($a['units'][$u]['renamed'] ?? [] as $d => $old) {
        if ($disk !== null && (string)$d !== $disk) continue;
        if (($x = costrel_assign_rebase($path, $u, (string)$old)) !== '') $o[] = $x;
      }
      foreach ($heldBy as $d => $map) {
        if ($disk !== null && (string)$d !== $disk) continue;
        foreach ($map[$path] ?? [] as $old) $o[] = $old;
      }
      return $o;
    };
    $isPresent = static function (array $names) use ($present, $share, $aliases): bool {
      foreach ($names as $n) {
        if (isset($present[$share][$n])) return true;
        foreach ($aliases($n) as $x) if (isset($present[$share][$x])) return true;   // restored under the old name
      }
      return false;
    };
    foreach ($g['rows'] as $slot => $rows) {
      $slot = (string)$slot;
      $since = (int)($after[$slot] ?? 0) - COSTREL_JOURNAL_SLACK;
      foreach ($rows as [$sh, $path, $size, $mtime, $used]) {
        if ((string)$sh !== $share) continue;
        $path = (string)$path; $moved = $path;
        if ($j !== null) {
          [$moved, $je, $gone] = costrel_journal_resolve($j, $share, $path, $since);
          $known[$path] = true; $known[$moved] = true;
          if ($present === null ? !isset($slotset[$slot]) : $isPresent([$path, $moved])) continue;
          if ($gone) { $deleted++; continue; }
          if ($je !== null && $je[0] === 'w') { $size = $je[2]; $mtime = $je[3]; }   // changed after the scan
        } elseif ($present === null ? !isset($slotset[$slot]) : $isPresent([$path])) {
          continue;
        }
        $todo[] = [$slot, $path, $size, $mtime, $moved];
      }
    }
    // files that came after the scans and are missing now (their slot is unknown)
    if ($j !== null) {
      foreach ($j['files'][$share] ?? [] as $path => [$op, $t, $size, $mtime]) {
        $path = (string)$path;
        if ($op !== 'w' || $t <= $minAfter - COSTREL_JOURNAL_SLACK || isset($known[$path])) continue;
        if ($present !== null && $isPresent([$path])) continue;
        $added['files']++; $added['bytes'] += $size;
        if ($present !== null) $todo[] = ['', $path, $size, $mtime, $path];
      }
    }
    foreach ($todo as [$slot, $path, $size, $mtime, $cur]) {
      $unit = costrel_unit_of($cur, $depth, $split);
      $tot['files']++; $tot['bytes'] += $size;
      if ($present !== null && $slot !== '' && !isset($slotset[$slot])) {
        $key = 'unclear';
      } else {
        $e = $a['units'][$unit] ?? $a['units'][costrel_unit_of($path, $depth, $split)] ?? null;
        $order = array_values(array_unique(array_filter(array_merge([(string)($e['disk'] ?? ''), (string)($e['from'] ?? '')], array_map('strval', array_keys($set))))));
        $key = 'none'; $hit = null; $name = $cur;
        foreach ($order as $d) {
          foreach (array_unique(array_merge([$cur], $aliases($cur, $d), [$path], $aliases($path, $d))) as $n) {
            if (!isset($ix[$d]["$share\0$n"])) continue;
            $hit = $d; $name = $n;
            [$cs, $cm] = $ix[$d]["$share\0$n"];
            $key = ($cs === $size && $cm === $mtime) ? "ok:$d" : "changed:$d";
            break 2;
          }
        }
        if ($hit !== null) $lists[$hit]["$share/$name"] = $slot;
        elseif (costrel_excl_path($excl, $cur)) $key = 'excluded';
        else $lists['none']["$share/$cur"] = '';
      }
      $x = &$agg[$key][$unit];
      $x = $x ?? ['files' => 0, 'bytes' => 0, 'slots' => []];
      $x['files']++; $x['bytes'] += $size;
      if ($slot !== '') $x['slots'][$slot] = true;
      unset($x);
    }
    // per cold disk: ok and changed together (both are restored from it)
    $disks = []; $at = [];   // $at[disk][unit]: its row in $disks[disk]['units']
    $other = ['none' => ['units' => [], 'files' => 0, 'bytes' => 0], 'excluded' => ['units' => [], 'files' => 0, 'bytes' => 0],
              'unclear' => ['units' => [], 'files' => 0, 'bytes' => 0]];
    foreach ($agg as $key => $units) {
      uksort($units, 'costrel_unit_cmp');
      [$cls, $d] = array_pad(explode(':', $key, 2), 2, '');
      foreach ($units as $u => $x) {
        $row = ['unit' => (string)$u, 'files' => $x['files'], 'bytes' => $x['bytes'], 'slots' => array_keys($x['slots'])];
        if (isset($other[$cls])) {
          if ($cls === 'none') {
            $e = $a['units'][(string)$u] ?? null;
            $row['assigned'] = $e && $e['disk'] !== null ? ($m['disks'][$e['disk']]['label'] ?? $e['disk']) : '';
          }
          $other[$cls]['units'][] = $row; $other[$cls]['files'] += $x['files']; $other[$cls]['bytes'] += $x['bytes'];
          continue;
        }
        $disks[$d] = $disks[$d] ?? ['disk' => $d, 'label' => $m['disks'][$d]['label'] ?? $d, 'units' => [], 'files' => 0, 'bytes' => 0, 'changed' => 0];
        $disks[$d]['files'] += $x['files']; $disks[$d]['bytes'] += $x['bytes'];
        if ($cls === 'changed') $disks[$d]['changed'] += $x['files'];
        $i = $at[$d][(string)$u] ?? null;
        if ($i === null) { $at[$d][(string)$u] = count($disks[$d]['units']); $disks[$d]['units'][] = $row + ['changed' => $cls === 'changed' ? $x['files'] : 0]; }
        else {
          $disks[$d]['units'][$i]['files'] += $x['files']; $disks[$d]['units'][$i]['bytes'] += $x['bytes'];
          if ($cls === 'changed') $disks[$d]['units'][$i]['changed'] += $x['files'];
        }
      }
    }
    // cold disks in set order
    $ordered = [];
    foreach (array_keys($set) as $d) if (isset($disks[(string)$d])) $ordered[] = $disks[(string)$d];
    foreach ($disks as $d => $x) if (!isset($set[$d])) $ordered[] = $x;
    foreach ($ordered as &$x) usort($x['units'], static fn($p, $q) => costrel_unit_cmp($p['unit'], $q['unit']));
    unset($x);
    $report['sources'][$sid] = ['share' => $share, 'lost' => $tot, 'cold' => $ordered] + $other
                               + ['deleted' => $deleted, 'after' => $added];
  }
  foreach ($lists as &$l) ksort($l, SORT_STRING);
  unset($l);
  return [$report, $lists];
}

/* Reads a present listing: NUL-separated paths below the share (find -printf '%P\0'). */
function costrel_plan_present(string $data): array {
  $p = [];
  foreach (explode("\0", $data) as $path) if ($path !== '') $p[$path] = true;
  return $p;
}

/* Computes the plan with the newest inventory, the assignment and every cold inventory, and writes
   it to the RAM: plan.json, <disk id>.files0 (NUL-separated, relative to the cold disk's root, for
   rsync --files-from --from0), <disk id>.slots0 (the slot each of them was on, same order, '' =
   unknown) and none.txt (one path per line, for people: re-acquire).
   $present: null or share => listing data. Returns [report, errors]. */
function costrel_plan_run(array $slots, ?array $present): array {
  $array = costrel_array_read();
  [$g, $src] = costrel_inv_latest($array);
  if (!$g['created']) return [null, ['there is no array inventory']];
  foreach ($slots as $s) if (!isset($g['slots'][$s])) return [null, ["$s is not in the array inventory"]];
  $m = costrel_model();
  $cold = [];
  foreach ($m['disks'] as $id => $d) if (($c = costrel_cold_load((string)$id)) !== null) $cold[(string)$id] = $c;
  $p = null;
  if ($present !== null) { $p = []; foreach ($present as $share => $data) $p[(string)$share] = costrel_plan_present($data); }
  // the journal: what changed after each slot's scan
  costrel_watch_flush();
  $j = costrel_journal_load();
  $after = [];
  foreach (array_keys($g['slots']) as $s) $after[(string)$s] = costrel_inv_scanned_at($g, (string)$s);
  $alive = costrel_watch_alive();
  $jmeta = ['since' => (int)$j['since'], 'running' => $alive,
            'complete' => $alive && $j['since'] > 0 && $after && $j['since'] <= min($after)];
  $held = [];
  foreach (array_keys($m['disks']) as $id) if ($h = costrel_held_load((string)$id)) $held[(string)$id] = $h;
  [$report, $lists] = costrel_plan_compute($g, $slots, $p, $m, costrel_assign_load(), $cold, $j, $after, $jmeta, $held);
  $report['inventory_source'] = $src;
  $report['created'] = time();
  $dir = costrel_plan_dir();
  try {
    foreach (array_merge(glob("$dir/*.files0") ?: [], glob("$dir/*.slots0") ?: []) as $f) @unlink($f);
    @unlink("$dir/none.txt");
    foreach ($lists as $k => $l) {
      $paths = array_map('strval', array_keys($l));
      if ($k === 'none') { costrel_write_if_changed("$dir/none.txt", implode("\n", array_map(static fn($x) => costrel_tsv_esc($x), $paths)) . "\n"); continue; }
      costrel_write_if_changed("$dir/$k.files0", implode("\0", $paths) . "\0");
      costrel_write_if_changed("$dir/$k.slots0", implode("\0", array_map('strval', $l)) . "\0");
    }
    costrel_write_if_changed("$dir/plan.json", costrel_json($report, true));   // a report
  } catch (Throwable $t) {
    return [null, [$t->getMessage()]];
  }
  return [$report, []];
}
