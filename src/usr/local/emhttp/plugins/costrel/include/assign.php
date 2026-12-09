<?php
/* costrel - assignment table: which unit goes to which cold disk of its source's set.

   assign.json: {version, sources: {<source id>: {units: {<unit>: entry}, split: [unit, ...]}}}
   entry: disk   cold disk id, null = unprotected (no disk has room)
          from   previous disk while a move is pending: its copy stays until the new disk had a
                 good run (two-phase handover, as in Shive RDX); '' otherwise
          size   bytes used (like du), from the newest array inventory
          base   size when the unit was placed or moved (growth = size - base)
          since  when it was placed or moved
          gone   when the unit vanished from the array (0 = present); its copy stays on the cold
                 disk until the deletion rules remove it, so its space still counts
          ready  when the new disk of a pending move had a good run of the unit (0 = not yet); the
                 next run of the `from` disk then deletes its old copy and clears `from`
          renamed  (only when set) cold disk id => the unit's old name: the unit was renamed and
                 that disk still holds its copy under the old name; the disk's next run renames it
                 (include/run.php) and clears the mark
          excluded  (only when set, with gone) 1: every file of the unit is still in the inventory
                 but excluded by the source's patterns (include/exclude.php) - vanished on purpose

   Rules (docs/KONZEPT.md, Zuordnung): existing assignments stay; new units go first-fit in set
   order, sorted by costrel_unit_cmp, and only up to the buffer line (capacity minus
   ASSIGN_BUFFER_PCT) - the buffer is for growth of the units already on a disk. A disk whose own
   units outgrow ASSIGN_HARD_PCT moves units away, the most grown first, to the first disk with
   room below its buffer line. No room anywhere: the unit is unprotected and the set needs a new
   disk. Planned disks count like real ones.
   A renamed unit keeps its entry (KONZEPT, Randfälle: Ordner werden umbenannt): the journal saw
   its folder (or one above it) move, or - without the journal - a new unit holds every file of a
   vanished unit's cold copy with the same name below the unit, size and mtime. */
declare(strict_types=1);
require_once __DIR__ . '/base.php';
require_once __DIR__ . '/model.php';
require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/journal.php';
require_once __DIR__ . '/cold.php';

function costrel_assign_path(): string { return COSTREL_PLG . '/assign.json'; }

function costrel_assign_load(): array {
  $j = json_decode((string)@file_get_contents(costrel_assign_path()), true);
  $a = ['version' => 1, 'sources' => []];
  foreach ((is_array($j) ? ($j['sources'] ?? []) : []) as $sid => $s) {
    $units = [];
    foreach ((array)($s['units'] ?? []) as $u => $e) {
      $units[(string)$u] = [
        'disk' => isset($e['disk']) && is_string($e['disk']) ? $e['disk'] : null,
        'from' => (string)($e['from'] ?? ''), 'size' => (int)($e['size'] ?? 0), 'base' => (int)($e['base'] ?? 0),
        'since' => (int)($e['since'] ?? 0), 'gone' => (int)($e['gone'] ?? 0), 'ready' => (int)($e['ready'] ?? 0),
      ];
      $ren = [];
      foreach ((array)($e['renamed'] ?? []) as $d => $o) if (costrel_is_id((string)$d) && is_string($o) && $o !== '') $ren[(string)$d] = $o;
      if ($ren) $units[(string)$u]['renamed'] = $ren;
      if (!empty($e['excluded']) && $units[(string)$u]['gone'] > 0) $units[(string)$u]['excluded'] = 1;
    }
    $a['sources'][(string)$sid] = ['units' => $units, 'split' => array_values(array_map('strval', (array)($s['split'] ?? [])))];
  }
  return $a;
}

/* fn(array $assign): array. One writer at a time; written only when the content changed. */
function costrel_assign_update(callable $fn): array {
  if (!is_dir(COSTREL_PLG)) @mkdir(COSTREL_PLG, 0755, true);
  $fh = fopen(COSTREL_PLG . '/.assign.lock', 'c');
  if (!$fh || !flock($fh, LOCK_EX)) return [null, ['the assignment is locked']];
  try {
    [$a, $r] = $fn(costrel_assign_load());
    if ($a === null) return [null, $r];
    $out = ['version' => 1, 'sources' => new stdClass()];
    ksort($a['sources']);
    foreach ($a['sources'] as $sid => $s) {
      uksort($s['units'], 'costrel_unit_cmp');
      foreach ($s['units'] as &$e) {
        if (isset($e['renamed']) && !$e['renamed']) unset($e['renamed']);
        elseif (isset($e['renamed'])) $e['renamed'] = (object)$e['renamed'];
      }
      unset($e);
      $out['sources']->{$sid} = ['units' => (object)$s['units'], 'split' => array_values($s['split'])];
    }
    costrel_write_if_changed(costrel_assign_path(), costrel_json($out));
    return [$r, []];
  } catch (Throwable $t) {
    return [null, [$t->getMessage()]];
  } finally {
    flock($fh, LOCK_UN); fclose($fh);
  }
}

/* The unit a split part came from: "Serien/X/Season 1" -> "Serien/X", and the split unit's own
   loose files "Serien/X/" -> "Serien/X". */
function costrel_unit_parent(string $u): string {
  if (substr($u, -1) === '/') return rtrim($u, '/');
  $p = strrpos($u, '/');
  return $p === false ? '' : substr($u, 0, $p);
}

/* A path of unit $unit under the unit's other name $other: "Filme/B/x" with B -> A is "Filme/A/x";
   loose units ("Filme/") move their own files. '' when either is the share root's loose unit. */
function costrel_assign_rebase(string $path, string $unit, string $other): string {
  if ($unit === '/' || $other === '/') return '';
  $from = rtrim($unit, '/'); $to = rtrim($other, '/');
  if (!str_starts_with($path, "$from/")) return '';
  return $to . substr($path, strlen($from));
}

/* Pure. Renames the journal shows: an entry whose unit is gone while its folder (or one above it)
   was moved to a name that is a unit now, of the same kind, without an entry. $moves: the share's
   (costrel_journal_moves). Returns old => new. */
function costrel_assign_renames_journal(array $entries, array $units, array $moves, int $depth, array $split): array {
  $out = []; $claimed = [];
  if (!$moves) return $out;
  foreach ($entries as $u => $e) {
    $u = (string)$u;
    if ($u === '/' || isset($units[$u])) continue;
    $loose = str_ends_with($u, '/');
    $d = rtrim($u, '/');
    $d2 = costrel_journal_forward($moves, $d, true);
    if ($d2 === null || $d2 === $d || $d2 === '') continue;
    $n = $loose ? "$d2/" : $d2;
    if (costrel_unit_of("$d2/x", $depth, $split) !== $n) continue;     // not a unit of the same kind there
    if (!isset($units[$n]) || isset($entries[$n]) || isset($claimed[$n])) continue;
    $out[$u] = $n; $claimed[$n] = true;
  }
  return $out;
}

/* Pure. Renames without the journal: a folder unit gone from the array whose copy on a cold disk
   ($oldFiles(unit, entry): rel path => [size, mtime], [] = no copy) is found complete in a new
   folder unit ($newFiles(unit): the same), each file under the same name below the unit, with the
   same size and mtime. The first new unit in unit order that matches. $taken: new units already
   claimed. Returns old => new. */
function costrel_assign_renames_same(array $entries, array $units, array $taken, callable $oldFiles, callable $newFiles): array {
  $olds = []; $news = [];
  foreach ($entries as $u => $e) {
    $u = (string)$u;
    if ($u !== '/' && !str_ends_with($u, '/') && !isset($units[$u])) $olds[] = $u;
  }
  foreach ($units as $u => $_) {
    $u = (string)$u;
    if ($u !== '/' && !str_ends_with($u, '/') && !isset($entries[$u]) && !isset($taken[$u])) $news[] = $u;
  }
  $out = [];
  if (!$olds || !$news) return $out;
  usort($olds, 'costrel_unit_cmp'); usort($news, 'costrel_unit_cmp');
  $cache = [];
  foreach ($olds as $o) {
    $of = $oldFiles($o, $entries[$o]);
    if (!$of) continue;
    foreach ($news as $k => $n) {
      $nf = $cache[$n] ??= $newFiles($n);
      if (count($nf) < count($of)) continue;
      $all = true;
      foreach ($of as $rel => $x) {
        $y = $nf[$rel] ?? null;
        if ($y === null || $y[0] !== $x[0] || $y[1] !== $x[1]) { $all = false; break; }
      }
      if (!$all) continue;
      $out[$o] = $n; unset($news[$k]);
      break;
    }
  }
  return $out;
}

/* Pure. A split unit whose folder the journal saw renamed stays split under its new name, once
   nothing is left under the old one. $paths: the share's paths now. */
function costrel_assign_split_follow(array $split, array $moves, array $paths): array {
  if (!$moves || !$split) return $split;
  $out = [];
  foreach ($split as $s) {
    $s = (string)$s;
    $s2 = costrel_journal_forward($moves, $s, true);
    if ($s2 !== null && $s2 !== $s && $s2 !== '') {
      $left = false;
      foreach ($paths as $p) if (str_starts_with((string)$p, "$s/")) { $left = true; break; }
      if (!$left) $s = $s2;
    }
    $out[$s] = true;
  }
  $out = array_map('strval', array_keys($out));
  sort($out);
  return $out;
}

/* Pure. The load of each disk of a set: [own, held] - own: what it will hold (its units, vanished
   ones too while their copy stays), held: old copies of units moving away (they stay until the
   new disk had a good run). Entries of a disk outside the set are not counted. */
function costrel_assign_load_of(array $entries, array $set): array {
  $own = array_fill_keys(array_map('strval', array_keys($set)), 0);
  $old = $own;
  foreach ($entries as $e) {
    if ($e['disk'] !== null && isset($own[$e['disk']])) $own[$e['disk']] += $e['size'];
    if ($e['from'] !== '' && isset($old[$e['from']])) $old[$e['from']] += $e['size'];
  }
  return [$own, $old];
}

/* Pure: the new table and a report, for one source.
   $units: unit => ['used' => bytes, ...] (costrel_inv_units with this source's splits)
   $set:   id => disk (costrel_set: planned and active disks in set order)
   $split: the source's split units
   $renames: old unit => [new unit, how] (costrel_assign_renames_*): the entry follows */
function costrel_assign_source(array $entries, array $units, array $set, array $cfg, int $now, array $split = [], array $renames = []): array {
  $buf = (float)$cfg['ASSIGN_BUFFER_PCT'] / 100;
  $hardp = (float)$cfg['ASSIGN_HARD_PCT'] / 100;
  $cap = $line = $hard = [];
  foreach ($set as $id => $d) {
    $cap[$id] = (int)$d['capacity'];
    $line[$id] = (int)floor($cap[$id] * (1 - $buf));
    $hard[$id] = (int)floor($cap[$id] * $hardp);
  }
  $r = ['placed' => [], 'moves' => [], 'unprotected' => [], 'gone' => [], 'renamed' => [], 'warnings' => [], 'hints' => [], 'need_disk' => false];
  $written = static fn($id) => isset($set[$id]) && $set[$id]['state'] === 'active';   // only a real disk holds a copy

  // 0. renamed units: the entry takes the new name; each cold disk with a copy notes the old one
  foreach ($renames as $old => [$new, $how]) {
    $old = (string)$old; $new = (string)$new;
    if (!isset($entries[$old]) || isset($entries[$new]) || !isset($units[$new]) || isset($units[$old])) continue;
    $e = $entries[$old];
    unset($entries[$old]);
    $ren = $e['renamed'] ?? [];
    foreach ([(string)$e['disk'], (string)$e['from']] as $d) if ($d !== '' && $written($d)) $ren[$d] = $ren[$d] ?? $old;
    foreach ($ren as $d => $o) if ((string)$o === $new) unset($ren[$d]);
    $e['renamed'] = $ren;
    $e['gone'] = 0;
    $entries[$new] = $e;
    $r['renamed'][] = ['from' => $old, 'to' => $new, 'how' => (string)$how];
  }

  // 1. split and joined units: the parts take over the disk of the unit they came from (and a
  // joined unit the disk that held most of its parts); their data is the same, so the old
  // entries go
  $splitset = array_flip($split);
  $pred_split = []; $pred_join = [];
  foreach ($entries as $u => $e) {
    $u = (string)$u;
    if (isset($units[$u])) continue;
    $p = costrel_unit_parent($u);
    if (isset($splitset[$u])) { $pred_split[$u] = (string)$e['disk']; unset($entries[$u]); }
    elseif ($p !== '' && isset($units[$p]) && !isset($entries[$p]) && !isset($splitset[$p])) {
      $pred_join[$p][(string)$e['disk']] = ($pred_join[$p][(string)$e['disk']] ?? 0) + $e['size'];
      unset($entries[$u]);
    }
  }
  // present, vanished and orphaned entries
  foreach ($entries as $u => &$e) {
    $u = (string)$u;
    if (isset($units[$u])) {
      $e['size'] = (int)$units[$u]['used'];
      $e['gone'] = 0;
    } elseif (!$e['gone']) {
      $e['gone'] = $now;
    }
    if ($e['from'] !== '' && !$written($e['from'])) $e['from'] = '';
    if ($e['from'] === '') $e['ready'] = 0;
    if ($e['disk'] !== null && !isset($set[$e['disk']])) $e['disk'] = null;   // its disk left the set
    // an old name counts only on a disk that still holds the copy
    foreach ($e['renamed'] ?? [] as $d => $o) {
      $d = (string)$d;
      if (!$written($d) || ($d !== (string)$e['disk'] && $d !== $e['from'])) unset($e['renamed'][$d]);
    }
    if (isset($e['renamed']) && !$e['renamed']) unset($e['renamed']);
  }
  unset($e);
  foreach ($entries as $u => $e) {
    // a vanished unit that no cold disk holds needs no place any more
    if ($e['gone'] && !$written((string)$e['disk']) && $e['from'] === '') unset($entries[$u]);
    elseif ($e['gone']) $r['gone'][] = (string)$u;
  }

  [$own, $old] = costrel_assign_load_of($entries, $set);
  $room = static function (string $t, int $size) use (&$own, &$old, $line): bool {
    return $own[$t] + $old[$t] + $size <= $line[$t];
  };
  $first_fit = static function (int $size, string $not = '', string $prefer = '') use ($set, $room): ?string {
    if ($prefer !== '' && isset($set[$prefer]) && $room($prefer, $size)) return $prefer;
    foreach ($set as $t => $_) if ((string)$t !== $not && $room((string)$t, $size)) return (string)$t;
    return null;
  };

  // 2. a disk whose own units outgrew the hard limit moves units away, the most grown first
  foreach ($set as $d => $disk) {
    $d = (string)$d;
    if ($own[$d] <= $hard[$d]) continue;
    $cands = array_filter($entries, static fn($e) => $e['disk'] === $d && $e['from'] === '' && !$e['gone']);
    uksort($cands, static fn($a, $b) => [$cands[$b]['size'] - $cands[$b]['base'], $cands[$b]['size'], costrel_unit_cmp($a, $b)]
                                     <=> [$cands[$a]['size'] - $cands[$a]['base'], $cands[$a]['size'], 0]);
    foreach ($cands as $u => $e) {
      if ($own[$d] <= $hard[$d]) break;
      $t = $first_fit($e['size'], $d);
      if ($t === null) continue;
      $own[$d] -= $e['size']; $own[$t] += $e['size'];
      if ($written($d)) { $old[$d] += $e['size']; $entries[$u]['from'] = $d; }
      $entries[$u]['disk'] = $t; $entries[$u]['base'] = $e['size']; $entries[$u]['since'] = $now; $entries[$u]['ready'] = 0;
      $r['moves'][] = ['unit' => (string)$u, 'from' => $d, 'to' => $t];
    }
    if ($own[$d] > $hard[$d]) {
      $r['warnings'][] = "$disk[label]: its units no longer fit and no other disk has room";
      $r['need_disk'] = true;
    }
  }

  // 3. new units and unprotected ones: first-fit in set order, below the buffer line
  $todo = array_values(array_filter(array_map('strval', array_keys($units)), static fn($u) => !isset($entries[$u]) || $entries[$u]['disk'] === null));
  usort($todo, 'costrel_unit_cmp');
  $maxline = $line ? max($line) : 0;
  foreach ($todo as $u) {
    $size = (int)$units[$u]['used'];
    // a split part / joined unit stays on the disk its data is on, if there is room
    $prefer = $pred_split[costrel_unit_parent($u)] ?? '';
    if (isset($pred_join[$u])) { arsort($pred_join[$u]); $prefer = (string)array_key_first($pred_join[$u]); }
    $t = $first_fit($size, '', $prefer);
    $entries[$u] = ['disk' => $t, 'from' => '', 'size' => $size, 'base' => $size, 'since' => $now, 'gone' => 0, 'ready' => 0];
    if ($t !== null && $prefer !== '' && $t !== $prefer && $written($prefer)) {
      $entries[$u]['from'] = $prefer; $old[$prefer] += $size;    // its data is still there
      $r['moves'][] = ['unit' => $u, 'from' => $prefer, 'to' => $t];
    }
    if ($t === null) {
      $r['unprotected'][] = $u;
      $r['need_disk'] = true;
      if ($set && $size > $maxline) $r['warnings'][] = "$u is larger than any disk of the set: split it one level deeper";
      continue;
    }
    $own[$t] += $size;
    $r['placed'][] = ['unit' => $u, 'disk' => $t];
  }
  if (!$set && $units) $r['warnings'][] = 'the set has no disks yet';

  // fill per disk
  $r['disks'] = [];
  foreach ($set as $d => $disk) {
    $d = (string)$d;
    $used = $own[$d] + $old[$d];
    $r['disks'][] = ['id' => $d, 'label' => $disk['label'], 'state' => $disk['state'], 'capacity' => $cap[$d],
                     'line' => $line[$d], 'hard' => $hard[$d], 'assigned' => $own[$d], 'held' => $old[$d],
                     'pct' => $cap[$d] ? round(100 * $used / $cap[$d], 1) : 0];
    if ($used > $line[$d] + intdiv($cap[$d] - $line[$d], 2)) $r['hints'][] = "$disk[label]: half of its buffer is used";
  }
  return [$entries, $r];
}

/* Recomputes the table from the newest array inventory as the journal of costrel-watch knows it
   now (files moved or deleted since the scan), plus the units only the journal knows yet (new
   since the last scan: they get their disk at once). Renamed units keep their entry. Sources
   without any units are left alone (a source added after the last scan would otherwise lose all
   its units). Reads only the flash (cold inventories) besides the inventory ($wake, see
   costrel_inv_latest). */
function costrel_assign_run(bool $dry = false, ?int $now = null, bool $wake = true): array {
  $now = $now ?? time();
  [$g] = costrel_inv_latest(null, $wake);
  if (!$g['created']) return [null, ['there is no array inventory yet']];
  $m = costrel_model();
  $cfg = costrel_cfg();
  costrel_watch_flush();
  $j = costrel_journal_load();
  $cold = [];
  $coldRows = static function (string $d) use (&$cold): array {
    if (!array_key_exists($d, $cold)) $cold[$d] = costrel_cold_load($d)['rows'] ?? [];
    return $cold[$d];
  };
  $calc = static function (array $a) use ($g, $m, $cfg, $now, $j, $coldRows): array {
    $report = [];
    foreach ($m['sources'] as $sid => $src) {
      $sid = (string)$sid; $share = (string)$src['share']; $depth = (int)$src['depth'];
      $s = $a['sources'][$sid] ?? ['units' => [], 'split' => []];
      $moves = costrel_journal_moves($j, $share, 0);
      $excl = costrel_excl_of($src);
      // excluded files are no part of a unit: a unit of only those vanishes (exclude.php)
      $rows = []; $exclUnits = [];
      foreach (costrel_journal_inv_rows($g, $j, $share) as $r) {
        if (costrel_excl_path($excl, (string)$r[0])) $exclUnits[] = (string)$r[0];
        else $rows[] = $r;
      }
      $s['split'] = costrel_assign_split_follow($s['split'], $moves, array_column($rows, 0));
      $split = array_fill_keys($s['split'], true);
      $units = []; $files = [];
      foreach ($rows as [$path, $size, $mtime, $used]) {
        $k = costrel_unit_of((string)$path, $depth, $split);
        $units[$k]['used'] = ($units[$k]['used'] ?? 0) + $used;
        $files[$k][] = [(string)$path, $size, $mtime];
      }
      foreach (costrel_journal_units($j, $share, $depth, $split, $units, $excl) as $u => $x) $units[$u] = ['used' => $x['used']];
      // renamed units: by the journal, else by identical files on a cold disk
      $ren = [];
      foreach (costrel_assign_renames_journal($s['units'], $units, $moves, $depth, $split) as $o => $n) $ren[$o] = [$n, 'journal'];
      $set = costrel_set($m, $sid);
      $oldFiles = static function (string $u, array $e) use ($set, $share, $coldRows, $excl): array {
        foreach ([(string)$e['disk'], (string)$e['from']] as $d) {
          if ($d === '' || ($set[$d]['state'] ?? '') !== 'active') continue;
          $name = (string)($e['renamed'][$d] ?? $u);
          $f = [];
          foreach ($coldRows($d) as $r) {
            if ((string)$r[0] === $share && str_starts_with((string)$r[1], "$name/") && !costrel_excl_path($excl, (string)$r[1])) $f[substr((string)$r[1], strlen($name) + 1)] = [(int)$r[2], (int)$r[3]];
          }
          if ($f) return $f;
        }
        return [];
      };
      $newFiles = static function (string $u) use ($files): array {
        $f = [];
        foreach ($files[$u] ?? [] as [$p, $size, $mtime]) $f[substr($p, strlen($u) + 1)] = [(int)$size, (int)$mtime];
        return $f;
      };
      $taken = array_fill_keys(array_map(static fn($x) => $x[0], $ren), true);
      foreach (costrel_assign_renames_same(array_diff_key($s['units'], $ren), $units, $taken, $oldFiles, $newFiles) as $o => $n) $ren[$o] = [$n, 'same files'];
      // a unit is a JSON key and later a path: a name that is not UTF-8 cannot be either exactly
      $invalid = array_values(array_filter(array_map('strval', array_keys($units)), static fn($u) => !costrel_utf8($u)));
      foreach ($invalid as $u) unset($units[$u]);
      if (!$units) {
        $report[$sid] = ['share' => $share, 'skipped' => true, 'warnings' => ["$share: not in the array inventory yet"]];
        continue;
      }
      [$s['units'], $rep] = costrel_assign_source($s['units'], array_map(static fn($u) => ['used' => $u['used']], $units),
                                                 $set, $cfg, $now, $s['split'], $ren);
      $exclOnly = [];
      foreach ($exclUnits as $xp) $exclOnly[costrel_unit_of($xp, $depth, $split)] = true;
      foreach ($s['units'] as $u => &$e) {
        if ($e['gone'] > 0 && isset($exclOnly[(string)$u]) && !isset($units[(string)$u])) $e['excluded'] = 1;
        else unset($e['excluded']);
      }
      unset($e);
      $a['sources'][$sid] = $s;
      foreach ($invalid as $u) $rep['warnings'][] = costrel_tsv_esc($u) . ': the name is not valid UTF-8; this unit is not backed up until it is renamed';
      $report[$sid] = ['share' => $share, 'skipped' => false, 'invalid' => $invalid] + $rep;
    }
    foreach (array_keys($a['sources']) as $sid) if (!isset($m['sources'][$sid])) unset($a['sources'][$sid]);
    return [$a, $report];
  };
  if ($dry) return [$calc(costrel_assign_load())[1], []];
  return costrel_assign_update($calc);
}

/* Moves a unit to another disk of its set by hand. The old copy stays until the new disk had a
   good run; moving it back before that cancels the move. The new disk must have room for it below
   its hard limit (ASSIGN_HARD_PCT), counting the old copies it still holds; a vanished unit is not
   moved. */
function costrel_assign_set(string $sid, string $unit, string $disk, ?int $now = null): array {
  $now = $now ?? time();
  $m = costrel_model();
  $set = costrel_set($m, $sid);
  if (!isset($set[$disk])) return ["disk $disk is not in the set of source $sid"];
  $hard = (int)floor((int)$set[$disk]['capacity'] * (float)costrel_cfg()['ASSIGN_HARD_PCT'] / 100);
  $label = (string)$set[$disk]['label'];
  [, $err] = costrel_assign_update(static function (array $a) use ($sid, $unit, $disk, $set, $now, $hard, $label) {
    $e = $a['sources'][$sid]['units'][$unit] ?? null;
    if (!$e) throw new RuntimeException("unknown unit");
    if ($e['disk'] === $disk) return [$a, null];
    if ($e['gone']) throw new RuntimeException('the unit is no longer on the array');
    [$own, $old] = costrel_assign_load_of($a['sources'][$sid]['units'], $set);
    if ($e['from'] !== $disk && $own[$disk] + $old[$disk] + $e['size'] > $hard) throw new RuntimeException("$label has no room for it below its limit");
    if ($e['from'] === $disk) { $e['from'] = ''; }   // back where its copy still is: move cancelled
    elseif ($e['from'] === '' && $e['disk'] !== null && ($set[$e['disk']]['state'] ?? '') === 'active') { $e['from'] = $e['disk']; }
    $e['disk'] = $disk; $e['base'] = $e['size']; $e['since'] = $now; $e['ready'] = 0;
    $a['sources'][$sid]['units'][$unit] = $e;
    return [$a, null];
  });
  return $err;
}

/* Divides a unit one level deeper (on), or joins it again (off). The next assign run places the
   parts; they stay on the unit's disk while there is room. */
function costrel_assign_split(string $sid, string $unit, bool $on): array {
  if (!isset(costrel_model()['sources'][$sid])) return ["unknown source $sid"];
  if ($unit === '' || substr($unit, -1) === '/') return ['only a folder unit can be split'];
  if (!costrel_utf8($unit)) return ['the name is not valid UTF-8'];
  [, $err] = costrel_assign_update(static function (array $a) use ($sid, $unit, $on) {
    $s = $a['sources'][$sid] ?? ['units' => [], 'split' => []];
    $s['split'] = array_values(array_diff($s['split'], [$unit]));
    if ($on) $s['split'][] = $unit;
    sort($s['split']);
    $a['sources'][$sid] = $s;
    return [$a, null];
  });
  return $err;
}

/* Pure. What the Assignment tab shows: per source its set with the load of each disk (the rule of
   costrel_assign_load_of: own units, vanished ones while their copy stays, old copies of moves) and
   every unit with its disk; the shares a new source can be made of ($free: costrel_shares_free).
   Units carry the parent they were split from (to join them again) and whether they are larger
   than any disk's line (they can only be placed once split). */
function costrel_assign_view_build(array $m, array $a, array $cfg, array $free): array {
  $buf = (float)$cfg['ASSIGN_BUFFER_PCT'] / 100; $hardp = (float)$cfg['ASSIGN_HARD_PCT'] / 100;
  $out = ['ok' => true, 'buffer_pct' => (float)$cfg['ASSIGN_BUFFER_PCT'], 'hard_pct' => (float)$cfg['ASSIGN_HARD_PCT'], 'sources' => [], 'shares' => []];
  foreach ($free as $s => $depth) $out['shares'][] = ['name' => (string)$s, 'depth' => (int)$depth];
  $srcs = $m['sources'];
  uksort($srcs, static fn($x, $y) => strnatcasecmp((string)$srcs[$x]['share'], (string)$srcs[$y]['share']));
  foreach ($srcs as $sid => $src) {
    $sid = (string)$sid;
    $s = $a['sources'][$sid] ?? ['units' => [], 'split' => []];
    $set = costrel_set($m, $sid);
    [$own, $old] = costrel_assign_load_of($s['units'], $set);
    $line = []; $maxline = 0;
    foreach ($set as $id => $d) { $line[(string)$id] = (int)floor((int)$d['capacity'] * (1 - $buf)); $maxline = max($maxline, $line[(string)$id]); }
    $split = array_fill_keys($s['split'], true);
    $units = []; $count = []; $goneb = []; $unprot = ['n' => 0, 'bytes' => 0]; $moves = 0; $gone = 0; $bytes = 0;
    $names = array_map('strval', array_keys($s['units']));
    usort($names, 'costrel_unit_cmp');
    foreach ($names as $u) {
      $e = $s['units'][$u];
      $d = $e['disk'] !== null && isset($set[$e['disk']]) ? (string)$e['disk'] : null;
      if ($e['gone']) { $gone++; if ($d !== null) $goneb[$d] = ($goneb[$d] ?? 0) + $e['size']; }
      else {
        $bytes += $e['size'];
        if ($d === null) { $unprot['n']++; $unprot['bytes'] += $e['size']; }
        else $count[$d] = ($count[$d] ?? 0) + 1;
      }
      if ($e['from'] !== '') $moves++;
      $p = costrel_unit_parent($u);
      $units[] = ['unit' => $u, 'disk' => $d, 'from' => $e['from'], 'size' => $e['size'], 'grow' => max(0, $e['size'] - $e['base']),
                  'gone' => $e['gone'], 'parent' => isset($split[$p]) ? $p : '', 'big' => $maxline > 0 && $e['size'] > $maxline,
                  'excluded' => !empty($e['excluded'])];
    }
    $disks = [];
    foreach ($set as $id => $d) {
      $id = (string)$id; $cap = (int)$d['capacity'];
      $hard = (int)floor($cap * $hardp); $used = $own[$id] + $old[$id];
      $disks[] = ['id' => $id, 'label' => (string)$d['label'], 'state' => (string)$d['state'], 'capacity' => $cap, 'size' => (int)($d['size'] ?? 0),
                  'line' => $line[$id], 'hard' => $hard, 'own' => $own[$id], 'held' => $old[$id], 'gone_bytes' => $goneb[$id] ?? 0,
                  'units' => $count[$id] ?? 0, 'pct' => $cap > 0 ? round(100 * $used / $cap, 1) : 0.0,
                  'over' => $own[$id] > $hard, 'half' => $used > $line[$id] + intdiv($cap - $line[$id], 2)];
    }
    $out['sources'][] = ['id' => $sid, 'share' => (string)$src['share'], 'depth' => (int)$src['depth'], 'units_n' => count($units) - $gone, 'bytes' => $bytes,
                         'excludes' => array_values($src['excludes']),
                         'disks' => $disks, 'units' => $units, 'split' => array_values($s['split']), 'unprotected' => $unprot, 'moves' => $moves, 'gone' => $gone,
                         'need_disk' => $disks && ($unprot['n'] > 0 || in_array(true, array_column($disks, 'over'), true))];   // no disk planned yet: nothing is "full"
  }
  return $out;
}
