<?php
/* costrel - helpers of the WebGUI (pages, api.php, the dashboard tile): assets, CSRF token, settings
   form, scripts started by the API. Shive's structure (docs/ARCHITECTURE.md, GUI). */
declare(strict_types=1);
require_once __DIR__ . '/base.php';
require_once __DIR__ . '/i18n.php';

const COSTREL_WEB = '/plugins/costrel';

/* Marks an English string for the catalog that is translated later, where it is shown (t() in JS);
   test/i18n.php collects them. */
function costrel_N(string $s): string { return $s; }

/* An asset URL with a content hash: the package zeroes every mtime, so the browser would keep an
   old file after an update. */
function costrel_asset(string $rel): string {
  $f = dirname(__DIR__) . '/' . $rel;
  return COSTREL_WEB . '/' . $rel . '?v=' . (is_file($f) ? substr(md5_file($f), 0, 10) : '0');
}

/* Unraid's CSRF token (var.ini). Unraid's own PHP prepend checks it on every POST as csrf_token;
   api.php checks it again, also from the X-Costrel-Csrf header. */
function costrel_csrf_token(): string {
  $v = costrel_ini_read(COSTREL_EMHTTP . '/var.ini');
  return trim((string)($v['csrf_token'] ?? ''), "\"' ");
}

/* The Options tab: every setting with its group, label, unit and hint (English; translated where
   shown). The order of the groups is the order on the page. */
function costrel_cfg_form(): array {
  return [
    ['group' => costrel_N('Automation'), 'keys' => [
      'AUTO_RUN'            => ['label' => costrel_N('Start when plugged in'), 'kind' => 'yesno', 'hint' => costrel_N('plugging in a cold disk starts its run; off: start it in the Overview')],
      'VERIFY_AUTO_DAYS'    => ['label' => costrel_N('Verify when plugged in'), 'kind' => 'num', 'unit' => costrel_N('days'), 'hint' => costrel_N('after the run, when the last verify is older; 0 = never')],
      'RUN_FULL_EVERY'      => ['label' => costrel_N('Full comparison every'), 'kind' => 'num', 'unit' => costrel_N('runs'), 'hint' => costrel_N('the other runs compare only what the watcher saw change; 1 = always')],
    ]],
    ['group' => costrel_N('Reminders'), 'keys' => [
      'REMIND_PENDING_DAYS' => ['label' => costrel_N('Pending changes older than'), 'kind' => 'num', 'unit' => costrel_N('days'), 'hint' => costrel_N('remind to plug in the disk they wait for; 0 = off')],
      'REMIND_UNSEEN_DAYS'  => ['label' => costrel_N('Not plugged in for'), 'kind' => 'num', 'unit' => costrel_N('days'), 'hint' => costrel_N('a gentle reminder, so that it runs now and then and shows it still works; 0 = off')],
      'INVENTORY_WARN_DAYS' => ['label' => costrel_N('Inventory older than'), 'kind' => 'num', 'unit' => costrel_N('days'), 'hint' => costrel_N('warn when an array disk was never spinning when Costrel looked')],
    ]],
    ['group' => costrel_N('Assignment'), 'keys' => [
      'ASSIGN_BUFFER_PCT'   => ['label' => costrel_N('Room left for growth'), 'kind' => 'num', 'unit' => '%', 'step' => '0.1', 'hint' => costrel_N('of each cold disk, when units are placed')],
      'ASSIGN_HARD_PCT'     => ['label' => costrel_N('Never fill a disk beyond'), 'kind' => 'num', 'unit' => '%', 'hint' => costrel_N('a run stops a unit that would go beyond')],
    ]],
    ['group' => costrel_N('Brake'), 'keys' => [
      'BRAKE_FILES_PCT'     => ['label' => costrel_N('Files deleted or overwritten'), 'kind' => 'num', 'unit' => '%', 'step' => '0.1', 'hint' => costrel_N('of a cold disk\'s files in one run; more stops the run')],
      'BRAKE_BYTES_PCT'     => ['label' => costrel_N('Data deleted or overwritten'), 'kind' => 'num', 'unit' => '%', 'step' => '0.1', 'hint' => costrel_N('of a cold disk\'s data in one run; more stops the run')],
      'RUN_GONE_GRACE_DAYS' => ['label' => costrel_N('Keep vanished folders'), 'kind' => 'num', 'unit' => costrel_N('days'), 'hint' => costrel_N('on the cold disk after they left the array; 0 = delete at the next run')],
    ]],
    ['group' => costrel_N('Watcher and inventory'), 'keys' => [
      'WATCH_QUIET_MIN'     => ['label' => costrel_N('Pending once quiet for'), 'kind' => 'num', 'unit' => costrel_N('minutes'), 'hint' => costrel_N('a folder still being written does not count yet')],
      'INVENTORY_MAX_AGE_H' => ['label' => costrel_N('Scan a spinning disk after'), 'kind' => 'num', 'unit' => costrel_N('hours'), 'hint' => costrel_N('checked every 15 minutes; a sleeping disk is never woken')],
      'INVENTORY_FLASH_KEEP'=> ['label' => costrel_N('Inventories on the flash'), 'kind' => 'num', 'hint' => costrel_N('the newest and the ones before it')],
      'INVENTORY_KEEP_DAILY'=> ['label' => costrel_N('Daily copies on the array'), 'kind' => 'num', 'hint' => costrel_N('in the share costrel of every array disk')],
      'INVENTORY_KEEP_WEEKLY'=> ['label' => costrel_N('Weekly copies on the array'), 'kind' => 'num', 'hint' => costrel_N('in the share costrel of every array disk')],
    ]],
  ];
}

/* A script in the background, detached from the web server: no shell, arguments as an array. */
function costrel_spawn(array $argv): bool {
  $cmd = 'setsid ' . implode(' ', array_map('escapeshellarg', $argv)) . ' </dev/null >/dev/null 2>&1 &';
  exec($cmd, $o, $rc);
  return $rc === 0;
}
/* A script in the foreground (stop, release, setup): rc, the last line it logged, its stdout.
   The line loses time, pid, "FATAL:" and the script's own prefix ("setup: "): the person just
   asked for that very thing, and the catalog holds the sentence (reply() translates it). */
function costrel_script(array $argv, ?string &$stdout = null): array {
  // stderr into a file, not a pipe: a script that logs more than a pipe holds (64 KiB) before it
  // prints its result would wait for us while we wait for its stdout (costrel-assign: one line a unit)
  $ef = @tempnam(sys_get_temp_dir(), 'costrel-script');
  if ($ef === false) return [127, 'cannot start ' . basename($argv[0])];
  $p = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $ef, 'w']], $pipes);
  if (!is_resource($p)) { @unlink($ef); return [127, 'cannot start ' . basename($argv[0])]; }
  $stdout = (string)stream_get_contents($pipes[1]);
  fclose($pipes[1]);
  $rc = proc_close($p);
  $err = (string)@file_get_contents($ef);
  @unlink($ef);
  $lines = array_values(array_filter(array_map('trim', explode("\n", $err))));
  $last = $lines ? preg_replace(['/^\S+ \S+ (?:\[\d+\] )?(?:FATAL: )?/', '/^' . COSTREL_SCRIPT_PREFIX . '/'], '', end($lines)) : '';
  return [$rc, $last];
}
