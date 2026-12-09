<?php
/* costrel - the journal of costrel-watch: what came, changed, moved or went in the sources since the
   watcher started (docs/KONZEPT.md, Überwachung). inotify on /mnt/user/<share> feeds
   costrel_watch_reader() through scripts/costrel-inotify; nothing is read from a disk for it.

   State: RAM /var/local/costrel/watch/journal.tsv (at most every minute), flash
   COSTREL_PLG/journal.gz (on change, at most hourly, and when the watcher stops). Format:
     #costrel-journal 1
     #meta {"since":..,"started":..,"stopped":..,"why":".."}
     w <t> <share> <path> <size> <mtime>        written (new or changed), the last state of a path
     d <t> <share> <path>                       deleted
     m <t> <share> <from> <to> <0|1>            renamed (1: a folder); to '' = moved out of the share
     #end <number of record lines>
   tab-separated, paths escaped (costrel_tsv_esc): names are byte strings, not always UTF-8.

   since = the time from which the journal is complete: the watches were set (or the last event
   overflow). Combined with an inventory scanned after `since`, or a run that began after it, the
   journal knows every change since then; before it, the next full inventory or run reconciles. */
declare(strict_types=1);
require_once __DIR__ . '/base.php';
require_once __DIR__ . '/model.php';
require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/assign.php';

const COSTREL_JOURNAL_MAGIC = '#costrel-journal 1';
const COSTREL_JOURNAL_SLACK = 120;      // a scan's time is when its find began; events are stamped when read
const COSTREL_JOURNAL_MAX   = 100000;   // paths; beyond, the oldest go and the journal is incomplete
const COSTREL_JOURNAL_RAM_SECS   = 60;
const COSTREL_JOURNAL_FLASH_SECS = 3600;
const COSTREL_JOURNAL_RECHECK_QUIET = 10;   // a new folder is listed again until unchanged this long
const COSTREL_JOURNAL_ASSIGN_RETRY = 300;   // a failed assignment of new units is tried again after this

function costrel_watch_dir(): string { return COSTREL_VAR . '/watch'; }
function costrel_journal_ram(): string { return costrel_watch_dir() . '/journal.tsv'; }
function costrel_journal_flash(): string { return COSTREL_PLG . '/journal.gz'; }

function costrel_journal_empty(): array {
  return ['since' => 0, 'started' => 0, 'stopped' => 0, 'why' => 'never', 'files' => [], 'moves' => []];
}

/* files: share => path => [op 'w'|'d', t, size, mtime]; moves: [[t, share, from, to, dir], ...] */
function costrel_journal_serialize(array $j): string {
  $meta = ['since' => (int)$j['since'], 'started' => (int)$j['started'], 'stopped' => (int)$j['stopped'], 'why' => (string)$j['why']];
  $out = [COSTREL_JOURNAL_MAGIC, '#meta ' . json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)];
  $n = 0;
  $shares = array_map('strval', array_keys($j['files']));
  sort($shares, SORT_STRING);
  foreach ($shares as $share) {
    $files = $j['files'][$share];
    $paths = array_map('strval', array_keys($files));
    sort($paths, SORT_STRING);
    $s = costrel_tsv_esc($share);
    foreach ($paths as $p) {
      [$op, $t, $size, $mtime] = $files[$p];
      $out[] = $op === 'w' ? "w\t$t\t$s\t" . costrel_tsv_esc($p) . "\t$size\t$mtime" : "d\t$t\t$s\t" . costrel_tsv_esc($p);
      $n++;
    }
  }
  foreach ($j['moves'] as [$t, $share, $from, $to, $dir]) {
    $out[] = "m\t$t\t" . costrel_tsv_esc((string)$share) . "\t" . costrel_tsv_esc((string)$from) . "\t" . costrel_tsv_esc((string)$to) . "\t" . ($dir ? 1 : 0);
    $n++;
  }
  $out[] = "#end $n";
  return implode("\n", $out) . "\n";
}

function costrel_journal_parse(string $t): ?array {
  $lines = explode("\n", rtrim($t, "\n"));
  if (($lines[0] ?? '') !== COSTREL_JOURNAL_MAGIC) return null;
  $end = array_pop($lines);
  if (!preg_match('/^#end ([0-9]+)$/', (string)$end, $m)) return null;
  $j = costrel_journal_empty();
  $n = 0;
  foreach (array_slice($lines, 1) as $l) {
    if (str_starts_with($l, '#meta ')) {
      $meta = json_decode(substr($l, 6), true);
      if (!is_array($meta)) return null;
      foreach (['since', 'started', 'stopped'] as $k) $j[$k] = (int)($meta[$k] ?? 0);
      $j['why'] = (string)($meta['why'] ?? '');
      continue;
    }
    $f = explode("\t", $l);
    if ($f[0] === 'w' && count($f) === 6 && ctype_digit($f[1]) && ctype_digit($f[4]) && preg_match('/^-?[0-9]+$/', $f[5])) {
      $j['files'][costrel_tsv_unesc($f[2])][costrel_tsv_unesc($f[3])] = ['w', (int)$f[1], (int)$f[4], (int)$f[5]];
    } elseif ($f[0] === 'd' && count($f) === 4 && ctype_digit($f[1])) {
      $j['files'][costrel_tsv_unesc($f[2])][costrel_tsv_unesc($f[3])] = ['d', (int)$f[1], 0, 0];
    } elseif ($f[0] === 'm' && count($f) === 6 && ctype_digit($f[1]) && ($f[5] === '0' || $f[5] === '1')) {
      $j['moves'][] = [(int)$f[1], costrel_tsv_unesc($f[2]), costrel_tsv_unesc($f[3]), costrel_tsv_unesc($f[4]), $f[5] === '1'];
    } else {
      return null;
    }
    $n++;
  }
  return $n === (int)$m[1] ? $j : null;
}

/* The newest readable journal: RAM, else the flash (after a reboot), else empty. */
function costrel_journal_load(): array {
  $t = @file_get_contents(costrel_journal_ram());
  if ($t !== false && ($j = costrel_journal_parse($t)) !== null) return $j;
  $z = @file_get_contents(costrel_journal_flash());
  if ($z !== false && ($t = @gzdecode($z)) !== false && ($j = costrel_journal_parse($t)) !== null) return $j;
  return costrel_journal_empty();
}

function costrel_journal_save(array $j, bool $flash): void {
  $t = costrel_journal_serialize($j);
  costrel_write_if_changed(costrel_journal_ram(), $t);
  if ($flash) costrel_write_if_changed(costrel_journal_flash(), gzencode($t, 6));
}

/* ---- events ---------------------------------------------------------------------------------- */

/* Which source share and path below it an absolute path is; null outside every root.
   $roots: share => /mnt/user/<share> */
function costrel_journal_where(array $roots, string $abs): ?array {
  $abs = rtrim($abs, '/');
  foreach ($roots as $share => $root) {
    if ($abs === $root) return [(string)$share, ''];
    if (str_starts_with($abs, "$root/")) return [(string)$share, substr($abs, strlen($root) + 1)];
  }
  return null;
}

function costrel_journal_rekey(array &$j, string $share, string $from, string $to, int $now): void {
  foreach ($j['files'][$share] ?? [] as $p => $e) {
    $p = (string)$p;
    if (!str_starts_with($p, "$from/")) continue;
    unset($j['files'][$share][$p]);
    $e[1] = $now;
    $j['files'][$share][$to . substr($p, strlen($from))] = $e;
  }
}

/* A path left the share (moved elsewhere): a file is deleted; a folder takes every file below it. */
function costrel_journal_out(array &$j, string $share, string $rel, bool $dir, int $now): void {
  if (!$dir) { $j['files'][$share][$rel] = ['d', $now, 0, 0]; return; }
  foreach ($j['files'][$share] ?? [] as $p => $e) {
    if (str_starts_with((string)$p, "$rel/")) $j['files'][$share][(string)$p] = ['d', $now, 0, 0];
  }
  $j['moves'][] = [$now, $share, $rel, '', true];
}

/* A path came into the share: a file is written; a folder's files are listed ($walk), because they
   came without events of their own (moved in, or written before the new folder was watched:
   a file closed in that moment has no CLOSE_WRITE - so the reader lists the folder again until it
   stays the same, $ctx['newdir']). */
function costrel_journal_in(array &$j, string $share, string $rel, string $abs, bool $dir, int $now, array $ctx): void {
  if (!$dir) {
    $st = ($ctx['stat'])($abs);
    if ($st !== null) $j['files'][$share][$rel] = ['w', $now, $st[0], $st[1]];
    return;
  }
  costrel_journal_list($j, $share, $rel, ($ctx['walk'])($abs), $now);
  if (isset($ctx['newdir'])) ($ctx['newdir'])($share, $rel, $abs);
}

/* A listing of a folder ([[sub path, size, mtime]]) into the journal: files it does not have yet, or
   with another size or mtime, are written now. Returns whether anything changed. */
function costrel_journal_list(array &$j, string $share, string $rel, array $list, int $now): bool {
  $changed = false;
  foreach ($list as [$sub, $size, $mtime]) {
    $p = "$rel/$sub";
    $e = $j['files'][$share][$p] ?? null;
    if ($e !== null && $e[0] === 'w' && $e[2] === $size && $e[3] === $mtime) continue;
    $j['files'][$share][$p] = ['w', $now, $size, $mtime];
    $changed = true;
  }
  return $changed;
}

/* Applies one costrel-inotify record. $hold: MOVED_FROM waiting for its MOVED_TO (cookie => [share,
   rel, dir, t]). $ctx: roots, stat(abs) -> ?[size, mtime], walk(abs) -> [[sub path, size, mtime]].
   Returns a message for the log, or ''. */
function costrel_journal_event(array &$j, array &$hold, string $events, string $cookie, string $abs, int $now, array $ctx): string {
  $ev = array_flip(explode(',', $events));
  if (isset($ev['Q_OVERFLOW'])) {
    $j['since'] = $now; $j['why'] = 'overflow';
    return 'events were lost (queue overflow): the journal is complete again from now on; the next full inventory reconciles';
  }
  $dir = isset($ev['ISDIR']);
  $where = costrel_journal_where($ctx['roots'], $abs);
  if (isset($ev['MOVED_TO']) && $cookie !== '' && $cookie !== '0' && isset($hold[$cookie])) {
    [$s0, $r0, $d0] = $hold[$cookie];
    unset($hold[$cookie]);
    if ($where === null || $where[1] === '') { costrel_journal_out($j, $s0, $r0, $d0, $now); return ''; }
    [$share, $rel] = $where;
    if ($share === $s0) {
      // what the journal knew under the new name is replaced (e.g. a deleted file renamed over)
      if ($dir) {
        foreach (array_keys($j['files'][$share] ?? []) as $p) if (str_starts_with((string)$p, "$rel/")) unset($j['files'][$share][$p]);
        costrel_journal_rekey($j, $share, $r0, $rel, $now);
      } else {
        $e = $j['files'][$share][$r0] ?? null;
        unset($j['files'][$share][$rel], $j['files'][$share][$r0]);
        if ($e !== null) { $e[1] = $now; $j['files'][$share][$rel] = $e; }
      }
      $j['moves'][] = [$now, $share, $r0, $rel, $dir];
    } else {
      costrel_journal_out($j, $s0, $r0, $d0, $now);
      costrel_journal_in($j, $share, $rel, $abs, $dir, $now, $ctx);
    }
    return '';
  }
  costrel_journal_flush_hold($j, $hold, $now, 0);
  if ($where === null || $where[1] === '') {
    return isset($ev['UNMOUNT']) ? 'the user share was unmounted' : '';
  }
  [$share, $rel] = $where;
  if (isset($ev['MOVED_FROM'])) {
    if ($cookie !== '' && $cookie !== '0') $hold[$cookie] = [$share, $rel, $dir, $now];
    else costrel_journal_out($j, $share, $rel, $dir, $now);
  } elseif (isset($ev['MOVED_TO'])) {
    costrel_journal_in($j, $share, $rel, $abs, $dir, $now, $ctx);
  } elseif (isset($ev['CREATE'])) {
    // a folder: its files written before its watch was set; a file: a hard link has no CLOSE_WRITE
    costrel_journal_in($j, $share, $rel, $abs, $dir, $now, $ctx);
  } elseif (isset($ev['CLOSE_WRITE']) && !$dir) {
    costrel_journal_in($j, $share, $rel, $abs, false, $now, $ctx);
  } elseif (isset($ev['DELETE']) && !$dir) {
    $j['files'][$share][$rel] = ['d', $now, 0, 0];
  }
  return '';
}

/* A MOVED_FROM without its MOVED_TO (older than $age seconds): moved out of the watched shares. */
function costrel_journal_flush_hold(array &$j, array &$hold, int $now, int $age): void {
  foreach ($hold as $c => [$s, $r, $d, $t]) {
    if ($now - $t < $age) continue;
    unset($hold[$c]);
    costrel_journal_out($j, $s, $r, $d, $t);
  }
}

/* Drops what nobody needs any more: older than every slot's scan (minus the slack) and than the
   start of every active disk's last complete run; shares that are no longer sources. Beyond
   COSTREL_JOURNAL_MAX paths the oldest go, and the journal is complete only from then on. */
function costrel_journal_prune(array $j, int $keepAfter, array $shares, int $now): array {
  foreach (array_keys($j['files']) as $s) if (!isset($shares[(string)$s])) unset($j['files'][$s]);
  $n = 0;
  foreach ($j['files'] as $s => $files) {
    foreach ($files as $p => $e) if ($e[1] < $keepAfter) unset($j['files'][$s][$p]);
    if (!$j['files'][$s]) unset($j['files'][$s]);
    else $n += count($j['files'][$s]);
  }
  $j['moves'] = array_values(array_filter($j['moves'], static fn($mv) => $mv[0] >= $keepAfter && isset($shares[(string)$mv[1]])));
  if ($n > COSTREL_JOURNAL_MAX) {
    $ts = [];
    foreach ($j['files'] as $files) foreach ($files as $e) $ts[] = $e[1];
    rsort($ts);
    $cut = $ts[COSTREL_JOURNAL_MAX - 1];
    foreach ($j['files'] as $s => $files) foreach ($files as $p => $e) if ($e[1] < $cut) unset($j['files'][$s][$p]);
    $j['moves'] = array_values(array_filter($j['moves'], static fn($mv) => $mv[0] >= $cut));
    $j['since'] = max((int)$j['since'], $cut, $now - 1); $j['why'] = 'full';
  }
  return $j;
}

/* The oldest time the journal must still cover: every slot's last scan (minus the slack) and the
   start of every active disk's last complete run. */
function costrel_journal_keep_after(array $g, array $m): int {
  $t = PHP_INT_MAX;
  foreach (array_keys($g['slots']) as $slot) $t = min($t, costrel_inv_scanned_at($g, (string)$slot) - COSTREL_JOURNAL_SLACK);
  foreach ($m['disks'] as $d) {
    // a disk that never had a complete run needs everything anyway, not the journal
    if (($d['state'] ?? '') !== 'active' || (int)($d['last_run']['synced'] ?? 0) === 0) continue;
    $t = min($t, (int)$d['last_run']['synced']);
  }
  return $t === PHP_INT_MAX ? 0 : max(0, $t);
}

/* ---- reading it ------------------------------------------------------------------------------- */

/* Pure. Where an inventory path is after the journal's moves later than $after, and whether the
   journal saw it go: [path, entry or null, gone]. */
function costrel_journal_resolve(array $j, string $share, string $path, int $after): array {
  foreach ($j['moves'] as [$t, $s, $from, $to, $dir]) {
    if ($t <= $after || (string)$s !== $share) continue;
    if ($dir) {
      if (!str_starts_with($path, "$from/")) continue;
      if ($to === '') return [$path, null, true];
      $path = $to . substr($path, strlen($from));
    } elseif ($path === $from) {
      $path = (string)$to;
    }
  }
  $e = $j['files'][$share][$path] ?? null;
  if ($e !== null && $e[1] <= $after) $e = null;
  return [$path, $e, $e !== null && $e[0] === 'd'];
}

/* Pure. The moves of one share from $after on (inclusive: a replay is harmless, a missed one is
   not), in order. */
function costrel_journal_moves(array $j, string $share, int $after): array {
  return array_values(array_filter($j['moves'], static fn($mv) => (string)$mv[1] === $share && (int)$mv[0] >= $after));
}

/* Pure. Where a path is after $moves (one share's, in order): a folder move takes everything below
   it, a file move only that file; $dir: the path is a folder (file moves never apply). null: it
   left the share. */
function costrel_journal_forward(array $moves, string $path, bool $dir = false): ?string {
  foreach ($moves as [$t, $s, $from, $to, $isdir]) {
    $from = (string)$from; $to = (string)$to;
    if ($isdir) {
      if ($path !== $from && !str_starts_with($path, "$from/")) continue;
    } elseif ($dir || $path !== $from) {
      continue;
    }
    if ($to === '') return null;
    $path = $to . substr($path, strlen($from));
  }
  return $path;
}

/* The inventory's files of one share as the journal knows them now: each under the name it has
   after the moves later than its slot's scan (minus the slack), without the ones it saw deleted,
   with the size of a later write. Rows [path, size, mtime, used]. Reads the scan times (RAM). */
function costrel_journal_inv_rows(array $g, array $j, string $share): array {
  $jj = ['moves' => costrel_journal_moves($j, $share, 0), 'files' => [$share => $j['files'][$share] ?? []]];
  $plain = !$jj['moves'] && !$jj['files'][$share];
  $rows = [];
  foreach ($g['rows'] as $slot => $list) {
    $after = costrel_inv_scanned_at($g, (string)$slot) - COSTREL_JOURNAL_SLACK;
    foreach ($list as [$sh, $path, $size, $mtime, $used]) {
      if ((string)$sh !== $share) continue;
      $path = (string)$path;
      if ($plain) { $rows[] = [$path, $size, $mtime, $used]; continue; }
      [$p, $e, $gone] = costrel_journal_resolve($jj, $share, $path, $after);
      if ($gone) continue;
      if ($e !== null && $e[0] === 'w') { $size = $e[2]; $mtime = $e[3]; $used = intdiv($size + 4095, 4096) * 4096; }
      $rows[] = [$p, $size, $mtime, $used];
    }
  }
  return $rows;
}

/* Pure. The units the journal knows of that the inventory does not (new since the last scan), with
   their size so far: unit => ['used' => bytes, 'last' => t]. Sizes rounded up to 4 KiB (used). */
function costrel_journal_units(array $j, string $share, int $depth, array $split, array $known, ?array $excl = null): array {
  $u = [];
  $excl = $excl ?? costrel_excl_empty();
  foreach ($j['files'][$share] ?? [] as $p => [$op, $t, $size]) {
    if ($op !== 'w' || costrel_excl_path($excl, (string)$p)) continue;
    $k = costrel_unit_of((string)$p, $depth, $split);
    if (isset($known[$k])) continue;
    $u[$k] = $u[$k] ?? ['used' => 0, 'last' => 0];
    $u[$k]['used'] += intdiv($size + 4095, 4096) * 4096;
    $u[$k]['last'] = max($u[$k]['last'], $t);
  }
  return $u;
}

/* Is a move of the journal entirely in excluded paths? ('' = moved out of the share) */
function costrel_journal_move_excluded(array $excl, string $from, string $to, bool $dir): bool {
  return costrel_excl_path($excl, $from, $dir) && ($to === '' || costrel_excl_path($excl, $to, $dir));
}

/* The unit of a journal path; a folder of a move counts as the unit its files belong to. */
function costrel_journal_unit(string $path, bool $dir, int $depth, array $split): string {
  return costrel_unit_of($dir ? "$path/x" : $path, $depth, $split);
}

/* Pure. The units the journal saw anything in after $after (written, deleted; both ends of a move):
   unit => true. What a fast run looks at (run.php). Excluded paths do not count (a move only when
   both ends are excluded). */
function costrel_journal_touched(array $j, string $share, int $depth, array $split, int $after, ?array $excl = null): array {
  $o = [];
  $excl = $excl ?? costrel_excl_empty();
  foreach ($j['files'][$share] ?? [] as $p => [$op, $t]) {
    if ((int)$t > $after && !costrel_excl_path($excl, (string)$p)) $o[costrel_unit_of((string)$p, $depth, $split)] = true;
  }
  foreach ($j['moves'] as [$t, $s, $from, $to, $dir]) {
    if ((string)$s !== $share || (int)$t <= $after || costrel_journal_move_excluded($excl, (string)$from, (string)$to, (bool)$dir)) continue;
    $o[costrel_journal_unit((string)$from, (bool)$dir, $depth, $split)] = true;
    if ($to !== '') $o[costrel_journal_unit((string)$to, (bool)$dir, $depth, $split)] = true;
  }
  return $o;
}

/* Pure. Pending per cold disk ("ausstehend"): the units assigned to it with changes after the start
   of its last complete run (last_run.synced). $alive: the watcher runs now. A unit counts once it
   has been quiet for $quiet seconds (a copy in progress is shown as busy, not counted). */
function costrel_journal_pending(array $j, bool $alive, array $m, array $assign, array $g, int $now, int $quiet): array {
  $out = ['running' => $alive, 'since' => (int)$j['since'], 'why' => (string)$j['why'], 'disks' => [], 'unassigned' => []];
  foreach ($m['sources'] as $sid => $src) {
    $sid = (string)$sid; $share = (string)$src['share']; $depth = (int)$src['depth'];
    $a = $assign['sources'][$sid] ?? ['units' => [], 'split' => []];
    $split = array_fill_keys($a['split'], true);
    $excl = costrel_excl_of($src);
    $inv = costrel_inv_units($g, [$share => $depth], [$share => $split], [$share => $excl])[$share] ?? [];
    $set = array_filter(costrel_set($m, $sid), static fn($d) => $d['state'] === 'active');
    $base = [];
    foreach ($set as $id => $d) $base[(string)$id] = (int)($d['last_run']['synced'] ?? 0);
    $agg = [];   // disk ('' unassigned) => unit => row
    $add = static function (string $unit, string $what, int $t, int $size) use (&$agg, $a, $base) {
      $e = $a['units'][$unit] ?? null;
      $d = $e !== null && $e['disk'] !== null && isset($base[$e['disk']]) ? (string)$e['disk'] : '';
      if ($d !== '' && $t <= $base[$d]) return;
      $r = &$agg[$d][$unit];
      $r = $r ?? ['unit' => $unit, 'files' => 0, 'deleted' => 0, 'moved' => 0, 'bytes' => 0, 'last' => 0];
      $r[$what]++; $r['last'] = max($r['last'], $t);
      if ($what === 'files') $r['bytes'] += $size;
      unset($r);
    };
    foreach ($j['files'][$share] ?? [] as $p => [$op, $t, $size]) {
      if (costrel_excl_path($excl, (string)$p)) continue;    // excluded: never pending
      $add(costrel_unit_of((string)$p, $depth, $split), $op === 'w' ? 'files' : 'deleted', $t, $size);
    }
    foreach ($j['moves'] as [$t, $s, $from, $to, $dir]) {
      if ((string)$s !== $share || costrel_journal_move_excluded($excl, (string)$from, (string)$to, (bool)$dir)) continue;
      $uf = costrel_journal_unit((string)$from, $dir, $depth, $split);
      $add($uf, 'moved', $t, 0);
      if ($to !== '' && ($ut = costrel_journal_unit((string)$to, $dir, $depth, $split)) !== $uf) $add($ut, 'moved', $t, 0);
    }
    foreach ($set as $id => $d) {
      $id = (string)$id;
      $rows = $agg[$id] ?? [];
      uksort($rows, 'costrel_unit_cmp');
      $x = ['disk' => $id, 'label' => (string)$d['label'], 'source' => $sid, 'share' => $share, 'base' => $base[$id],
            'never' => $base[$id] === 0, 'complete' => $alive && $base[$id] > 0 && (int)$j['since'] > 0 && (int)$j['since'] <= $base[$id],
            'new' => 0, 'changed' => 0, 'bytes' => 0, 'busy' => 0, 'units' => [],
            'excl_changed' => $base[$id] > 0 && (int)($src['excl_at'] ?? 0) >= $base[$id]];
      foreach ($rows as $u => $r) {
        $e = $a['units'][(string)$u] ?? null;
        // new: not on this disk at its last run (placed or moved here since, or not scanned yet)
        $r['kind'] = $r['files'] > 0 && (!isset($inv[(string)$u]) || ($e !== null && $e['since'] > $base[$id])) ? 'new' : 'changed';
        if ($r['kind'] === 'new' && isset($inv[(string)$u])) $r['bytes'] = max($r['bytes'], (int)$inv[(string)$u]['size']);
        $r['busy'] = $r['last'] > $now - $quiet;
        if ($r['busy']) $x['busy']++;
        else { $x[$r['kind']]++; $x['bytes'] += $r['bytes']; }
        $x['units'][] = $r;
      }
      $out['disks'][] = $x;
    }
    $rows = $agg[''] ?? [];
    uksort($rows, 'costrel_unit_cmp');
    foreach ($rows as $r) {
      if ($r['files'] === 0) continue;    // deletions of units nobody holds
      $e = $a['units'][$r['unit']] ?? null;
      $planned = $e !== null && $e['disk'] !== null ? (string)($m['disks'][$e['disk']]['label'] ?? '') : '';
      $out['unassigned'][] = ['share' => $share, 'planned' => $planned, 'busy' => $r['last'] > $now - $quiet] + $r;
    }
  }
  return $out;
}

/* ---- the watcher ------------------------------------------------------------------------------ */

function costrel_watch_pid_alive(string $file, string $match): int {
  $pid = (int)trim((string)@file_get_contents($file));
  if ($pid <= 1) return 0;
  $cmd = (string)@file_get_contents("/proc/$pid/cmdline");
  return str_contains($cmd, $match) ? $pid : 0;
}
function costrel_watch_alive(): bool {
  return costrel_watch_pid_alive(costrel_watch_dir() . '/daemon.pid', 'costrel-watch') > 0;
}

/* The reader writes the journal to the RAM once a minute. Whoever acts on it now (an assignment, a
   run, a plan) asks it to write at once and waits until it did, at most $wait seconds: a run
   right after a rename must see the rename. No reader (or the reader itself): nothing to wait for.
   Returns whether the journal is current. */
function costrel_watch_flush(int $wait = 10): bool {
  if (!empty($GLOBALS['costrel_reader'])) return true;
  $dir = costrel_watch_dir();
  if (costrel_watch_pid_alive("$dir/reader.pid", 'watch-journal') === 0) return true;
  $req = "$dir/flush.req";
  if (!@touch($req)) return false;
  $end = microtime(true) + $wait;
  while (microtime(true) < $end) {
    clearstatcache(true, $req);
    if (!is_file($req)) return true;
    usleep(100000);
  }
  return false;
}

/* watch-check: may the watcher start now? Array started, the source shares there; without $now
   every array disk that holds source files must be spinning: setting the watches reads every
   folder, and with a cold cache that wakes the disks (ANNAHMEN, A10). Returns
   {ok, why, roots: [share => path], watches}. */
function costrel_watch_check(bool $now, ?array $array = null): array {
  $array = $array ?? costrel_array_read();
  $r = ['ok' => false, 'why' => '', 'roots' => [], 'watches' => 0, 'asleep' => []];
  if ($array['md_state'] !== 'STARTED') { $r['why'] = 'the array is not started'; return $r; }
  $shares = costrel_source_shares();
  if (!$shares) { $r['why'] = 'no sources configured'; return $r; }
  [$g] = costrel_inv_latest($array, false);
  $dirs = [];
  $have = [];
  foreach ($g['rows'] as $slot => $rows) {
    foreach ($rows as [$share, $path]) {
      if (!isset($shares[$share])) continue;
      $have[(string)$slot] = true;
      for ($d = dirname((string)$path); $d !== '.' && $d !== '/' && !isset($dirs["$share\0$d"]); $d = dirname($d)) $dirs["$share\0$d"] = true;
    }
  }
  if (!$now) {
    foreach ($array['disks'] as $slot => $d) {
      if (!isset($have[(string)$slot]) && $g['created']) continue;     // holds no source files
      if ($d['spundown']) $r['asleep'][] = (string)$slot;
    }
    if ($r['asleep']) { $r['why'] = 'waiting until every disk with source files runs (' . implode(', ', $r['asleep']) . ' asleep): setting the watches would wake them; --now starts anyway'; return $r; }
  }
  // only now /mnt/user: the disks that hold the shares run (or --now)
  foreach (array_keys($shares) as $s) if (is_dir("/mnt/user/$s")) $r['roots'][(string)$s] = "/mnt/user/$s";
  if (!$r['roots']) { $r['why'] = 'none of the source shares exists'; return $r; }
  $r['watches'] = count($dirs) + count($r['roots']);
  $r['ok'] = true;
  return $r;
}

/* The mount id of /mnt/user ('' when it is not a mount): read from /proc, it touches no disk. */
function costrel_watch_mount(string $mountinfo = '/proc/self/mountinfo'): string {
  foreach (explode("\n", (string)@file_get_contents($mountinfo)) as $l) {
    $f = explode(' ', $l);
    if (($f[4] ?? '') === '/mnt/user') return $f[0];
  }
  return '';
}

function costrel_watch_log(string $msg): void {
  fwrite(STDERR, date('Y-m-d H:i:s') . ' [' . getmypid() . "] watch: $msg\n");
  if (function_exists('syslog')) { @openlog('costrel', 0, LOG_USER); @syslog(LOG_INFO, "watch: $msg"); }
}

/* The units the journal has that the assignment does not, quiet for $quiet seconds: written ones,
   and folders moved to a name the assignment does not know (a renamed unit: its entry follows).
   ["sid\0unit" => true]. */
function costrel_watch_unplaced(array $j, array $m, array $assign, int $now, int $quiet): array {
  $o = [];
  foreach ($m['sources'] as $sid => $src) {
    $a = $assign['sources'][(string)$sid] ?? ['units' => [], 'split' => []];
    $share = (string)$src['share']; $depth = (int)$src['depth']; $split = array_fill_keys($a['split'], true);
    $excl = costrel_excl_of($src);
    $units = costrel_journal_units($j, $share, $depth, $split, $a['units'], $excl);
    foreach ($units as $u => $x) if ($x['last'] <= $now - $quiet) $o["$sid\0$u"] = true;
    foreach ($j['moves'] as [$t, $s, $from, $to, $dir]) {
      if (!$dir || (string)$s !== $share || $to === '' || $t > $now - $quiet || costrel_excl_path($excl, (string)$to, true)) continue;
      $u = costrel_journal_unit((string)$to, true, $depth, $split);
      if (!isset($a['units'][$u])) $o["$sid\0$u"] = true;
    }
  }
  return $o;
}

/* Pure. Which unplaced units ($unplaced, costrel_watch_unplaced) the reader assigns now: those it
   has not tried yet. $tried keeps only the units still unplaced, so a unit placed meanwhile (or
   gone from the journal) is tried again when it comes back: deleted, its entry dropped after the
   grace period, and made anew while the watcher still runs. */
function costrel_watch_due(array $unplaced, array &$tried): array {
  $tried = array_intersect_key($tried, $unplaced);
  return array_diff_key($unplaced, $tried);
}

/* watch-journal: the long-running reader behind costrel-inotify (stdin: NUL-separated records of
   events, cookie, path). $errFile: its stderr ("Watches established."). Returns the exit code: 0
   after a clean end of input (the watcher was stopped, or the array), 1 when the watches failed. */
function costrel_watch_reader(string $errFile, $in = STDIN): int {
  ini_set('memory_limit', '1024M');
  $GLOBALS['costrel_reader'] = true;   // its own assignments do not ask it to flush
  $j = costrel_journal_load();
  $roots = [];
  foreach (array_keys(costrel_source_shares()) as $s) $roots[(string)$s] = "/mnt/user/$s";
  $ctx = [
    'roots' => $roots,
    'stat' => static function (string $abs): ?array {
      clearstatcache(true, $abs);
      if (is_link($abs) || !is_file($abs)) return null;
      $st = @stat($abs);
      return $st === false ? null : [(int)$st['size'], (int)$st['mtime']];
    },
    'walk' => static function (string $abs): array {
      $o = [];
      if (!is_dir($abs) || is_link($abs)) return $o;
      try {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($abs, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($it as $f) {
          if ($f->isLink() || !$f->isFile()) continue;
          $o[] = [substr($f->getPathname(), strlen($abs) + 1), (int)$f->getSize(), (int)$f->getMTime()];
        }
      } catch (Throwable $t) {
        // a folder that went away meanwhile: what was listed counts
      }
      return $o;
    },
  ];
  // new folders are listed again until they stay the same for RECHECK_QUIET seconds
  $recheck = [];   // abs => [share, rel, last change]
  $ctx['newdir'] = static function (string $share, string $rel, string $abs) use (&$recheck): void {
    $recheck[$abs] = [$share, $rel, time()];
  };
  $lastRecheck = 0;
  $cfg = costrel_cfg();
  $quiet = (int)$cfg['WATCH_QUIET_MIN'] * 60;
  // seconds between RAM writes and between assignments (the suite shortens it)
  $tick = (int)(getenv('COSTREL_WATCH_TICK') ?: COSTREL_JOURNAL_RAM_SECS);
  $retry = (int)(getenv('COSTREL_WATCH_ASSIGN_RETRY') ?: COSTREL_JOURNAL_ASSIGN_RETRY);
  $hold = []; $buf = ''; $rec = [];
  $established = false; $dirty = true;
  $lastRam = 0; $lastFlash = time(); $lastPrune = 0; $lastAssign = 0; $tried = [];
  // incomplete until the watches are set: what happened while no watcher ran is not in it
  $j['since'] = 0; $j['started'] = 0; $j['stopped'] = 0; $j['why'] = 'starting';
  costrel_journal_save($j, false);
  // the array stopping ends the watcher (event/unmounting_disks; this check if that did not run):
  // its watches would stay on the old /mnt/user and see nothing after the next start
  $mount = costrel_watch_mount(); $lastArray = time(); $end = 'stopped';
  $flushReq = costrel_watch_dir() . '/flush.req';
  @unlink($flushReq);
  file_put_contents(costrel_watch_dir() . '/reader.pid', getmypid() . "\n");
  costrel_watch_log('setting the watches on ' . implode(', ', array_values($roots)));
  stream_set_blocking($in, false);
  while (true) {
    $r = [$in]; $w = null; $e = null;
    $n = @stream_select($r, $w, $e, 1);
    $now = time();
    if ($n > 0) {
      $chunk = fread($in, 262144);
      if ($chunk === false || ($chunk === '' && feof($in))) break;
      $buf .= $chunk;
      $pos = 0;
      while (($p = strpos($buf, "\0", $pos)) !== false) {
        $rec[] = substr($buf, $pos, $p - $pos);
        $pos = $p + 1;
        if (count($rec) === 3) {
          $msg = costrel_journal_event($j, $hold, $rec[0], $rec[1], $rec[2], $now, $ctx);
          if ($msg !== '') { costrel_watch_log($msg); $lastRam = 0; }   // the status shows it at once
          $rec = []; $dirty = true;
        }
      }
      $buf = substr($buf, $pos);
    } elseif ($n === 0 && feof($in)) {
      break;
    }
    if (!$established && str_contains((string)@file_get_contents($errFile), 'Watches established')) {
      $established = true;
      $j['since'] = $j['started'] = $now; $j['why'] = 'start'; $dirty = true; $lastRam = 0;
      costrel_watch_log('watching; the journal is complete from now on');
    }
    if ($hold) { costrel_journal_flush_hold($j, $hold, $now, 2); $dirty = true; }
    // asked to write now (costrel_watch_flush): once the pipe is drained and no half of a move is
    // held, or after 3 s in a stream of events
    clearstatcache(true, $flushReq);
    if (is_file($flushReq) && (($n === 0 && !$hold) || $now - (int)@filemtime($flushReq) >= 3)) {
      try {
        costrel_journal_save($j, false);
        $lastRam = $now; $dirty = false;
      } catch (Throwable $t) {
        costrel_watch_log('journal: ' . $t->getMessage());
      }
      @unlink($flushReq);
    }
    if ($recheck && $now - $lastRecheck >= 2) {
      $lastRecheck = $now;
      foreach ($recheck as $abs => [$share, $rel, $t]) {
        if (!is_dir($abs)) { unset($recheck[$abs]); continue; }   // renamed or gone: its events tell
        if (costrel_journal_list($j, $share, $rel, ($ctx['walk'])($abs), $now)) { $recheck[$abs][2] = $now; $dirty = true; }
        elseif ($now - $t >= COSTREL_JOURNAL_RECHECK_QUIET) unset($recheck[$abs]);
      }
    }
    if (!$established) continue;
    if ($now - $lastArray >= 5) {
      $lastArray = $now;
      if (costrel_array_read()['md_state'] !== 'STARTED' || costrel_watch_mount() !== $mount) {
        costrel_watch_log('the array stops: the watcher ends');
        $end = 'array';
        break;
      }
    }
    try {
      if ($now - $lastPrune >= COSTREL_JOURNAL_FLASH_SECS) {
        $lastPrune = $now;
        [$g] = costrel_inv_latest(null, false);
        if ($g['created']) $j = costrel_journal_prune($j, costrel_journal_keep_after($g, costrel_model()), array_flip(array_keys($roots)), $now);
        $dirty = true;
      }
      if ($dirty && $now - $lastRam >= $tick) {
        $flash = $now - $lastFlash >= COSTREL_JOURNAL_FLASH_SECS;
        costrel_journal_save($j, $flash);
        $lastRam = $now; $dirty = false;
        if ($flash) $lastFlash = $now;
      }
      // new units get their cold disk right away (KONZEPT: "Sofort zugeordnet")
      if ($now - $lastAssign >= $tick) {
        $lastAssign = $now;
        $new = costrel_watch_due(costrel_watch_unplaced($j, costrel_model(), costrel_assign_load(), $now, $quiet), $tried);
        if ($new) {
          $tried += $new;
          costrel_journal_save($j, false); $lastRam = $now; $dirty = false;
          [$rep, $err] = costrel_assign_run(false, $now, false);
          if ($err) {
            costrel_watch_log('assignment: ' . $err[0]);
            $tried = array_diff_key($tried, $new);
            $lastAssign = $now + $retry - $tick;
          }
          foreach ($rep ?? [] as $sr) {
            $labels = array_column($sr['disks'] ?? [], 'label', 'id');
            foreach ($sr['renamed'] ?? [] as $rn) costrel_watch_log("assign: $sr[share]: " . costrel_tsv_esc((string)$rn['from']) . ' renamed to ' . costrel_tsv_esc((string)$rn['to']) . ' (' . $rn['how'] . '): it keeps its cold disk');
            foreach ($sr['placed'] ?? [] as $pl) costrel_watch_log("assign: $sr[share]: " . costrel_tsv_esc((string)$pl['unit']) . ' -> ' . ($labels[$pl['disk']] ?? $pl['disk']));
            foreach ($sr['unprotected'] ?? [] as $u) costrel_watch_log("assign: $sr[share]: " . costrel_tsv_esc((string)$u) . ' is unprotected');
          }
        }
      }
    } catch (Throwable $t) {
      costrel_watch_log('journal: ' . $t->getMessage());
    }
  }
  $now = time();
  costrel_journal_flush_hold($j, $hold, $now, 0);
  $ok = $established;
  if (!$ok) {
    $err = trim(preg_replace('/\s+/', ' ', (string)@file_get_contents($errFile)));
    costrel_watch_log('the watches could not be set: ' . ($err !== '' ? $err : 'no message'));
  }
  $j['stopped'] = $now; $j['why'] = $ok ? $end : 'failed';
  try {
    costrel_journal_save($j, true);
  } catch (Throwable $t) {
    costrel_watch_log('journal: ' . $t->getMessage());
    return 1;
  } finally {
    @unlink(costrel_watch_dir() . '/reader.pid');
    @unlink($flushReq);
  }
  costrel_watch_log($ok ? 'stopped; the journal is on the flash' : 'not watching');
  return $ok ? 0 : 1;
}

/* watch-status: the watcher, the journal and what is pending per cold disk. */
function costrel_watch_status(?int $now = null): array {
  $now = $now ?? time();
  $j = costrel_journal_load();
  $alive = costrel_watch_alive();
  $m = costrel_model();
  [$g] = costrel_inv_latest(null, false);   // the status is asked often: it wakes no disk
  $p = costrel_journal_pending($j, $alive, $m, costrel_assign_load(), $g, $now, (int)costrel_cfg()['WATCH_QUIET_MIN'] * 60);
  // complete for a restore plan: every slot's scan lies within the journal
  $minScan = PHP_INT_MAX;
  foreach (array_keys($g['slots']) as $slot) $minScan = min($minScan, costrel_inv_scanned_at($g, (string)$slot));
  $p['complete'] = $alive && $j['since'] > 0 && $minScan !== PHP_INT_MAX && $j['since'] <= $minScan;
  $p['started'] = (int)$j['started']; $p['stopped'] = (int)$j['stopped'];
  $p['paths'] = array_sum(array_map('count', $j['files'])); $p['moves'] = count($j['moves']);
  return $p;
}
