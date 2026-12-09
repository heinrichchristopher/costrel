<?php
/* costrel - AJAX endpoint of the WebGUI and the dashboard tile. Every answer is JSON; messages are
   English where they are made and translated on the way out (reply()).
     GET  ?op=...                       read
     POST op=... + csrf_token           change. Unraid's local_prepend.php checks the field and then
                                        removes it from $_POST, so api.php checks the header
                                        X-Costrel-Csrf (js/costrel.js sends both; VM 04.12.2026)
   Ops:
     status        everything the Overview and the tile show (include/status.php)
     progress      the job that runs now, or null (polled every few seconds while one runs)
     run           POST disk=<id> [full=1]: start the run of an attached cold disk (it waits for a
                   job that runs: one at a time); full: compare every unit
     verify        POST disk=<id> [restart=1]: start or continue its verify
     stop          POST disk=<id>: stop the run, verify or restore of that disk
     eject         POST disk=<id>: a plugged-in disk without a job is put to sleep and detached
                   (costrel-run eject)
     verify_discard POST disk=<id>: drop its open verify (costrel-verify discard); a verify that
                   runs is stopped first, in the background -> {discarded, later}
     release       POST disk=<id>: let its next run pass the brake once, and start it
     setup_list    the attached disks with the verdict of "set up disk" (costrel-setup list)
     setup         POST serial=<serial> confirm=<label> and disk=<planned id> | source=<id> label=<label>:
                   erases that disk and makes it a cold disk (costrel-setup disk)
     assign        the Assignment tab: sources, their sets with the load of each disk, every unit
                   with its disk, the shares a source can be made of, the job that runs
     source_add    POST share=<one of the free shares> [depth=1-8, default its split level]; the
                   watcher starts again on the new set of shares, the inventory reads the new
                   share from the disks that run, the assignment places its units
     source_remove POST source=<id>: only a source without cold disks; the watcher starts again;
                   the last one also removes the share costrel (costrel-share --remove) -> share_removed
     source_excludes POST source=<id> excludes=<one pattern per line>: the source's exclusion
                   patterns (include/exclude.php); a change places the units again
     disk_plan     POST source=<id> label=<label> size=<e.g. 8TB>: a planned disk at the end of the set
     disk_edit     POST disk=<planned id> label size
     disk_unplan   POST disk=<planned id>
     unit_move     POST source=<id> unit=<unit> disk=<id>: the unit to another disk of its set
     unit_split    POST source=<id> unit=<unit>: one level deeper; unit_join: the split unit again
                   The Assignment tab's changes are refused while a job runs (a run works with the
                   table it read at its start). Changes that place units again run costrel-assign
                   (--no-wake); its trouble comes back as `hint`, the change itself stands.
     restore       the Restore tab: the array check, Unraid's steps, the plan that fits, per cold disk
                   its part, restore state and last result, what keeps the finish, the finished
                   restores; the probe's slots (include/restore.php costrel_restore_view_build)
     restore_plan  POST [probe=diskN]: the restore plan (costrel-plan; once the array runs it reads
                   /mnt/user); probe: what a failure of diskN would mean (touches no disk), only without a
                   failed disk
     restore_mark  POST slot=diskN: restore mode for that array disk by hand (costrel-restore mark):
                   Unraid does not report it as failed, but it lost files
     restore_run   POST disk=<id> [user=1]: restore from that attached cold disk (it waits for a job
                   that runs); user: through /mnt/user, Unraid places the files
     restore_finish POST [force=1]: end the restore (costrel-restore finish, in the background: it
                   scans every array disk); a refusal goes to the history
     reacquire     id=current|<id of a finished restore>: the re-acquire list as a text file
     history       the History tab: every event, newest first (the file holds at most
                   COSTREL_HISTORY_MAX; the browser filters and pages), per cold disk the last
                   event of each kind (include/history.php)
     logs          the log files there are (name, size, time); log name=<run|verify|restore|auto|
                   setup|watch>[.1]: the end of that log (by name, never a path)
     config        settings, their form (groups, labels, units, ranges)
     config_save   POST config=<JSON key => value>: checked, written only when changed; AUTO_RUN
                   works at once (the trigger reads it; the udev rule is always in place) */
declare(strict_types=1);
require_once __DIR__ . '/gui.php';
require_once __DIR__ . '/auto.php';
require_once __DIR__ . '/status.php';
require_once __DIR__ . '/assign.php';
require_once __DIR__ . '/history.php';
require_once __DIR__ . '/restore.php';

header('Content-Type: application/json; charset=utf-8');
$ident = costrel_ini_read('/boot/config/ident.cfg');
date_default_timezone_set(($ident['timeZone'] ?? '') !== '' && in_array($ident['timeZone'], timezone_identifiers_list(), true) ? $ident['timeZone'] : 'UTC');

function reply(array $v, int $code = 200): never {
  http_response_code($code);
  echo json_encode(costrel_tr_reply($v), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  exit;
}
function fail(string $msg, int $code = 400): never { reply(['ok' => false, 'error' => $msg], $code); }
function errs(array $e): never { reply(['ok' => false, 'error' => implode('; ', $e), 'errors' => $e], 400); }
// Unraid's PHP shows no errors: an uncaught one would answer with an empty page
set_exception_handler(static function (Throwable $t): void {
  reply(['ok' => false, 'error' => 'internal error: ' . $t->getMessage() . ' (' . basename($t->getFile()) . ':' . $t->getLine() . ')'], 500);
});

$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$in = $post ? $_POST : $_GET;
if ($post) {
  $want = costrel_csrf_token();
  $got = (string)($in['csrf_token'] ?? ($_SERVER['HTTP_X_COSTREL_CSRF'] ?? ''));
  if ($want === '' || !hash_equals($want, $got)) fail('invalid csrf token - reload the page', 403);
}
$op = (string)($in['op'] ?? '');
$json = static fn(string $k) => json_decode((string)($in[$k] ?? 'null'), true);
$needPost = static function () use ($post): void { if (!$post) fail('this needs POST', 405); };
/* The active cold disk named by the request (id only: free text never reaches a script). */
$disk = static function () use ($in): array {
  $id = (string)($in['disk'] ?? '');
  $d = costrel_is_id($id) ? (costrel_model()['disks'][$id] ?? null) : null;
  if (!is_array($d) || ($d['state'] ?? '') !== 'active') fail('unknown cold disk');
  return ['id' => $id] + $d;
};
/* The Assignment tab: a change waits for the job that runs. */
$idle = static function (): void {
  $j = costrel_progress();
  if ($j !== null) fail("wait until the job on {$j['label']} has ended");
};
/* A source of the model, by its id. */
$source = static function () use ($in): string {
  $id = (string)($in['source'] ?? '');
  if (!costrel_is_id($id) || !isset(costrel_model()['sources'][$id])) fail('unknown source');
  return $id;
};
/* A planned disk, by its id. */
$planned = static function () use ($in): string {
  $id = (string)($in['disk'] ?? '');
  if (!costrel_is_id($id) || (costrel_model()['disks'][$id]['state'] ?? '') !== 'planned') fail('unknown planned disk');
  return $id;
};
/* The planning of cold disks waits for a complete array inventory: the assignment places the units it
   knows first-fit and keeps what it placed, so a disk missing from the inventory (asleep when it
   was made) would skew the whole set. */
function costrel_api_inventory_complete(): void {
  $array = costrel_array_read();
  [$g] = costrel_inv_latest($array, false);
  $missing = costrel_inv_missing($array, $g['slots']);
  if ($missing) fail('the array inventory is incomplete: read ' . implode(', ', array_keys($missing)) . ' first (Overview, Inventory)');
}
/* Places the units again after a change of the set or of a split (logged like every assignment).
   Without an inventory there is nothing to place yet. Returns a hint or null. */
function costrel_api_assign(): ?string {
  if (!costrel_inv_candidates(null, false)) return 'the units are placed after the first array inventory';
  [$rc, $msg] = costrel_script([COSTREL_SCRIPTS . '/costrel-assign', '--no-wake']);
  $why = $msg ?: "exit $rc";
  return $rc === 0 || $rc === 2 ? null : "the assignment could not run: $why";
}
/* The watcher on the new set of shares, detached. For a new source also the inventory of it and
   the assignment: the inventory runs the assignment only when it changed, and a share that was a
   source before is unchanged in it (VM 04.12.2026: re-added, its units came only with the next
   change). */
function costrel_api_watch(bool $inventory): void {
  costrel_spawn($inventory ? ['bash', '-c', '"$0" restart; "$1" --all; "$2" --no-wake', COSTREL_SCRIPTS . '/costrel-watch',
                              COSTREL_SCRIPTS . '/costrel-inventory', COSTREL_SCRIPTS . '/costrel-assign']
                           : [COSTREL_SCRIPTS . '/costrel-watch', 'restart']);
}

switch ($op) {
  case 'status':   reply(costrel_status());
  case 'progress': reply(['ok' => true, 'job' => costrel_progress()]);

  case 'run': case 'verify': case 'release':
    $needPost();
    $d = $disk();
    if (!costrel_status_attached([$d['id'] => (string)($d['serial'] ?? '')])) fail("plug in {$d['label']} first");
    $job = costrel_progress();
    if ($job !== null && $job['disk'] === $d['id']) fail("{$d['label']} is busy");
    if ($op === 'release') {
      [$rc, $msg] = costrel_script([COSTREL_SCRIPTS . '/costrel-run', 'release', $d['id']]);
      if ($rc !== 0) fail($msg ?: 'the brake could not be released');
    }
    $argv = $op === 'verify' ? [COSTREL_SCRIPTS . '/costrel-verify', $d['id'], '--wait'] : [COSTREL_SCRIPTS . '/costrel-run', $d['id'], '--wait'];
    if ($op === 'run' && !empty($in['full'])) $argv[] = '--full';
    if ($op === 'verify' && !empty($in['restart'])) $argv[] = '--restart';
    if (!costrel_spawn($argv)) fail('could not start');
    reply(['ok' => true, 'queued' => $job !== null]);

  case 'stop':
    $needPost();
    $d = $disk();
    $job = costrel_progress();
    if ($job === null || $job['disk'] !== $d['id']) fail("nothing runs on {$d['label']}");
    [$rc, $msg] = costrel_script([COSTREL_SCRIPTS . '/costrel-' . $job['kind'], 'stop', $d['id']]);
    if ($rc !== 0) fail($msg ?: 'could not stop');
    reply(['ok' => true]);

  case 'eject':
    $needPost();
    $d = $disk();
    if (!costrel_status_attached([$d['id'] => (string)($d['serial'] ?? '')])) fail("{$d['label']} is not plugged in");
    $job = costrel_progress();
    if ($job !== null && $job['disk'] === $d['id']) fail("{$d['label']} is busy");
    if (in_array($d['id'], costrel_status_queue($job['disk'] ?? null), true)) fail("a job waits for {$d['label']}");
    [$rc, $msg] = costrel_script([COSTREL_SCRIPTS . '/costrel-run', 'eject', $d['id']]);
    if ($rc !== 0) fail($msg ?: 'could not eject');
    reply(['ok' => true]);

  case 'verify_discard':
    $needPost();
    $d = $disk();
    $job = costrel_progress();
    if ($job !== null && $job['disk'] === $d['id'] && $job['kind'] === 'verify') {
      // it ends after its current unit: the script waits for that, the page sees it in the status
      if (!costrel_spawn([COSTREL_SCRIPTS . '/costrel-verify', 'discard', $d['id']])) fail('could not start');
      reply(['ok' => true, 'discarded' => false, 'later' => true]);
    }
    [$rc, $msg] = costrel_script([COSTREL_SCRIPTS . '/costrel-verify', 'discard', $d['id']]);
    if ($rc !== 0) fail($msg ?: 'the open verify could not be discarded');
    reply(['ok' => true, 'discarded' => costrel_verify_open($d['id']) === 0, 'later' => false]);

  case 'restore':
    reply(['ok' => true] + costrel_restore_view());

  case 'restore_plan':
    $needPost();
    @set_time_limit(0);
    $idle();
    if (costrel_restore_finishing()) fail('the restore is being finished');
    $r = costrel_restore_check(false);
    $probe = (string)($in['probe'] ?? '');
    if ($probe !== '') {
      if ($r['open'] || costrel_restore_slots()) fail('a restore is open: its plan is the one that counts');
      if (!preg_match('/^disk[1-9][0-9]{0,2}$/', $probe)) fail('unknown array disk');
      $argv = [COSTREL_SCRIPTS . '/costrel-plan', '--probe', $probe];
    } else {
      if (!$r['open']) fail('no failed disk: there is nothing to restore');
      $argv = [COSTREL_SCRIPTS . '/costrel-plan'];
    }
    [$rc, $msg] = costrel_script($argv);
    if ($rc !== 0) fail($msg ?: 'the plan could not be made');
    reply(['ok' => true]);

  case 'restore_mark':
    $needPost();
    $idle();
    if (costrel_restore_finishing()) fail('the restore is being finished');
    $slot = (string)($in['slot'] ?? '');
    if (!preg_match('/^disk[1-9][0-9]{0,2}$/', $slot)) fail('unknown array disk');
    [$rc, $msg] = costrel_script([COSTREL_SCRIPTS . '/costrel-restore', 'mark', $slot]);
    if ($rc !== 0) fail($msg ?: 'restore mode could not be turned on');
    reply(['ok' => true]);

  case 'restore_run':
    $needPost();
    $d = $disk();
    if (!costrel_status_attached([$d['id'] => (string)($d['serial'] ?? '')])) fail("plug in {$d['label']} first");
    $job = costrel_progress();
    if ($job !== null && $job['disk'] === $d['id']) fail("{$d['label']} is busy");
    if (costrel_restore_finishing()) fail('the restore is being finished');
    $r = costrel_restore_check(false);
    if (!$r['ready']) fail($r['why']);
    $argv = [COSTREL_SCRIPTS . '/costrel-restore', $d['id'], '--wait'];
    if (!empty($in['user'])) $argv[] = '--user';
    if (!costrel_spawn($argv)) fail('could not start');
    reply(['ok' => true, 'queued' => $job !== null]);

  case 'restore_finish':
    $needPost();
    $idle();
    if (costrel_restore_finishing()) fail('the restore is being finished');
    $r = costrel_restore_check(false);
    if (!$r['ready']) fail($r['why']);
    $argv = [COSTREL_SCRIPTS . '/costrel-restore', 'finish'];
    if (!empty($in['force'])) $argv[] = '--force';
    if (!costrel_spawn($argv)) fail('could not start');
    reply(['ok' => true]);

  case 'reacquire':
    $f = costrel_restore_reacquire_file((string)($in['id'] ?? ''));
    if ($f === null) fail('there is no such list', 404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="costrel-reacquire-' . (preg_match('/^\d+$/', (string)$in['id']) ? $in['id'] : date('Ymd-His')) . '.txt"');
    header('X-Content-Type-Options: nosniff');
    readfile($f);
    exit;

  case 'setup_list':
    [$rc, $msg] = costrel_script([COSTREL_SCRIPTS . '/costrel-setup', 'list'], $o);
    $v = json_decode($o, true);
    if ($rc !== 0 || !is_array($v)) fail($msg ?: 'the attached disks could not be read');
    reply(['ok' => true, 'disks' => array_values($v)]);

  case 'setup':
    $needPost();
    @set_time_limit(0);
    $serial = (string)($in['serial'] ?? ''); $confirm = (string)($in['confirm'] ?? '');
    if (!costrel_valid_serial($serial)) fail('no disk chosen');
    $argv = [COSTREL_SCRIPTS . '/costrel-setup', 'disk', '--serial', $serial];
    if (($in['disk'] ?? '') !== '') {
      $id = (string)$in['disk'];
      if (!costrel_is_id($id) || (costrel_model()['disks'][$id]['state'] ?? '') !== 'planned') fail('unknown planned disk');
      $argv = array_merge($argv, ['--disk', $id]);
    } else {
      $sid = (string)($in['source'] ?? ''); $label = (string)($in['label'] ?? '');
      if (!costrel_is_id($sid) || !isset(costrel_model()['sources'][$sid])) fail('unknown source');
      if (!costrel_valid_label($label)) fail('the label: 1 to 12 letters, digits, - or _');
      costrel_api_inventory_complete();   // a new disk joins the set: the same rule as planning it
      $argv = array_merge($argv, ['--source', $sid, '--label', $label]);
    }
    if (!costrel_valid_label($confirm)) fail('type the label to confirm');
    [$rc, $msg] = costrel_script(array_merge($argv, ['--confirm', $confirm]), $o);
    if ($rc !== 0) fail($msg ?: 'the setup failed');
    reply(['ok' => true] + (is_array($j = json_decode($o, true)) ? ['disk' => $j] : []));

  case 'assign':
    $m = costrel_model();
    $array = costrel_array_read();
    [$g] = costrel_inv_latest($array, false);
    $missing = $m['sources'] ? costrel_inv_missing($array, $g['slots']) : [];
    reply(costrel_assign_view_build($m, costrel_assign_load(), costrel_cfg(), costrel_shares_free($m)) + ['job' => costrel_progress(),
          'inventory_missing' => array_map(static fn($s, $x) => ['slot' => (string)$s, 'asleep' => $x['asleep']], array_keys($missing), $missing)]);

  case 'history':
    reply(['ok' => true] + costrel_history_view(costrel_history_load(), costrel_model(), '', 0, COSTREL_HISTORY_MAX));

  case 'logs':
    reply(['ok' => true, 'logs' => costrel_log_list()]);

  case 'log':
    $l = costrel_log_read((string)($in['name'] ?? ''));
    if ($l === null) fail('no such log', 404);
    reply(['ok' => true] + $l);

  case 'source_add':
    $needPost(); $idle();
    $share = (string)($in['share'] ?? '');
    if (!array_key_exists($share, costrel_shares_free())) fail('choose one of the shares');
    $dv = (string)($in['depth'] ?? '');
    if ($dv !== '' && !preg_match('/^[1-8]$/', $dv)) fail('the depth: 1 to 8');
    [$id, $e] = costrel_source_add($share, $dv === '' ? null : (int)$dv);
    if ($e) errs($e);
    costrel_api_watch(true);
    reply(['ok' => true, 'source' => $id]);

  case 'inventory':
    // read the array disks: the ones that run; wake=1 also the sleeping ones (they spin up). The
    // watcher goes first so its journal covers the scans (complete: its start lies before them)
    $needPost(); $idle();
    $wake = !empty($in['wake']);
    // --report: the WebUI shows "running" and then what was read (status: inventory.last, from
    // `since` on: an older report is an earlier press of the button)
    $since = time();
    $ok = costrel_spawn(['bash', '-c', '"$0" start "$1"; "$2" "$3" --wait --report', COSTREL_SCRIPTS . '/costrel-watch', $wake ? '--now' : '--cron',
                         COSTREL_SCRIPTS . '/costrel-inventory', $wake ? '--force' : '--all']);
    if (!$ok) fail('could not start');
    reply(['ok' => true, 'since' => $since, 'wake' => $wake]);

  case 'source_remove':
    $needPost(); $idle();
    $e = costrel_source_remove($source());
    if ($e) errs($e);
    $hint = costrel_api_assign();
    costrel_api_watch(false);
    // the last source: Costrel's share with the inventory copies goes too (the flash keeps the inventory)
    $last = !costrel_model()['sources'];
    if ($last) costrel_spawn([COSTREL_SCRIPTS . '/costrel-share', '--remove']);
    reply(['ok' => true, 'hint' => $hint, 'share_removed' => $last]);

  case 'source_excludes':
    $needPost(); $idle();
    $sid = $source();
    $text = $in['excludes'] ?? '';
    if (!is_string($text) || strlen($text) > 65536) errs(['the exclusions: one pattern per line']);
    [$changed, $e] = costrel_source_excludes($sid, explode("\n", str_replace("\r", '', $text)));
    if ($e) errs($e);
    reply(['ok' => true, 'changed' => $changed, 'hint' => $changed ? costrel_api_assign() : null]);

  case 'disk_plan':
    $needPost(); $idle();
    costrel_api_inventory_complete();
    [$id, $e] = costrel_disk_plan($source(), (string)($in['label'] ?? ''), (string)($in['size'] ?? ''));
    if ($e) errs($e);
    reply(['ok' => true, 'disk' => $id, 'hint' => costrel_api_assign()]);

  case 'disk_edit':
    $needPost(); $idle();
    $e = costrel_disk_edit($planned(), (string)($in['label'] ?? ''), (string)($in['size'] ?? ''));
    if ($e) errs($e);
    reply(['ok' => true, 'hint' => costrel_api_assign()]);

  case 'disk_unplan':
    $needPost(); $idle();
    $e = costrel_disk_unplan($planned());
    if ($e) errs($e);
    reply(['ok' => true, 'hint' => costrel_api_assign()]);

  case 'unit_move': case 'unit_split': case 'unit_join':
    $needPost(); $idle();
    $sid = $source(); $unit = (string)($in['unit'] ?? '');
    $s = costrel_assign_load()['sources'][$sid] ?? ['units' => [], 'split' => []];
    if ($op === 'unit_join' ? !in_array($unit, $s['split'], true) : !isset($s['units'][$unit])) fail('unknown unit');
    if ($op === 'unit_move') {
      $did = (string)($in['disk'] ?? '');
      if (!costrel_is_id($did)) fail('unknown cold disk');
      $e = costrel_assign_set($sid, $unit, $did);
      if ($e) errs($e);
      reply(['ok' => true]);
    }
    if ($op === 'unit_split' && $s['units'][$unit]['gone']) fail('the unit is no longer on the array');
    $e = costrel_assign_split($sid, $unit, $op === 'unit_split');
    if ($e) errs($e);
    reply(['ok' => true, 'hint' => costrel_api_assign()]);

  case 'config':
    $spec = [];
    foreach (costrel_cfg_spec() as $k => [$def, , $range]) $spec[$k] = ['default' => $def, 'range' => $range];
    reply(['ok' => true, 'config' => costrel_cfg(), 'spec' => $spec, 'form' => costrel_cfg_form()]);

  case 'config_save':
    $needPost();
    $c = $json('config');
    if (!is_array($c)) fail('no settings sent');
    [$e, $changed] = costrel_cfg_save($c);
    if ($e) errs($e);
    $udev = null;
    if (in_array('AUTO_RUN', $changed, true)) {
      $udev = costrel_udev_write();
      if ($udev) exec('udevadm control --reload-rules 2>/dev/null');
    }
    reply(['ok' => true, 'config' => costrel_cfg(), 'changed' => $changed, 'udev' => $udev]);

  default:
    fail($op === '' ? 'no op' : 'unknown op', 404);
}
