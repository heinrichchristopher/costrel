<?php
/* Cases for the end of a job in words (include/notify.php).
   php test/note-cases.php         JSON keyed by case, for test/run.sh
   php test/note-cases.php lines   every subject and line of every kind, status and variant, one per
                                   line - test/run.sh checks that each one has German */
declare(strict_types=1);
require_once '/usr/local/emhttp/plugins/costrel/include/notify.php';

$run = ['label' => 'm1', 'files' => 85, 'copied' => 21, 'units' => 21, 'deleted' => 0];
$ver = ['label' => 'm1', 'files' => 85, 'bytes' => 1052771429, 'done' => 21, 'units' => 21, 'pending' => 0, 'differs' => 0, 'complete' => true];
$res = ['label' => 'm1', 'restored' => 27, 'bytes' => 3100000000, 'missing' => 0, 'differs' => 0, 'none' => 0, 'others' => []];
$note = static fn(string $k, string $st, array $s, bool $keep = false) => costrel_job_note($k, $st, $s, $keep, '3 min');

if (($argv[1] ?? '') === 'lines') {
  $variants = [
    'run'     => [$run, ['label' => 'm1'] /* no numbers (refused before the summary) */, ['files' => 1, 'copied' => 1, 'units' => 1, 'deleted' => 1] + $run],
    'verify'  => [$ver, ['bytes' => 7347830000000] + $ver, ['pending' => 1, 'differs' => 1, 'complete' => false, 'done' => 7] + $ver, ['pending' => 4, 'differs' => 3] + $ver],
    'restore' => [$res, ['restored' => 1, 'missing' => 1, 'differs' => 1, 'none' => 1, 'others' => [['label' => 'm2', 'files' => 1]]] + $res,
                  ['missing' => 5, 'differs' => 2, 'none' => 3, 'others' => [['label' => 'm2', 'files' => 4], ['label' => 'm3', 'files' => 1]]] + $res],
  ];
  $statuses = ['run' => ['ok', 'warning', 'stopped', 'brake', 'nospace', 'error', 'interrupted', ''],
               'verify' => ['ok', 'stopped', 'differs', 'error', 'interrupted'],
               'restore' => ['ok', 'partial', 'stopped', 'differs', 'error', 'interrupted']];
  $out = [];
  foreach ($statuses as $k => $sts) foreach ($sts as $st) foreach ($variants[$k] as $s) foreach ([false, true] as $keep) {
    [, $subject, $lines] = $note($k, $st, $s, $keep);
    $out[$subject] = true;
    foreach ($lines as $l) $out[$l] = true;
  }
  echo implode("\n", array_keys($out)), "\n";
  exit;
}

$o = [];
$o['run_ok'] = $note('run', 'ok', $run);
$o['run_ok_keep'] = $note('run', 'ok', $run, true);
$o['run_brake'] = $note('run', 'brake', $run);
$o['run_none'] = $note('run', '', ['label' => 'm1']);
$o['verify_ok_pending'] = $note('verify', 'ok', ['pending' => 3] + $ver);
$o['verify_ok_tb'] = $note('verify', 'ok', ['files' => 429, 'bytes' => 7347830000000, 'done' => 185, 'units' => 185] + $ver);
$o['verify_differs_part'] = $note('verify', 'differs', ['differs' => 1, 'complete' => false, 'done' => 7] + $ver);
$o['restore_ok'] = $note('restore', 'ok', ['none' => 2, 'others' => [['label' => 'm2', 'files' => 1], ['label' => 'm3', 'files' => 4]]] + $res);
$o['restore_partial1'] = $note('restore', 'partial', ['missing' => 1, 'restored' => 1] + $res);
$o['restore_partialN'] = $note('restore', 'partial', ['missing' => 2] + $res);
echo json_encode($o, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
