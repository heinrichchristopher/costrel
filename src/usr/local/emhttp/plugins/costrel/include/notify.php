<?php
/* costrel - the words at the end of a run, a verify or a restore: the notification (level, subject,
   one message per line) and the log line. Pure, so test/run.sh checks every status in English and
   German; the scripts call it through `cli.php job-note` (lib/attach.sh cd_job_note) and
   cd_notify translates each line on the way out. Sizes in the unit that fits (costrel_size_parts:
   "7.35 TB", "1.05 GB"; number and unit apart, so German writes the decimal comma). Every line is one whole message: the catalog
   (include/lang/de_DE.json) holds it as a format, the log stays English. */
declare(strict_types=1);
require_once __DIR__ . '/base.php';

/* $kind run|verify|restore; $status the job's end status; $s its summary (label, numbers);
   $keep: the disk stays attached (--keep); $min: the duration ("3 min").
   Returns [level normal|warning|alert, subject, lines, log line ('' = none)]. */
function costrel_job_note(string $kind, string $status, array $s, bool $keep, string $min): array {
  $l = (string)($s['label'] ?? '');
  $n = static fn(string $k): int => (int)($s[$k] ?? 0);
  $status = $status === '' ? 'error' : $status;
  if ($kind === 'run') {
    $files = isset($s['files']) ? (string)(int)$s['files'] : '?';
    $fill = "$files files on the disk, {$n('copied')}/{$n('units')} units copied, {$n('deleted')} deleted";
    $out = $keep ? 'it stays attached' : 'it can be removed';
    return match ($status) {
      'ok'      => ['normal', "Costrel: $l done", [$fill, "done in $min - $out"], "run: $l done in $min: $fill - $out"],
      'warning' => ['warning', "Costrel: $l done with warnings", [$fill, "see /var/log/costrel/run.log - $out"], "run: $l done with warnings in $min: $fill - $out"],
      'stopped' => ['normal', "Costrel: $l stopped", [$fill, 'it can be removed; the next run continues'],
                    "run: $l stopped after $min: $fill - it can be removed, the next run continues"],
      'brake'   => ['alert', "Costrel: $l braked", ['nothing was written - see /var/log/costrel/run.log'], ''],
      'nospace' => ['alert', "Costrel: $l is full", [$fill, 'some units did not fit'], "run: $l is full: some units did not fit"],
      default   => ['alert', "Costrel: $l failed", ["status $status - see /var/log/costrel/run.log"], "run: $l failed ($status) - the disk stays attached"],
    };
  }
  if ($kind === 'verify') {
    [$num, $unit] = costrel_size_parts($n('bytes'));
    $fill = "{$n('files')} files ($num $unit) in {$n('done')}/{$n('units')} units";
    $pend = $n('pending') > 0 ? "{$n('pending')} not backed up yet (the next run)" : '';
    switch ($status) {
      case 'ok':
        return ['normal', "Costrel: $l verified", array_values(array_filter(["$fill, no differences", $pend, "done in $min - it can be removed"])),
                "verify: $l verified in $min: $fill, no differences" . ($pend !== '' ? "; $pend" : '') . ' - it can be removed'];
      case 'stopped':
        return ['normal', "Costrel: $l verify stopped", ["$fill so far", 'it can be removed; the next verify continues'],
                "verify: $l stopped after $min: $fill so far - it can be removed, the next verify continues"];
      case 'differs':
        $d = $n('differs') === 1 ? '1 file differs' : "{$n('differs')} files differ";
        $part = !empty($s['complete']) ? '' : "stopped after {$n('done')}/{$n('units')} units; the next verify continues";
        return ['alert', "Costrel: $l - $d", array_values(array_filter(['same size and time, other content: bit rot on the array or on the disk', $part,
                                                                        'see costrel-verify show - nothing was changed; it can be removed'])),
                "verify: $l: $d between the array and the cold disk (same size and time, other content)" . ($part !== '' ? " ($part)" : '') . " - costrel-verify show $l"];
      default:
        return ['alert', "Costrel: $l verify failed", ["status $status - see /var/log/costrel/verify.log"], "verify: $l failed ($status) - the disk stays attached"];
    }
  }
  // restore
  [$num, $unit] = costrel_size_parts($n('bytes'));
  $fill = $n('restored') === 1 ? "1 file ($num $unit) restored and checked" : "{$n('restored')} files ($num $unit) restored and checked";
  $others = array_values(array_filter((array)($s['others'] ?? []), 'is_array'));
  $next = $others
    ? 'still to restore: ' . implode(', ', array_map(static fn($o) => (string)($o['label'] ?? '') . ' (' . ((int)($o['files'] ?? 0) === 1 ? '1 file' : (int)($o['files'] ?? 0) . ' files') . ')', $others))
    : 'nothing else on the cold disks - then costrel-restore finish';
  $none = $n('none') === 1 ? '1 file was never backed up (re-acquire list)' : ($n('none') > 1 ? "{$n('none')} files were never backed up (re-acquire list)" : '');
  $nextLog = $next . ($none !== '' ? "; $none" : '');
  switch ($status) {
    case 'ok':
      return ['normal', "Costrel: $l restored", array_values(array_filter([$fill, $next, $none])), "restore: $l done in $min: $fill - it can be removed; $nextLog"];
    case 'partial':
      $m = $n('missing');
      return ['warning', $m === 1 ? "Costrel: $l restored, 1 file not readable" : "Costrel: $l restored, $m files not readable",
              [$fill, "run the restore of $l again to retry; see /var/log/costrel/restore.log"],
              "restore: $l done in $min: $fill; $m not readable from the cold disk - run it again to retry; $nextLog"];
    case 'stopped':
      return ['normal', "Costrel: $l restore stopped", ["$fill so far", 'it can be removed; the next restore from it continues'],
              "restore: $l stopped after $min: $fill so far - it can be removed, the next restore from it continues"];
    case 'differs':
      $d = $n('differs') === 1 ? '1 restored file differs' : "{$n('differs')} restored files differ";
      return ['alert', "Costrel: $l - $d", ['the copy on the array is not what the cold disk holds', 'see costrel-restore show; it can be removed'],
              "restore: $l: $d from the cold disk after the copy - costrel-restore show"];
    default:
      return ['alert', "Costrel: $l restore failed", ["status $status - see /var/log/costrel/restore.log"], "restore: $l failed ($status) - the disk stays attached"];
  }
}
