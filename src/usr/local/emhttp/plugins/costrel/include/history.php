<?php
/* costrel - the history (docs/KONZEPT.md, WebUI: Verlauf & Logs, Einsteck-Historie): what happened
   to each cold disk, newest last, for the tab "History & Logs" and "last plugged in".

   One event per line in COSTREL_PLG/history.jsonl (the flash: it outlives a reboot; one short line
   per plug-in or job, so the flash is written only when something happened). Beyond
   COSTREL_HISTORY_MAX lines the file is cut to the newest COSTREL_HISTORY_KEEP. A line that does not
   parse (power cut in the middle of an append) is skipped; the next append closes it first.
     {t, kind, disk, label, status, reason?, <numbers of the kind>}
   kind    plug     a cold disk was plugged in: status = what it started (run, restore, wait: a
                    restore not ready, off: AUTO_RUN off, gone: detached again before it began)
           run, verify, restore   a job ended: status as its script reports it (ok, warning,
                    brake, nospace, stopped, interrupted, error, differs, partial, nothing) or
                    refused (it did not begin: reason)
           setup    a disk was set up as a cold disk
           finish   the restore was finished (disk '')
   The scripts add events through `cli.php history-add` at the one place each reports its result,
   so refusals are recorded too. Text (reason) is English and translated on the way out.
   RAM: COSTREL_VAR/seen.json {disk: t of the last event}, "last plugged in" for the status without
   reading the history at every poll; rebuilt from the history when it is missing. */
declare(strict_types=1);
require_once __DIR__ . '/base.php';
require_once __DIR__ . '/model.php';

const COSTREL_HISTORY_MAX  = 3000;
const COSTREL_HISTORY_KEEP = 2000;
const COSTREL_HISTORY_KINDS = ['plug', 'run', 'verify', 'restore', 'setup', 'finish'];
// numbers a job's summary may bring along (its script's JSON), per kind
const COSTREL_HISTORY_NUMS = [
  'run'     => ['units', 'copied', 'failed', 'deleted', 'kept', 'unknown', 'renamed', 'skipped', 'files', 'bytes', 'xfer_bytes', 'dur'],
  'verify'  => ['units', 'done', 'files', 'bytes', 'pending', 'differs', 'dur'],
  'restore' => ['units', 'done', 'restored', 'bytes', 'missing', 'differs', 'failed', 'none', 'dur'],
  'plug'    => [], 'setup' => ['capacity'], 'finish' => ['never_backed_up', 'not_restored'],
];
const COSTREL_HISTORY_STRS = ['run' => ['mode', 'brake'], 'verify' => [], 'restore' => [], 'plug' => [], 'setup' => [], 'finish' => []];

/* Text as valid UTF-8: bytes that are not become U+FFFD (names on the array are byte strings). */
function costrel_history_utf8(string $s): string {
  return costrel_utf8($s) ? $s : (string)json_decode((string)json_encode($s, JSON_INVALID_UTF8_SUBSTITUTE));
}

function costrel_history_path(): string { return COSTREL_PLG . '/history.jsonl'; }
function costrel_history_seen_path(): string { return COSTREL_VAR . '/seen.json'; }

/* Pure. One event from what a script hands in, or [null, error]. $in: the script's summary JSON
   (decoded) plus status and reason; $m: the model (the label as it is now). */
function costrel_history_event(string $kind, string $disk, string $status, array $in, array $m, int $now): array {
  if (!in_array($kind, COSTREL_HISTORY_KINDS, true)) return [null, "unknown kind $kind"];
  if ($kind === 'finish') { if ($disk !== '') return [null, 'finish has no disk']; }
  elseif (!costrel_is_id($disk) || !isset($m['disks'][$disk])) return [null, 'unknown cold disk'];
  if (!preg_match('/^[a-z_]{1,20}$/', $status)) return [null, 'invalid status'];
  $e = ['t' => $now, 'kind' => $kind, 'disk' => $disk, 'label' => $disk === '' ? '' : (string)$m['disks'][$disk]['label'], 'status' => $status];
  foreach (COSTREL_HISTORY_NUMS[$kind] as $k) if (isset($in[$k]) && (is_int($in[$k]) || is_float($in[$k]))) $e[$k] = (int)$in[$k];
  foreach (COSTREL_HISTORY_STRS[$kind] as $k) if (isset($in[$k]) && is_string($in[$k]) && preg_match('/^[a-z_]{1,20}$/', $in[$k])) $e[$k] = $in[$k];
  if (isset($in['detached']) && is_bool($in['detached'])) $e['detached'] = $in['detached'];
  if (isset($in['reason']) && is_string($in['reason']) && $in['reason'] !== '') {
    $r = preg_replace('/[\x00-\x1f\x7f]+/', ' ', costrel_history_utf8($in['reason']));
    $e['reason'] = preg_match('/^.{0,500}/us', $r, $mm) ? $mm[0] : '';
  }
  return [$e, null];
}

/* Appends an event; cuts the file when it grew too long. Returns errors. */
function costrel_history_add(string $kind, string $disk, string $status, array $in, ?int $now = null): array {
  $now = $now ?? time();
  [$e, $err] = costrel_history_event($kind, $disk, $status, $in, costrel_model(), $now);
  if ($err !== null) return [$err];
  if (!is_dir(COSTREL_PLG) && !@mkdir(COSTREL_PLG, 0755, true)) return ['cannot create ' . COSTREL_PLG];
  $fh = fopen(COSTREL_PLG . '/.history.lock', 'c');
  if (!$fh || !flock($fh, LOCK_EX)) return ['the history is locked'];
  try {
    $line = json_encode($e, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    // a line cut short (power cut during an append) is closed first, else this one would join it
    $f = costrel_history_path();
    clearstatcache(true, $f);
    if (is_file($f) && ($sz = (int)filesize($f)) > 0) {
      $h = @fopen($f, 'rb');
      if ($h) { fseek($h, $sz - 1); if (fread($h, 1) !== "\n") $line = "\n" . $line; fclose($h); }
    }
    if (@file_put_contents(costrel_history_path(), $line, FILE_APPEND) !== strlen($line)) return ['cannot write the history'];
    $all = @file(costrel_history_path(), FILE_IGNORE_NEW_LINES) ?: [];
    if (count($all) > COSTREL_HISTORY_MAX) costrel_write_if_changed(costrel_history_path(), implode("\n", array_slice($all, -COSTREL_HISTORY_KEEP)) . "\n");
    if ($disk !== '') {
      $seen = costrel_history_seen();
      $seen[$disk] = $now;
      costrel_write_if_changed(costrel_history_seen_path(), costrel_json((object)$seen));
    }
    return [];
  } catch (Throwable $t) {
    return [$t->getMessage()];
  } finally {
    flock($fh, LOCK_UN); fclose($fh);
  }
}

/* Every event, oldest first. */
function costrel_history_load(): array {
  $o = [];
  foreach (@file(costrel_history_path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
    $e = json_decode($l, true);
    if (is_array($e) && isset($e['t'], $e['kind'], $e['disk'], $e['status']) && is_int($e['t'])) $o[] = $e;
  }
  return $o;
}

/* disk => time of its last event (each event means the disk was attached). */
function costrel_history_seen(): array {
  $s = json_decode((string)@file_get_contents(costrel_history_seen_path()), true);
  if (is_array($s)) return array_filter($s, 'is_int');
  $o = [];
  foreach (costrel_history_load() as $e) if ($e['disk'] !== '') $o[(string)$e['disk']] = max($o[(string)$e['disk']] ?? 0, (int)$e['t']);
  try { costrel_write_if_changed(costrel_history_seen_path(), costrel_json((object)$o)); } catch (Throwable $t) { /* RAM: next time */ }
  return $o;
}

/* Pure. The tab's view: the newest events first (of one disk, or all; before $before), at most
   $limit, whether there are more; per cold disk the last event of each kind; the disks for the
   filter (retired ones too, while they have events). */
function costrel_history_view(array $events, array $m, string $disk, int $before, int $limit): array {
  $last = []; $known = [];
  foreach ($events as $e) {
    if ($e['disk'] === '') continue;
    $last[(string)$e['disk']][(string)$e['kind']] = $e;
    $known[(string)$e['disk']] = (string)$e['label'];
  }
  $sel = [];
  for ($i = count($events) - 1; $i >= 0; $i--) {
    $e = $events[$i];
    if ($disk !== '' && $e['disk'] !== $disk) continue;
    if ($before > 0 && $e['t'] >= $before) continue;
    $sel[] = $e;
    if (count($sel) > $limit) break;
  }
  $more = count($sel) > $limit;
  $disks = [];
  foreach ($m['disks'] as $id => $d) {
    $id = (string)$id;
    if (($d['state'] ?? '') === 'retired' && !isset($known[$id])) continue;
    $disks[] = ['id' => $id, 'label' => (string)$d['label'], 'state' => (string)$d['state'], 'last' => (object)($last[$id] ?? [])];
  }
  foreach ($known as $id => $label) if (!isset($m['disks'][$id])) $disks[] = ['id' => $id, 'label' => $label, 'state' => 'gone', 'last' => (object)($last[$id] ?? [])];
  return ['events' => array_slice($sel, 0, $limit), 'more' => $more, 'disks' => $disks];
}

/* ---- logs --------------------------------------------------------------------------------- */

const COSTREL_LOGS = ['run', 'verify', 'restore', 'auto', 'setup', 'watch'];
const COSTREL_LOG_TAIL = 262144;   // bytes shown of a log (its end)

/* The log files there are: [{name, file, size, mtime}], newest first; name = <log>[.1]. */
function costrel_log_list(): array {
  $o = [];
  foreach (COSTREL_LOGS as $n) foreach (['', '.1'] as $suf) {
    $f = COSTREL_LOG . "/$n.log$suf";
    clearstatcache(true, $f);
    if (is_file($f)) $o[] = ['name' => $n . $suf, 'file' => "$n.log$suf", 'size' => (int)filesize($f), 'mtime' => (int)filemtime($f)];
  }
  usort($o, static fn($a, $b) => $b['mtime'] <=> $a['mtime'] ?: strcmp($a['name'], $b['name']));
  return $o;
}

/* The end of one log by its name (one of costrel_log_list's), whole lines; null when unknown. */
function costrel_log_read(string $name): ?array {
  if (!preg_match('/^(' . implode('|', COSTREL_LOGS) . ')(\.1)?$/', $name, $mm)) return null;
  $f = COSTREL_LOG . '/' . $mm[1] . '.log' . ($mm[2] ?? '');
  if (!is_file($f)) return null;
  $size = (int)filesize($f);
  $fh = @fopen($f, 'rb');
  if (!$fh) return null;
  $cut = $size > COSTREL_LOG_TAIL;
  if ($cut) fseek($fh, $size - COSTREL_LOG_TAIL);
  $t = (string)stream_get_contents($fh);
  fclose($fh);
  if ($cut && ($p = strpos($t, "\n")) !== false) $t = substr($t, $p + 1);
  return ['name' => $name, 'size' => $size, 'cut' => $cut, 'content' => costrel_history_utf8($t)];
}
