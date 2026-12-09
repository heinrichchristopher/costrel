<?php
/* costrel - the model on the flash (disks.json): sources, cold disks, sets, retired array slots.
   One write path, costrel_model_update(): lock, change, validate the whole model, write only when
   the content changed. An invalid result writes nothing. */
declare(strict_types=1);
require_once __DIR__ . '/base.php';
require_once __DIR__ . '/exclude.php';

const COSTREL_DEPTH_MAX = 8;

function costrel_model_path(): string { return COSTREL_PLG . '/disks.json'; }

function costrel_model_empty(): array {
  return ['version' => 1, 'sources' => [], 'disks' => [], 'retired_slots' => []];
}

function costrel_model(): array {
  $j = json_decode((string)@file_get_contents(costrel_model_path()), true);
  $m = array_replace(costrel_model_empty(), is_array($j) ? $j : []);
  foreach (['sources', 'disks'] as $k) if (!is_array($m[$k])) $m[$k] = [];
  if (!is_array($m['retired_slots'])) $m['retired_slots'] = [];
  return $m;
}

/* Every problem of a model, as English messages; [] = valid. */
function costrel_model_errors(array $m): array {
  $e = []; $shares = [];
  foreach ($m['sources'] as $id => $s) {
    $id = (string)$id;
    if (!costrel_is_id($id)) { $e[] = "source id '$id' is not a 6-hex id"; continue; }
    $share = (string)($s['share'] ?? '');
    if (!costrel_valid_share($share)) $e[] = "source $id: invalid share name";
    elseif ($share === COSTREL_SHARE) $e[] = "source $id: the share $share holds Costrel's own files";
    elseif (isset($shares[$share])) $e[] = "source $id: share $share is already a source";
    $shares[$share] = true;
    $d = $s['depth'] ?? null;
    $max = COSTREL_DEPTH_MAX;
    if (!is_int($d) || $d < 1 || $d > $max) $e[] = "source $id: depth must be 1 to $max";
    if (!is_array($s['excludes'] ?? null) || !array_is_list($s['excludes'])) $e[] = "source $id: excludes must be a list";
    else {
      [$clean, $ee] = costrel_excl_check($s['excludes']);
      if ($ee || $clean !== $s['excludes']) $e[] = "source $id: invalid exclusion patterns";
    }
    if (isset($s['excl_at']) && !is_int($s['excl_at'])) $e[] = "source $id: excl_at must be a number";
  }
  $labels = [];
  foreach ($m['disks'] as $id => $d) {
    $id = (string)$id;
    if (!costrel_is_id($id)) { $e[] = "disk id '$id' is not a 6-hex id"; continue; }
    $state = $d['state'] ?? '';
    if (!in_array($state, ['planned', 'active', 'retired'], true)) $e[] = "disk $id: unknown state";
    $label = (string)($d['label'] ?? '');
    if (!costrel_valid_label($label)) $e[] = "disk $id: invalid label";
    elseif ($state !== 'retired') {
      if (isset($labels[$label])) $e[] = "label $label is already used by disk $labels[$label]";
      $labels[$label] = $id;
    }
    if (!isset($m['sources'][$d['source'] ?? ''])) $e[] = "disk $id: unknown source";
    if (!is_int($d['capacity'] ?? null) || $d['capacity'] <= 0) $e[] = "disk $id: capacity must be a positive number of bytes";
    if (!is_int($d['order'] ?? null)) $e[] = "disk $id: order must be a number";
  }
  foreach ($m['retired_slots'] as $slot) {
    if (!is_string($slot) || !preg_match('/^disk[1-9][0-9]*$/', $slot)) $e[] = 'retired slots must be names like disk3';
  }
  return $e;
}

/* fn(array $model): array $model. Returns [] on success or the list of errors (nothing written). */
function costrel_model_update(callable $fn): array {
  if (!is_dir(COSTREL_PLG)) @mkdir(COSTREL_PLG, 0755, true);
  $fh = fopen(COSTREL_PLG . '/.disks.lock', 'c');
  if (!$fh || !flock($fh, LOCK_EX)) return ['the model is locked'];
  try {
    $m = $fn(costrel_model());
    if (!is_array($m)) return ['no model'];
    if ($err = costrel_model_errors($m)) return $err;
    foreach (['sources', 'disks'] as $k) $m[$k] = (object)$m[$k];   // a 6-hex id like "123456" stays a key
    costrel_write_if_changed(costrel_model_path(), costrel_json($m));
    return [];
  } catch (Throwable $t) {
    return [$t->getMessage()];
  } finally {
    flock($fh, LOCK_UN); fclose($fh);
  }
}

/* The share's split level as the proposed depth (docs/KONZEPT.md, Zuordnung); 0 when the share
   has none that fits (empty = split any directory, 0 = manual). */
function costrel_split_level(string $share): int {
  if (!costrel_valid_share($share)) return 0;
  $v = costrel_ini_read(COSTREL_SHARES . "/$share.cfg")['shareSplitLevel'] ?? '';
  return preg_match('/^[1-9]$/', $v) && (int)$v <= COSTREL_DEPTH_MAX ? (int)$v : 0;
}

/* Adds a source. Returns [id, errors]. */
function costrel_source_add(string $share, ?int $depth = null): array {
  if (!costrel_valid_share($share)) return ['', ['invalid share name']];
  if (!is_file(COSTREL_SHARES . "/$share.cfg") && !is_dir("/mnt/user/$share")) return ['', ["share $share does not exist"]];
  $depth = $depth ?? costrel_split_level($share);
  if ($depth === 0) return ['', ["share $share has no split level, give the depth"]];
  $id = costrel_new_id();
  $err = costrel_model_update(static function (array $m) use ($id, $share, $depth) {
    $m['sources'][$id] = ['share' => $share, 'depth' => $depth, 'excludes' => []];
    return $m;
  });
  return [$err ? '' : $id, $err];
}

/* Removes a source that has no cold disk (planned, active or retired): its disks would lose their
   set, and a cold disk's content belongs to its source. The assignment drops its units with the
   next run. */
function costrel_source_remove(string $id): array {
  return costrel_model_update(static function (array $m) use ($id) {
    if (!isset($m['sources'][$id])) throw new RuntimeException('unknown source');
    foreach ($m['disks'] as $d) if (($d['source'] ?? '') === $id) throw new RuntimeException("the source {$m['sources'][$id]['share']} still has cold disks");
    unset($m['sources'][$id]);
    return $m;
  });
}

/* Sets the exclusion patterns of a source (docs: include/exclude.php). Returns [changed, errors];
   a change records its time (excl_at): the next run of each disk of the source is a full one. */
function costrel_source_excludes(string $id, array $list, ?int $now = null): array {
  [$clean, $err] = costrel_excl_check($list);
  if ($err) return [false, $err];
  $changed = false;
  $err = costrel_model_update(static function (array $m) use ($id, $clean, $now, &$changed) {
    if (!isset($m['sources'][$id])) throw new RuntimeException('unknown source');
    if ($m['sources'][$id]['excludes'] === $clean) return $m;
    $m['sources'][$id]['excludes'] = $clean;
    $m['sources'][$id]['excl_at'] = $now ?? time();
    $changed = true;
    return $m;
  });
  return [$changed && !$err, $err];
}

/* The user shares a source can be made of: name => proposed depth (the split level, 0 = none),
   from emhttpd's shares.ini (RAM) and the share settings on the flash - never by listing
   /mnt/user, which reads every disk. Costrel's own share and the sources are left out. */
function costrel_shares_free(?array $m = null): array {
  $names = [];
  foreach (costrel_ini_read(COSTREL_EMHTTP . '/shares.ini', true) as $sec => $v) $names[(string)($v['name'] ?? $sec)] = true;
  foreach (glob(COSTREL_SHARES . '/*.cfg') ?: [] as $f) $names[basename($f, '.cfg')] = true;
  $taken = costrel_source_shares($m);
  $out = [];
  foreach (array_keys($names) as $s) {
    $s = (string)$s;
    if (!costrel_valid_share($s) || $s === COSTREL_SHARE || isset($taken[$s])) continue;
    $out[$s] = costrel_split_level($s);
  }
  uksort($out, 'strnatcasecmp');
  return $out;
}

/* Cold disk label: it names the mount point (/mnt/addons/costrel/<label>) and the XFS label
   (at most 12 characters), so a strict character set. */
function costrel_valid_label(string $l): bool {
  return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,11}$/', $l);
}

/* "8T", "8 TB", "7.3TiB", "500G", "123456" -> bytes. T/TB/G/GB are decimal (as disks are sold),
   TiB/GiB binary. 0 when unreadable. */
function costrel_size_parse(string $s): int {
  if (!preg_match('/^\s*([0-9]+(?:[.,][0-9]+)?)\s*(?:([kmgtp])(i?)b?|b?)\s*$/i', $s, $m)) return 0;
  $n = (float)str_replace(',', '.', $m[1]);
  $unit = strtolower($m[2] ?? '');
  $exp = $unit === '' ? 0 : strpos('kmgtp', $unit) + 1;
  return (int)round($n * ((($m[3] ?? '') !== '' ? 1024 : 1000) ** $exp));
}

/* Free space of a freshly formatted cold disk of that raw size (GPT, one partition, XFS with the
   lts_5.15 profile). Measured in the VM (xfsprogs 7.3, df after mount, 02.12.2026): 2 GiB log at
   most (raw/2048 below that) and about 0.7 % reserved for the reflink metadata; 8 TB raw ->
   99.28 % free. Used for planned disks; a disk that is set up counts with its real size. */
function costrel_xfs_capacity(int $raw): int {
  return max(0, (int)floor($raw * 0.99303) - min(intdiv($raw, 2048), 2136997888));
}

/* Plans a cold disk for a source: a placeholder with a size, at the end of the source's set.
   Returns [id, errors]. */
function costrel_disk_plan(string $source, string $label, string $size): array {
  $raw = costrel_size_parse($size);
  if (!costrel_valid_label($label)) return ['', ['invalid label (1-12 characters: letters, digits, . _ -)']];
  if ($raw < 1000000000) return ['', ['invalid size']];
  $id = costrel_new_id();
  $err = costrel_model_update(static function (array $m) use ($id, $source, $label, $raw) {
    $order = 0;
    foreach ($m['disks'] as $d) if (($d['source'] ?? '') === $source) $order = max($order, (int)$d['order'] + 1);
    $m['disks'][$id] = ['label' => $label, 'source' => $source, 'state' => 'planned', 'size' => $raw,
                        'capacity' => costrel_xfs_capacity($raw), 'order' => $order, 'created' => time()];
    return $m;
  });
  return [$err ? '' : $id, $err];
}

/* Changes the label and the size of a planned disk (a real one has both on the disk itself). */
function costrel_disk_edit(string $id, string $label, string $size): array {
  $raw = costrel_size_parse($size);
  if (!costrel_valid_label($label)) return ['invalid label (1-12 characters: letters, digits, . _ -)'];
  if ($raw < 1000000000) return ['invalid size'];
  return costrel_model_update(static function (array $m) use ($id, $label, $raw) {
    if (($m['disks'][$id]['state'] ?? '') !== 'planned') throw new RuntimeException("disk $id is not a planned disk");
    $m['disks'][$id] = array_merge($m['disks'][$id], ['label' => $label, 'size' => $raw, 'capacity' => costrel_xfs_capacity($raw)]);
    return $m;
  });
}

/* Removes a planned disk (a real one is retired, never removed). */
function costrel_disk_unplan(string $id): array {
  return costrel_model_update(static function (array $m) use ($id) {
    if (($m['disks'][$id]['state'] ?? '') !== 'planned') throw new RuntimeException("disk $id is not a planned disk");
    unset($m['disks'][$id]);
    return $m;
  });
}

/* A planned disk becomes a real one once it is set up: serial (ID_SERIAL_SHORT), XFS UUID and the
   free space of the fresh file system replace the estimate, the real raw size the planned one.
   Called by "set up disk". */
/* A disk serial as Costrel stores it and as costrel-setup accepts it (the shell copy of this rule is
   in costrel-setup). */
function costrel_valid_serial(string $s): bool { return (bool)preg_match('/^[A-Za-z0-9._-]{1,64}$/', $s); }

function costrel_disk_register(string $id, string $serial, string $uuid, int $capacity, int $size = 0): array {
  if (!costrel_valid_serial($serial)) return ['invalid serial'];
  if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid)) return ['invalid UUID'];
  if ($capacity <= 0 || $size < 0) return ['invalid capacity'];
  return costrel_model_update(static function (array $m) use ($id, $serial, $uuid, $capacity, $size) {
    if (($m['disks'][$id]['state'] ?? '') !== 'planned') throw new RuntimeException("disk $id is not a planned disk");
    foreach ($m['disks'] as $o => $d) {
      if ((string)$o !== $id && ($d['state'] ?? '') === 'active' && ($d['serial'] ?? '') === $serial) throw new RuntimeException("serial $serial belongs to disk {$d['label']}");
    }
    $m['disks'][$id] = array_merge($m['disks'][$id], ['state' => 'active', 'serial' => $serial, 'uuid' => $uuid,
                                                      'capacity' => $capacity, 'registered' => time()],
                                   $size > 0 ? ['size' => $size] : []);
    return $m;
  });
}

/* The set of a source: its planned and active disks in set order. id => disk */
function costrel_set(array $m, string $source): array {
  $set = array_filter($m['disks'], static fn($d) => ($d['source'] ?? '') === $source && ($d['state'] ?? '') !== 'retired');
  uksort($set, static fn($a, $b) => [$set[$a]['order'], (string)$a] <=> [$set[$b]['order'], (string)$b]);
  return $set;
}

/* A source named by its id or its share. '' when unknown. */
function costrel_source_resolve(string $ref, ?array $m = null): string {
  $m = $m ?? costrel_model();
  if (isset($m['sources'][$ref])) return $ref;
  foreach ($m['sources'] as $id => $s) if ((string)$s['share'] === $ref) return (string)$id;
  return '';
}
/* A disk named by its id or (active/planned) label. '' when unknown. */
function costrel_disk_resolve(string $ref, ?array $m = null): string {
  $m = $m ?? costrel_model();
  if (isset($m['disks'][$ref])) return $ref;
  foreach ($m['disks'] as $id => $d) if ($d['label'] === $ref && $d['state'] !== 'retired') return (string)$id;
  return '';
}

/* share => depth of every source */
function costrel_source_shares(?array $m = null): array {
  $out = [];
  foreach (($m ?? costrel_model())['sources'] as $s) $out[(string)$s['share']] = (int)$s['depth'];
  return $out;
}
