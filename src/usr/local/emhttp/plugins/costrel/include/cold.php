<?php
/* costrel - cold inventory: what a cold disk holds, written after each successful run from the disk
   itself (on the disk as /.costrel/manifest.tsv.gz, and on the flash).

     #costrel-cold-inventory 1
     #created <epoch>
     #disk <disk id> <label> <source id> <share>
     <share> <path> <size> <mtime>          (one line per file, path below the share)
     #end <number of file lines>

   tab-separated, escaped like the array inventory. It is made from the same find records as the
   array inventory (costrel_inv_ingest), run over /<mountpoint>/<share> of the cold disk. */
declare(strict_types=1);
require_once __DIR__ . '/base.php';
require_once __DIR__ . '/model.php';
require_once __DIR__ . '/inventory.php';

const COSTREL_COLD_MAGIC = '#costrel-cold-inventory 1';

function costrel_cold_path(string $disk): string { return COSTREL_PLG . "/inventory/cold/$disk.tsv.gz"; }

function costrel_cold_serialize(array $c): string {
  $o = [COSTREL_COLD_MAGIC, '#created ' . (int)$c['created'],
        "#disk\t$c[disk]\t" . costrel_tsv_esc($c['label']) . "\t$c[source]\t" . costrel_tsv_esc($c['share'])];
  foreach ($c['rows'] as $r) $o[] = costrel_tsv_esc($r[0]) . "\t" . costrel_tsv_esc($r[1]) . "\t$r[2]\t$r[3]";
  $o[] = '#end ' . count($c['rows']);
  return implode("\n", $o) . "\n";
}

/* null unless complete. rows: [share, path, size, mtime] */
function costrel_cold_parse(string $t): ?array {
  $l = explode("\n", rtrim($t, "\n"));
  if (($l[0] ?? '') !== COSTREL_COLD_MAGIC || !preg_match('/^#created (\d+)$/', $l[1] ?? '', $m)) return null;
  $d = explode("\t", $l[2] ?? '');
  if (count($d) !== 5 || $d[0] !== '#disk') return null;
  if (!preg_match('/^#end (\d+)$/', (string)array_pop($l), $e)) return null;
  $rows = [];
  for ($i = 3, $n = count($l); $i < $n; $i++) {
    $f = explode("\t", $l[$i]);
    if (count($f) !== 4) return null;
    $rows[] = [costrel_tsv_unesc($f[0]), costrel_tsv_unesc($f[1]), (int)$f[2], (int)$f[3]];
  }
  if (count($rows) !== (int)$e[1]) return null;
  return ['created' => (int)$m[1], 'disk' => $d[1], 'label' => costrel_tsv_unesc($d[2]), 'source' => $d[3],
          'share' => costrel_tsv_unesc($d[4]), 'rows' => $rows];
}

function costrel_cold_load(string $disk): ?array {
  if (!costrel_is_id($disk)) return null;
  $z = @file_get_contents(costrel_cold_path($disk));
  $t = $z === false ? false : @gzdecode($z);
  return $t === false ? null : costrel_cold_parse($t);
}

/* Records what a cold disk holds (find records of <mountpoint>/<share>). [errors] */
function costrel_cold_record(string $disk, string $data, ?int $now = null): array {
  $m = costrel_model();
  $d = $m['disks'][$disk] ?? null;
  if (!$d || $d['state'] !== 'active') return ["disk $disk is not an active cold disk"];
  $src = $m['sources'][$d['source']] ?? null;
  if (!$src) return ["disk $disk has no source"];
  $share = (string)$src['share'];
  [$rows, $err] = costrel_inv_ingest($data, [$share => (int)$src['depth']]);
  if ($err) return [$err[0]];
  $c = ['created' => $now ?? time(), 'disk' => $disk, 'label' => $d['label'], 'source' => (string)$d['source'],
        'share' => $share, 'rows' => array_map(static fn($r) => [$r[0], $r[1], $r[2], $r[3]], $rows)];
  try {
    costrel_write_if_changed(costrel_cold_path($disk), gzencode(costrel_cold_serialize($c), 6));
  } catch (Throwable $t) {
    return [$t->getMessage()];
  }
  return [];
}

/* A retired disk that is set up again is erased: its cold inventory describes nothing any more.
   Only for retired disks. [errors] */
function costrel_cold_drop(string $disk): array {
  $m = costrel_model();
  if (($m['disks'][$disk]['state'] ?? '') !== 'retired') return ["disk $disk is not a retired cold disk"];
  foreach ([costrel_cold_path($disk), costrel_held_path($disk)] as $f) if (is_file($f) && !@unlink($f)) return ["cannot remove $f"];
  return [];
}

/* Held files of a cold disk (docs/KONZEPT.md, Randfälle: a film that moves into a unit of another
   cold disk): the copy here stays, protected from the run's --delete, until that disk has it. On
   the flash, NUL-separated triples below the share: path on this disk, path on the array now,
   since when it is held. Names may be any bytes, so no JSON. */
function costrel_held_path(string $disk): string { return COSTREL_PLG . "/inventory/cold/$disk.held0"; }

/* path on this disk => [path on the array, since] */
function costrel_held_parse(string $t): array {
  $f = explode("\0", $t);
  $o = [];
  for ($i = 0; $i + 2 < count($f); $i += 3) {
    if ($f[$i] === '' || $f[$i + 1] === '' || !ctype_digit($f[$i + 2])) continue;
    $o[$f[$i]] = [$f[$i + 1], (int)$f[$i + 2]];
  }
  return $o;
}
function costrel_held_serialize(array $h): string {
  ksort($h, SORT_STRING);
  $o = '';
  foreach ($h as $p => [$to, $since]) $o .= "$p\0$to\0$since\0";
  return $o;
}
function costrel_held_load(string $disk): array {
  $t = @file_get_contents(costrel_held_path($disk));
  return $t === false ? [] : costrel_held_parse($t);
}
/* Written only when it changes; no held file, no file. */
function costrel_held_save(string $disk, array $h): void {
  $f = costrel_held_path($disk);
  if (!$h) { if (is_file($f) && !@unlink($f)) throw new RuntimeException("cannot remove $f"); return; }
  costrel_write_if_changed($f, costrel_held_serialize($h));
}

/* "share\0path" => [size, mtime] for lookups */
function costrel_cold_index(array $c): array {
  $ix = [];
  foreach ($c['rows'] as [$share, $path, $size, $mtime]) $ix["$share\0$path"] = [$size, $mtime];
  return $ix;
}
