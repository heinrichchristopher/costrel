<?php
/* costrel - array inventory: which file of a source lies on which array disk.

   A generation is the complete inventory of all slots, one gzip'd TSV:
     #costrel-array-inventory 1
     #created <epoch>
     #slot <slot> <disk id> <scanned epoch> <files> <bytes used>      (one line per slot)
     <slot> <share> <path> <size> <mtime> <bytes used>                 (one line per file)
     #end <number of file lines>
   tab-separated, paths escaped (costrel_tsv_esc). A slot is rescanned on its own (only while the
   disk runs anyway); the new generation is the newest one with that slot's lines replaced, and is
   written only when something changed. Copies: the flash (always current, newest N) and every
   array disk under /mnt/diskN/costrel/inventory/ (written only while that disk runs; daily/weekly
   generations). Disk copies carry the slot in their name: /mnt/user/costrel shows same-named files
   of several disks only once (preflight, A6) - Costrel itself reads them only via /mnt/diskN. */
declare(strict_types=1);
require_once __DIR__ . '/base.php';
require_once __DIR__ . '/array.php';
require_once __DIR__ . '/model.php';

const COSTREL_INV_MAGIC = '#costrel-array-inventory 1';

function costrel_inv_flash_dir(): string { return COSTREL_PLG . '/inventory/array'; }
function costrel_inv_disk_dir(string $mountpoint): string { return $mountpoint . '/' . COSTREL_SHARE . '/inventory'; }

/* The unit a file belongs to: its folder at the source's depth. Loose files above that depth form
   one unit per folder, written with a trailing slash ("Filme/" = the loose files in Filme, "/" =
   those in the share root): a real path never ends with a slash, so the key cannot clash.
   $split (unit => true): units divided one level deeper (a unit larger than a disk); a split unit's
   own loose files become "<unit>/". */
function costrel_unit_of(string $path, int $depth, array $split = []): string {
  $parts = explode('/', $path);
  $n = count($parts);
  while ($split && $n > $depth && isset($split[implode('/', array_slice($parts, 0, $depth))])) $depth++;
  if ($n > $depth) return implode('/', array_slice($parts, 0, $depth));
  return $n === 1 ? '/' : implode('/', array_slice($parts, 0, $n - 1)) . '/';
}

/* find output -> rows. Records are NUL-terminated `%H\t%s\t%T@\t%b\t%P` (start dir, size, mtime,
   512-byte blocks, path below the start dir); the share is the start dir's last component.
   Returns [rows, errors]; rows are [share, path, size, mtime, used], sorted. */
function costrel_inv_ingest(string $data, array $shares): array {
  $rows = []; $err = [];
  foreach (explode("\0", $data) as $rec) {
    if ($rec === '') continue;
    $f = explode("\t", $rec, 5);
    if (count($f) !== 5 || $f[4] === '' || !ctype_digit($f[1]) || !ctype_digit($f[3]) || !is_numeric($f[2])) { $err[] = 'unreadable find record'; continue; }
    $share = basename($f[0]);
    if (!isset($shares[$share])) { $err[] = "find record outside the sources: $share"; continue; }
    $rows[] = [$share, $f[4], (int)$f[1], (int)floor((float)$f[2]), (int)$f[3] * 512];
  }
  usort($rows, static fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
  return [$rows, $err];
}

function costrel_inv_empty(): array { return ['created' => 0, 'slots' => [], 'rows' => []]; }

function costrel_inv_serialize(array $g): string {
  $o = [COSTREL_INV_MAGIC, '#created ' . (int)$g['created']];
  ksort($g['slots'], SORT_NATURAL);
  foreach ($g['slots'] as $slot => $s) {
    $o[] = "#slot\t$slot\t" . costrel_tsv_esc((string)$s['id']) . "\t" . (int)$s['scanned'] . "\t" . (int)$s['files'] . "\t" . (int)$s['bytes'];
  }
  $n = 0;
  foreach ($g['slots'] as $slot => $_) {
    foreach ($g['rows'][$slot] ?? [] as $r) {
      $o[] = "$slot\t" . costrel_tsv_esc($r[0]) . "\t" . costrel_tsv_esc($r[1]) . "\t$r[2]\t$r[3]\t$r[4]";
      $n++;
    }
  }
  $o[] = "#end $n";
  return implode("\n", $o) . "\n";
}

/* null unless the text is a complete generation (magic, every line well-formed, #end count). */
function costrel_inv_parse(string $t): ?array {
  $lines = explode("\n", rtrim($t, "\n"));
  if (($lines[0] ?? '') !== COSTREL_INV_MAGIC || !preg_match('/^#created (\d+)$/', $lines[1] ?? '', $m)) return null;
  $g = ['created' => (int)$m[1], 'slots' => [], 'rows' => []];
  $end = array_pop($lines);
  if (!preg_match('/^#end (\d+)$/', (string)$end, $e)) return null;
  $n = 0;
  for ($i = 2, $c = count($lines); $i < $c; $i++) {
    $f = explode("\t", $lines[$i]);
    if ($f[0] === '#slot') {
      if (count($f) !== 6) return null;
      $g['slots'][$f[1]] = ['id' => costrel_tsv_unesc($f[2]), 'scanned' => (int)$f[3], 'files' => (int)$f[4], 'bytes' => (int)$f[5]];
      $g['rows'][$f[1]] = [];
      continue;
    }
    if (count($f) !== 6 || !isset($g['slots'][$f[0]])) return null;
    $g['rows'][$f[0]][] = [costrel_tsv_unesc($f[1]), costrel_tsv_unesc($f[2]), (int)$f[3], (int)$f[4], (int)$f[5]];
    $n++;
  }
  return $n === (int)$e[1] ? $g : null;
}

function costrel_inv_load(string $path): ?array {
  $z = @file_get_contents($path);
  if ($z === false) return null;
  $t = @gzdecode($z);
  return $t === false ? null : costrel_inv_parse($t);
}

/* Generation file name: UTC time, so a DST change cannot reorder them. Disk copies add the slot. */
function costrel_inv_name(int $created, string $slot = ''): string {
  return 'array-' . gmdate('Ymd\THis\Z', $created) . ($slot !== '' ? "-$slot" : '') . '.tsv.gz';
}
function costrel_inv_name_time(string $name): ?int {
  if (!preg_match('/^array-(\d{8}T\d{6}Z)(-disk[1-9][0-9]*)?\.tsv\.gz$/', $name, $m)) return null;
  $d = DateTime::createFromFormat('Ymd\THis\Z', $m[1], new DateTimeZone('UTC'));
  return $d ? $d->getTimestamp() : null;
}

/* Every copy that can be read now: the flash and the mounted array disks. Newest first.
   $wake false: no disk that sleeps (the watcher and its status read the inventory unasked; the flash
   holds the newest generation first, the disks only its copies). */
function costrel_inv_candidates(?array $array = null, bool $wake = true): array {
  $dirs = [costrel_inv_flash_dir()];
  foreach (($array ?? costrel_array_read())['disks'] as $d) {
    if ($d['fs_status'] === 'Mounted' && ($wake || !$d['spundown'])) $dirs[] = costrel_inv_disk_dir($d['mountpoint']);
  }
  $c = [];
  foreach ($dirs as $dir) {
    foreach (@scandir($dir) ?: [] as $n) {
      $t = costrel_inv_name_time($n);
      if ($t !== null) $c[] = ['path' => "$dir/$n", 'time' => $t];
    }
  }
  usort($c, static fn($a, $b) => [$b['time'], $a['path']] <=> [$a['time'], $b['path']]);
  return $c;
}

/* The newest complete generation of all reachable copies, and where it came from. */
function costrel_inv_latest(?array $array = null, bool $wake = true): array {
  foreach (costrel_inv_candidates($array, $wake) as $c) {
    if (($g = costrel_inv_load($c['path'])) !== null) return [$g, $c['path']];
  }
  return [costrel_inv_empty(), ''];
}

/* slot => [id, files] for costrel_array_check() */
function costrel_inv_known(array $g): array {
  $k = [];
  foreach ($g['slots'] as $slot => $s) $k[$slot] = ['id' => $s['id'], 'files' => $s['files']];
  return $k;
}

/* RAM record of the last scan per slot (a scan that changed nothing writes no generation). */
function costrel_inv_scans(): array {
  $j = json_decode((string)@file_get_contents(COSTREL_VAR . '/inventory-scans.json'), true);
  return is_array($j) ? $j : [];
}
function costrel_inv_scanned_at(array $g, string $slot): int {
  return max((int)(costrel_inv_scans()[$slot] ?? 0), (int)($g['slots'][$slot]['scanned'] ?? 0));
}

/* The array check with the newest inventory's knowledge. $accept: slots whose present disk is
   taken as the one the inventory knows (the end of a restore: the new disk becomes "diskN"). */
function costrel_inv_array_check(?array $array = null, ?array $g = null, array $accept = []): array {
  $array = $array ?? costrel_array_read();
  $g = $g ?? costrel_inv_latest($array)[0];
  $known = costrel_inv_known($g);
  foreach ($accept as $s) {
    if (($array['disks'][$s]['id'] ?? '') !== '') $known[$s] = ['id' => $array['disks'][$s]['id'], 'files' => 0];
  }
  return costrel_array_check($array, $known, costrel_model()['retired_slots'], array_values(array_diff(costrel_restore_slots(), $accept)));
}

/* Which slots to scan now: mounted, spinning (a scan never wakes a disk) and older than
   INVENTORY_MAX_AGE_H. $all: every mounted disk regardless of age; $force: also sleeping ones.
   Refused (errors) unless the array check passes: scanning a replaced, empty disk would record
   "nothing there" and push out what the inventory knows about the failed disk.
   $accept (only costrel-restore finish): those slots' new disks are taken, and always scanned. */
function costrel_inv_plan(bool $all = false, bool $force = false, array $only = [], ?int $now = null, array $accept = []): array {
  $now = $now ?? time();
  $array = costrel_array_read();
  [$g] = costrel_inv_latest($array);
  $chk = costrel_inv_array_check($array, $g, $accept);
  if (!$chk['ok']) return [[], array_column($chk['problems'], 'msg') ?: ["the array is $chk[stage]"]];
  $max = (int)costrel_cfg()['INVENTORY_MAX_AGE_H'] * 3600;
  $plan = [];
  foreach ($array['disks'] as $slot => $d) {
    $slot = (string)$slot;
    if (in_array($slot, $accept, true)) { $plan[$slot] = $d['mountpoint']; continue; }
    if ($only && !in_array($slot, $only, true)) continue;
    if ($d['spundown'] && !$force) continue;
    if (!$all && !$force && $now - costrel_inv_scanned_at($g, $slot) < $max) continue;
    $plan[$slot] = $d['mountpoint'];
  }
  return [$plan, []];
}

/* Records the scans of one inventory run ($scans: slot => find output) as at most one new
   generation, so a run over all disks writes the flash once and does not push older generations
   out. All or nothing: one bad scan records none. Returns
   ['changed' => [slots], 'file' => new flash file or '', 'errors' => [...]]. */
function costrel_inv_update(array $scans, ?int $now = null, array $accept = [], array $started = []): array {
  $now = $now ?? time();
  $fail = static fn(string $m) => ['changed' => [], 'file' => '', 'errors' => [$m]];
  $array = costrel_array_read();
  [$g] = costrel_inv_latest($array);
  $chk = costrel_inv_array_check($array, $g, $accept);
  if (!$chk['ok']) return $fail("inventory refused: the array is $chk[stage]");
  foreach ($accept as $s) if (!isset($scans[$s])) return $fail("inventory refused: $s is taken over but was not scanned");
  $shares = costrel_source_shares();
  $new = [];
  foreach ($scans as $slot => $data) {
    $slot = (string)$slot;
    $d = $array['disks'][$slot] ?? null;
    if (!$d || $d['fs_status'] !== 'Mounted' || $d['id'] === '') return $fail("$slot is not a mounted array disk");
    [$rows, $err] = costrel_inv_ingest((string)$data, $shares);
    $more = count($err) - 1;
    if ($err) return $fail($more > 0 ? "$slot: {$err[0]} (+$more more)" : "$slot: {$err[0]}");
    $new[$slot] = [$d['id'], $rows];
  }
  // a scan's time is when its find began: what changed after it may be missing from its list (the
  // journal of costrel-watch fills that in from this time on)
  $at = [];
  foreach ($new as $slot => $_) $at[$slot] = min($now, (int)($started[$slot] ?? $now));
  $seen = costrel_inv_scans();
  foreach ($new as $slot => $_) $seen[$slot] = $at[$slot];
  costrel_write_if_changed(COSTREL_VAR . '/inventory-scans.json', json_encode($seen) . "\n");

  $changed = [];
  foreach ($new as $slot => [$id, $rows]) {
    $old = $g['slots'][$slot] ?? null;
    if (!$old || $old['id'] !== $id || ($g['rows'][$slot] ?? []) !== $rows) $changed[] = $slot;
  }
  if (!$changed && !costrel_inv_stale_shares($g, $shares)) return ['changed' => [], 'file' => '', 'errors' => []];
  $g = costrel_inv_drop_shares($g, $shares);
  $g['created'] = max($now, $g['created'] + 1);   // strictly newer than what it replaces
  foreach ($new as $slot => [$id, $rows]) {
    $g['slots'][$slot] = ['id' => $id, 'scanned' => $at[$slot], 'files' => count($rows), 'bytes' => array_sum(array_column($rows, 4))];
    $g['rows'][$slot] = $rows;
  }
  $file = costrel_inv_flash_dir() . '/' . costrel_inv_name($g['created']);
  try {
    costrel_write_if_changed($file, gzencode(costrel_inv_serialize($g), 6));
  } catch (Throwable $t) {
    return $fail($t->getMessage());
  }
  costrel_inv_prune_flash();
  return ['changed' => $changed, 'file' => $file, 'errors' => []];
}

/* A share that is no longer a source leaves the inventory with the next change. */
function costrel_inv_stale_shares(array $g, array $shares): bool {
  foreach ($g['rows'] as $rows) foreach ($rows as $r) if (!isset($shares[$r[0]])) return true;
  return false;
}
function costrel_inv_drop_shares(array $g, array $shares): array {
  foreach ($g['rows'] as $slot => $rows) {
    $keep = array_values(array_filter($rows, static fn($r) => isset($shares[$r[0]])));
    if (count($keep) !== count($rows)) {
      $g['rows'][$slot] = $keep;
      $g['slots'][$slot]['files'] = count($keep);
      $g['slots'][$slot]['bytes'] = array_sum(array_column($keep, 4));
    }
  }
  return $g;
}

function costrel_inv_prune_flash(): void {
  $keep = (int)costrel_cfg()['INVENTORY_FLASH_KEEP'];
  $dir = costrel_inv_flash_dir();
  $names = array_values(array_filter(@scandir($dir) ?: [], static fn($n) => costrel_inv_name_time($n) !== null));
  rsort($names);
  foreach (array_slice($names, $keep) as $n) @unlink("$dir/$n");
}

/* Costrel's own share for the inventory copies: missing, exported (SMB or NFS) or ok. Unraid
   makes a share of every top-level folder, so it is set up through emhttpd (costrel-share) before
   the first copy, with SMB and NFS off; Costrel never reads it through /mnt/user. */
function costrel_share_status(): string {
  $c = costrel_ini_read(COSTREL_SHARES . '/' . COSTREL_SHARE . '.cfg');
  if (!$c) return 'missing';
  if (($c['shareExport'] ?? '-') !== '-' || ($c['shareExportNFS'] ?? '-') !== '-') return 'exported';
  return 'ok';
}

/* The folders of the share costrel on the mounted array disks (costrel-share --remove empties
   them when the last source is gone): slot => folder. */
function costrel_share_dirs(?array $array = null): array {
  $out = [];
  foreach (($array ?? costrel_array_read())['disks'] ?? [] as $slot => $d) {
    if (($d['fs_status'] ?? '') !== 'Mounted') continue;
    $dir = dirname(costrel_inv_disk_dir($d['mountpoint']));
    if (is_dir($dir)) $out[$slot] = $dir;
  }
  return $out;
}

/* The share costrel without a folder on any disk: emhttpd no longer knows it and refuses to delete
   it, so its settings file is removed here, as emhttpd's Delete would. Not while a folder exists. */
function costrel_share_forget(): bool {
  if (costrel_share_dirs()) return false;
  $f = COSTREL_SHARES . '/' . COSTREL_SHARE . '.cfg';
  return !is_file($f) || @unlink($f);
}

/* Daily/weekly retention, newest first: the first generation of a day (ISO week) claims that
   bucket while the tier has room. The newest is always kept. Times in the server's zone. */
function costrel_gfs_keep(array $times, int $daily, int $weekly): array {
  arsort($times);
  $keep = []; $days = []; $weeks = [];
  foreach ($times as $name => $t) {
    if (!$keep) { $keep[$name] = true; $days[date('Y-m-d', $t)] = true; $weeks[date('o-W', $t)] = true; continue; }
    $d = date('Y-m-d', $t); $w = date('o-W', $t);
    if (!isset($days[$d]) && count($days) < $daily) { $days[$d] = true; $keep[$name] = true; }
    if (!isset($weeks[$w]) && count($weeks) < $weekly) { $weeks[$w] = true; $keep[$name] = true; }
  }
  return array_keys($keep);
}

/* Puts the newest generation on every mounted array disk that runs anyway and lacks it; prunes
   the copies there. Needs the share costrel (Unraid creates a share for every top-level folder,
   so it must exist with its own settings first). Returns [written slots, errors]. */
function costrel_inv_copies(bool $force = false): array {
  $array = costrel_array_read();
  $src = costrel_inv_flash_dir();
  $names = array_values(array_filter(@scandir($src) ?: [], static fn($n) => costrel_inv_name_time($n) !== null));
  if (!$names) return [[], []];
  rsort($names);
  $newest = costrel_inv_name_time($names[0]);
  if (costrel_share_status() !== 'ok') return [[], ['the share ' . COSTREL_SHARE . ' is not set up (or exported)']];
  if (!costrel_inv_array_check($array)['ok']) return [[], []];   // never write to a disk in doubt
  $cfg = costrel_cfg();
  $data = null; $done = []; $err = [];
  foreach ($array['disks'] as $slot => $d) {
    if ($d['fs_status'] !== 'Mounted' || ($d['spundown'] && !$force)) continue;
    $dir = costrel_inv_disk_dir($d['mountpoint']);
    $target = "$dir/" . costrel_inv_name($newest, $slot);
    try {
      if (!is_file($target)) {
        $data = $data ?? (string)file_get_contents("$src/$names[0]");
        costrel_write_if_changed($target, $data);
        $done[] = $slot;
      }
      $times = [];
      foreach (@scandir($dir) ?: [] as $n) if (($t = costrel_inv_name_time($n)) !== null) $times[$n] = $t;
      $keep = array_flip(costrel_gfs_keep($times, (int)$cfg['INVENTORY_KEEP_DAILY'], (int)$cfg['INVENTORY_KEEP_WEEKLY']));
      foreach ($times as $n => $_) if (!isset($keep[$n])) @unlink("$dir/$n");
    } catch (Throwable $t) {
      $err[] = "$slot: " . $t->getMessage();
    }
  }
  return [$done, $err];
}

/* Units per source: share => unit => {files, size, used, mtime, slots: slot => files}.
   $splits: share => [unit => true] (see costrel_unit_of). */
function costrel_inv_units(array $g, array $shares, array $splits = [], array $excl = []): array {
  $u = [];
  foreach ($g['rows'] as $slot => $rows) {
    foreach ($rows as [$share, $path, $size, $mtime, $used]) {
      if (!isset($shares[$share])) continue;
      if (isset($excl[$share]) && costrel_excl_path($excl[$share], (string)$path)) continue;
      $k = costrel_unit_of($path, $shares[$share], $splits[$share] ?? []);
      $x = &$u[$share][$k];
      $x = $x ?? ['files' => 0, 'size' => 0, 'used' => 0, 'mtime' => 0, 'slots' => []];
      $x['files']++; $x['size'] += $size; $x['used'] += $used; $x['mtime'] = max($x['mtime'], $mtime);
      $x['slots'][$slot] = ($x['slots'][$slot] ?? 0) + 1;
      unset($x);
    }
  }
  foreach ($u as &$units) uksort($units, 'costrel_unit_cmp');
  unset($units);
  return $u;
}

/* Pure. The mounted array disks the newest inventory has never read: slot => ['asleep' => bool].
   $scanned: slot => time (or any array keyed by slot). The first inventory reads only the disks
   that run (a scan never wakes one), so with a sleeping disk it is incomplete: its units would be
   missing from the assignment, which places the rest first-fit and keeps what it placed. */
function costrel_inv_missing(array $array, array $scanned): array {
  $o = [];
  foreach (($array['disks'] ?? []) as $slot => $d) {
    $slot = (string)$slot;
    if ($d['fs_status'] === 'Mounted' && $d['id'] !== '' && !isset($scanned[$slot])) $o[$slot] = ['asleep' => (bool)$d['spundown']];
  }
  return $o;
}

/* The array disks each unit of one source lies on in the newest inventory: unit => [slot, ...],
   for the order of a run or a verify (costrel_order_by_slot). Wakes no disk: the flash holds the
   newest generation. */
function costrel_inv_unit_slots(string $share, int $depth, array $split = [], array $excl = []): array {
  [$g] = costrel_inv_latest(null, false);
  $o = [];
  foreach (costrel_inv_units($g, [$share => $depth], [$share => $split], [$share => $excl])[$share] ?? [] as $u => $x) {
    $o[(string)$u] = array_map('strval', array_keys($x['slots']));
  }
  return $o;
}

/* Pure. The order in which a run or a verify reads the array (docs/KONZEPT.md, Backup-Lauf):
   $items (each with 'unit') grouped by the array disk their unit lies on, in slot order, so that
   each disk is read in one stretch and does not spin down and up again between its units; then
   the units on several disks, then those the inventory does not know; by name within a group.
   $slots: unit => [slot, ...] (costrel_inv_unit_slots). Returns [items, groups]; groups:
   [{slot, units}] in that order, slot '+' = several disks, '' = not in the inventory. */
function costrel_order_by_slot(array $items, array $slots): array {
  $key = static function (string $u) use ($slots): array {
    $s = $slots[$u] ?? [];
    return count($s) === 1 ? [0, (string)$s[0]] : (count($s) > 1 ? [1, '+'] : [2, '']);
  };
  usort($items, static function ($a, $b) use ($key) {
    [$ra, $sa] = $key((string)$a['unit']); [$rb, $sb] = $key((string)$b['unit']);
    return ($ra <=> $rb) ?: strnatcmp($sa, $sb) ?: costrel_unit_cmp($a['unit'], $b['unit']);
  });
  $groups = [];
  foreach ($items as $it) {
    $s = $key((string)$it['unit'])[1];
    $n = count($groups);
    if ($n && $groups[$n - 1]['slot'] === $s) $groups[$n - 1]['units']++;
    else $groups[] = ['slot' => $s, 'units' => 1];
  }
  return [$items, $groups];
}

/* Unit order everywhere (assignment, lists): case-insensitive, numbers in natural order.
   int|string: PHP turns an array key like "2012" into an integer. */
function costrel_unit_cmp(int|string $a, int|string $b): int {
  return strnatcasecmp((string)$a, (string)$b) ?: strcmp((string)$a, (string)$b);
}
