<?php
/* costrel - paths, settings, ids and the small helpers every module uses. */
declare(strict_types=1);

const COSTREL_PLG     = '/boot/config/plugins/costrel';        // durable, flash: write only on change
const COSTREL_VAR     = '/var/local/costrel';                  // run state, locks, journal (RAM)
const COSTREL_LOG     = '/var/log/costrel';
const COSTREL_EMHTTP  = '/var/local/emhttp';                   // emhttpd's state files
const COSTREL_SHARES  = '/boot/config/shares';                 // Unraid's share settings
const COSTREL_INCLUDE = __DIR__;
const COSTREL_SCRIPTS = __DIR__ . '/../scripts';
const COSTREL_SHARE   = 'costrel';                             // own share for the inventory copies

/* Unraid's ini files: `key="value"` lines, sections as `[name]` or `["name"]`. Own parser instead of
   parse_ini_file: values may hold characters parse_ini_file treats as syntax, flash files may have
   CRLF line ends (preflight, A7), and disks.ini has empty values. */
function costrel_ini_parse(string $text, bool $sections = false): array {
  $out = []; $sec = null;
  foreach (preg_split('/\r?\n|\r/', $text) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === ';' || $line[0] === '#') continue;
    if (preg_match('/^\["?([^"\]]*)"?\]$/', $line, $m)) {
      $sec = $m[1];
      if ($sections) $out[$sec] = $out[$sec] ?? [];
      continue;
    }
    $eq = strpos($line, '=');
    if ($eq === false) continue;
    $k = trim(substr($line, 0, $eq)); $v = trim(substr($line, $eq + 1));
    if (strlen($v) >= 2 && $v[0] === '"' && substr($v, -1) === '"') $v = substr($v, 1, -1);
    if ($sections) { if ($sec !== null) $out[$sec][$k] = $v; }
    else $out[$k] = $v;
  }
  return $out;
}
function costrel_ini_read(string $path, bool $sections = false): array {
  $t = @file_get_contents($path);
  return $t === false ? [] : costrel_ini_parse($t, $sections);
}

/* Writes atomically (temp file + rename) and only when the content differs, so the flash is not
   worn by rewriting identical files. Returns true when it wrote. Throws on a failed write. */
function costrel_write_if_changed(string $path, string $content, int $mode = 0644): bool {
  if (is_file($path) && @file_get_contents($path) === $content) return false;
  $dir = dirname($path);
  if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) throw new RuntimeException("cannot create $dir");
  $tmp = $dir . '/.' . basename($path) . '.tmp' . getmypid();
  if (@file_put_contents($tmp, $content) !== strlen($content)) { @unlink($tmp); throw new RuntimeException("cannot write $path"); }
  @chmod($tmp, $mode);
  if (!@rename($tmp, $path)) { @unlink($tmp); throw new RuntimeException("cannot write $path"); }
  return true;
}

/* JSON for a file. Never false: json_encode answers a name that is not valid UTF-8 with false, and
   false . "\n" written over assign.json would have emptied the assignment - it throws instead, so
   the old file stays. $display: such names shown with U+FFFD, for reports people read; never for
   anything read back as a path. */
function costrel_json(mixed $v, bool $display = false): string {
  return json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                         | ($display ? JSON_INVALID_UTF8_SUBSTITUTE : 0)) . "\n";
}
function costrel_utf8(string $s): bool { return preg_match('//u', $s) === 1; }

/* The state of an open restore (include/restore.php) and its slots: the array check keeps them in
   restore mode until costrel-restore finish. [] when no restore has begun. */
function costrel_restore_ram(): string { return COSTREL_VAR . '/restore/state.json'; }
function costrel_restore_flash(): string { return COSTREL_PLG . '/restore/state.json'; }
function costrel_restore_slots(): array {
  foreach ([costrel_restore_ram(), costrel_restore_flash()] as $f) {
    $j = json_decode((string)@file_get_contents($f), true);
    if (is_array($j) && ($j['version'] ?? 0) === 1) {
      if ((int)($j['started'] ?? 0) === 0) return [];
      return array_values(array_filter(array_map('strval', (array)($j['slots'] ?? [])), static fn($s) => preg_match('/^disk[1-9][0-9]*$/', $s) === 1));
    }
  }
  return [];
}

/* Random 6-hex id, never reused: every id ever handed out is appended to used_ids (Shive's rule). */
function costrel_new_id(): string {
  $f = COSTREL_PLG . '/used_ids';
  if (!is_dir(COSTREL_PLG)) @mkdir(COSTREL_PLG, 0755, true);
  $fh = fopen($f, 'c+');
  if (!$fh) throw new RuntimeException("cannot open $f");
  flock($fh, LOCK_EX);
  $used = array_flip(array_filter(array_map('trim', explode("\n", (string)stream_get_contents($fh)))));
  // never only digits: PHP turns an array key like "234185" into an int, and an int key never
  // equals the id string (=== , string parameters under strict_types) - the suite hit it 1 in 16
  do { $id = sprintf('%06x', random_int(0, 0xFFFFFF)); } while (isset($used[$id]) || ctype_digit($id));
  fseek($fh, 0, SEEK_END); fwrite($fh, $id . "\n"); fflush($fh);
  flock($fh, LOCK_UN); fclose($fh);
  return $id;
}
function costrel_is_id(string $s): bool { return (bool)preg_match('/^[0-9a-f]{6}$/', $s); }

/* Settings (costrel.cfg, single-quoted so bash can source it). Every key has a default, a check
   and the range a person may enter (the message when a value is refused). */
function costrel_cfg_spec(): array {
  return [
    'INVENTORY_MAX_AGE_H'  => ['24', '/^[1-9][0-9]{0,3}$/', '1 to 9999 hours'],      // rescan a running disk when older
    'INVENTORY_WARN_DAYS'  => ['14', '/^[1-9][0-9]{0,2}$/', '1 to 999 days'],        // warn when a disk's scan is older
    'INVENTORY_FLASH_KEEP' => ['3',  '/^[1-9]$/', '1 to 9'],                         // newest generation + 2
    'INVENTORY_KEEP_DAILY' => ['7',  '/^[0-9]{1,2}$/', '0 to 99'],                   // copies on the array disks
    'INVENTORY_KEEP_WEEKLY'=> ['4',  '/^[0-9]{1,2}$/', '0 to 99'],
    'ASSIGN_BUFFER_PCT'    => ['7.5', '/^(?:[0-9]|[1-4][0-9])(?:\.[0-9])?$/', '0 to 49.9 %, one decimal'],   // reserved for growth
    'ASSIGN_HARD_PCT'      => ['98', '/^(?:[5-9][0-9])$/', '50 to 99 %'],            // Costrel never fills a disk beyond
    'BRAKE_FILES_PCT'      => ['2', '/^(?:[0-9]|[1-9][0-9]|100)(?:\.[0-9])?$/', '0 to 100 %, one decimal'],   // a run may destroy at most this share
    'BRAKE_BYTES_PCT'      => ['5', '/^(?:[0-9]|[1-9][0-9]|100)(?:\.[0-9])?$/', '0 to 100 %, one decimal'],   //  of a disk's files / data (KONZEPT: Bremse)
    'RUN_GONE_GRACE_DAYS'  => ['30', '/^[0-9]{1,3}$/', '0 to 999 days'],             // a vanished unit stays this long (0 = mirror at once)
    'RUN_FULL_EVERY'       => ['5', '/^[1-9][0-9]?$/', '1 to 99'],                   // every Nth run compares every unit (1 = always)
    'WATCH_QUIET_MIN'      => ['10', '/^[0-9]{1,3}$/', '0 to 999 minutes'],          // a unit counts as pending once quiet this long
    'AUTO_RUN'             => ['yes', '/^(?:yes|no)$/', 'yes or no'],                // plugging in a cold disk starts its run
    'VERIFY_AUTO_DAYS'     => ['0', '/^[0-9]{1,4}$/', '0 to 9999 days'],             // and its verify when the last is older (0 = never)
    'REMIND_PENDING_DAYS'  => ['14', '/^[0-9]{1,3}$/', '0 to 999 days'],             // remind when a disk's oldest pending change is older (0 = off)
    'REMIND_UNSEEN_DAYS'   => ['90', '/^[0-9]{1,4}$/', '0 to 9999 days'],            // and when it was not plugged in for so long (0 = off)
  ];
}
function costrel_cfg_path(): string { return COSTREL_PLG . '/costrel.cfg'; }
function costrel_cfg(): array {
  $have = costrel_ini_read(costrel_cfg_path());
  $out = [];
  foreach (costrel_cfg_spec() as $k => [$def, $re]) {
    $v = isset($have[$k]) ? trim($have[$k], "'") : $def;
    $out[$k] = preg_match($re, $v) ? $v : $def;
  }
  return $out;
}
/* Changes settings (the GUI). $in: key => value, only the keys to change. Every value is checked
   before anything is written; the file holds every key and is written only when it changed (flash).
   Returns [errors, changed keys]; with an error nothing is written. */
function costrel_cfg_save(array $in): array {
  $spec = costrel_cfg_spec(); $cur = costrel_cfg(); $new = $cur; $err = [];
  foreach ($in as $k => $v) {
    $k = (string)$k;
    if (!isset($spec[$k])) { $err[] = "unknown setting $k"; continue; }
    $v = trim(is_scalar($v) ? (string)$v : '');
    if (!preg_match($spec[$k][1], $v)) { $err[] = "$k: allowed is {$spec[$k][2]}"; continue; }
    $new[$k] = $v;
  }
  if ($err) return [$err, []];
  $changed = array_keys(array_diff_assoc($new, $cur));
  $txt = "# Costrel settings - written by the plugin (Options tab)\n";
  foreach ($new as $k => $v) $txt .= "$k='$v'\n";       // every value matched its check: no quote inside
  try {
    if ($changed) costrel_write_if_changed(costrel_cfg_path(), $txt);
  } catch (Throwable $t) {
    return [[$t->getMessage()], []];
  }
  return [[], $changed];
}

/* Valid Unraid share name for anything Costrel builds a path from (no slash, no leading dot,
   no control characters; Unraid allows spaces). */
function costrel_valid_share(string $s): bool {
  return $s !== '' && strlen($s) <= 64 && $s[0] !== '.' && preg_match('/^[^\/\x00-\x1f\x7f]+$/u', $s) === 1;
}

/* Paths in TSV files: backslash, tab, newline and CR are escaped, so one line is one record even
   for hostile names (anyone who can write to a share chooses them). */
/* A size for logs and messages, English, in the unit that fits: "1.5 GB", "7.35 TB" (a translated
   message writes the decimal comma: costrel_fill). */
function costrel_size_log(int $b): string { return implode(' ', costrel_size_parts($b)); }
/* [number, unit]: a message that is translated names them apart ("%d %s"), so German gets "1,5 GB" */
function costrel_size_parts(int $b): array {
  foreach (['TB' => 1e12, 'GB' => 1e9, 'MB' => 1e6, 'kB' => 1e3] as $u => $f) if ($b >= $f) return [(string)(round($b / $f * 100) / 100), $u];
  return [(string)$b, 'B'];
}
function costrel_tsv_esc(string $s): string {
  return strtr($s, ["\\" => "\\\\", "\t" => "\\t", "\n" => "\\n", "\r" => "\\r"]);
}
function costrel_tsv_unesc(string $s): string {
  if (strpos($s, "\\") === false) return $s;
  return preg_replace_callback('/\\\\(.)/s', static fn($m) => ['t' => "\t", 'n' => "\n", 'r' => "\r"][$m[1]] ?? $m[1], $s);
}
