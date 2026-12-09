<?php
/* costrel - progress of the job that runs right now (a run, verify or restore; one at a time), for
   the WebGUI and the dashboard tile. Nothing here writes: the job leaves its traces in RAM and this
   only reads them (Shive's progress.php).
   - run/active.json (scripts/lib/attach.sh): disk, label, kind, pid, started - from the mount on
   - <kind dir>/progress (run_progress in scripts/lib/run.sh): phase, item, bytes done before the
     item, since; a copy of the run also has rsync --info=progress2 in copy-<item>.out, and the
     bytes each item sends in brake.json (xfer)
   Job: kind, disk, label, phase, item (unit), step [n, of], done, total (bytes), pct, rate
   (bytes/s), eta (s), started. pct/eta stay null where nothing can be measured. */
declare(strict_types=1);
require_once __DIR__ . '/base.php';
require_once __DIR__ . '/run.php';
require_once __DIR__ . '/verify.php';
require_once __DIR__ . '/restore.php';

function costrel_active_path(): string { return COSTREL_VAR . '/run/active.json'; }

/* The job, or null when none runs (no active.json, or its process is gone). */
function costrel_progress(?int $now = null): ?array {
  $now = $now ?? time();
  $a = json_decode((string)@file_get_contents(costrel_active_path()), true);
  if (!is_array($a) || !costrel_is_id((string)($a['disk'] ?? '')) || !is_dir('/proc/' . (int)($a['pid'] ?? 0))) return null;
  $disk = (string)$a['disk']; $kind = (string)($a['kind'] ?? 'run');
  if (!in_array($kind, ['run', 'verify', 'restore'], true)) return null;
  $started = (int)($a['started'] ?? 0);
  $job = ['kind' => $kind, 'disk' => $disk, 'label' => (string)($a['label'] ?? ''), 'started' => $started, 'phase' => 'start',
          'item' => null, 'step' => null, 'done' => null, 'total' => null, 'pct' => null, 'rate' => null, 'eta' => null];
  $dir = ['run' => costrel_run_dir($disk), 'verify' => costrel_verify_dir($disk), 'restore' => costrel_restore_dir($disk)][$kind];
  $pf = "$dir/progress";
  // a line from an earlier job of this disk is not this one's
  if (!is_file($pf) || (int)@filemtime($pf) < $started - 1) return $job;
  $c = explode("\t", trim((string)@file_get_contents($pf))) + ['', '', '0', '0'];
  $job['phase'] = $c[0];
  $items = match ($kind) {
    'run' => costrel_run_load_plan($disk)['copy'] ?? [],
    'verify' => costrel_verify_items_load($disk)['items'] ?? [],
    'restore' => costrel_restore_items_load($disk)['items'] ?? [],
  };
  if ($c[1] !== '' && isset($items[$c[1]])) {
    $keys = array_map('strval', array_keys($items));
    $pos = (int)array_search($c[1], $keys, true);
    $job['item'] = (string)$items[$c[1]]['unit'];
    $job['step'] = [$pos + 1, count($items)];
    $job['pct'] = round($pos * 100 / max(1, count($items)), 1);     // by units, unless bytes say more
  }
  if ($kind === 'run' && $c[0] === 'copy' && $c[1] !== '') {
    $b = json_decode((string)@file_get_contents("$dir/brake.json"), true);
    $total = is_array($b) ? (int)($b['xfer_bytes'] ?? 0) : 0;
    if ($total > 0) {
      $cur = costrel_progress_rsync("$dir/copy-{$c[1]}.out");
      $item = (int)($b['xfer'][$c[1]] ?? 0);
      $done = (int)$c[2] + min($cur, $item > 0 ? $item : $cur);
      $job['done'] = $done; $job['total'] = $total;
      $job['pct'] = min(99.9, round($done * 100 / $total, 1));
      $since = (int)$c[3];
      if ($since > 0 && $done > 0) {
        $job['rate'] = (int)round($done / max(1, $now - $since));
        if ($job['rate'] > 0) $job['eta'] = max(0, (int)round(($total - $done) / $job['rate']));
      }
    }
  }
  return $job;
}

/* rsync --info=progress2 (--no-human-readable): "\r      1234567B  43%  4097970B/s    0:01:23", the
   newest at the end; older rsync prints the bytes with separators. Bytes of this item so far. */
function costrel_progress_rsync(string $file): int {
  $size = @filesize($file);
  if (!$size) return 0;
  $fh = @fopen($file, 'r');
  if (!$fh) return 0;
  if ($size > 4096) fseek($fh, -4096, SEEK_END);
  $buf = (string)fread($fh, 4096); fclose($fh);
  foreach (array_reverse(preg_split('/[\r\n]+/', $buf)) as $l) {
    if (preg_match('#^\s*([\d,.]+)B?\s+\d+%\s+\S+\s+\d+:\d{2}:\d{2}#', $l, $m)) return (int)str_replace([',', '.'], '', $m[1]);
  }
  return 0;
}
