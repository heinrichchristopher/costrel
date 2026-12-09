<?php
/* costrel - automation (docs/KONZEPT.md, Phasen: 2): which plugged-in disk starts what, the udev
   rule, the cron file and the reminders. Decisions only; scripts/costrel-trigger and
   scripts/costrel-auto act on them.

   Plugging in:  udev (add of a whole disk) -> costrel-trigger: an active cold disk and AUTO_RUN on?
                 -> "at now" costrel-auto <id> (detached from udev, which kills slow programs);
                 AUTO_RUN off -> "at now" costrel-auto seen <id> (the history notes the plug-in).
                 The rule is always in place, so AUTO_RUN works at once both ways
                 -> one auto job at a time (locks/auto), the disk still attached? -> costrel_auto_plan:
                    a restore open and ready: costrel-restore; open, not ready: notice, nothing done;
                    else costrel-run (its own checks refuse with an alert), then costrel-verify when
                    VERIFY_AUTO_DAYS say it is due.
   The rule is generic (every whole disk with a serial) and the serial is matched here: one rule for
   what a cold disk's serial is (costrel_disk_serial), also for docks that only give ID_SERIAL. */

require_once __DIR__ . '/base.php';
require_once __DIR__ . '/model.php';
require_once __DIR__ . '/setup.php';

const COSTREL_SCRIPTS_PATH = '/usr/local/emhttp/plugins/costrel/scripts';   // as udev and cron call them
const COSTREL_UDEV_RULE = '/etc/udev/rules.d/99-costrel.rules';
const COSTREL_CRON_FALLBACK = '/boot/config/plugins/dynamix/costrel.cron';
const COSTREL_REMIND_EVERY = 7 * 86400;     // a reminder comes again at most once a week

/* Pure. The id of the active cold disk with this serial (udev ID_SERIAL_SHORT, ID_SERIAL), '' none. */
function costrel_auto_match(string $short, string $serial, array $m): string {
  $s = costrel_disk_serial($short, $serial);
  if (!costrel_valid_serial($s)) return '';
  foreach ($m['disks'] as $id => $d) if (($d['state'] ?? '') === 'active' && ($d['serial'] ?? '') === $s) return (string)$id;
  return '';
}

/* Pure. What a plugged-in disk starts. $restore: costrel_restore_ready (open, ready, why).
   ['action' => 'run'|'restore'|'wait', 'verify' => bool, 'why' => text]. */
function costrel_auto_plan(string $disk, array $m, array $cfg, array $restore, int $now): array {
  if (!empty($restore['open'])) {
    if (!empty($restore['ready'])) return ['action' => 'restore', 'verify' => false, 'why' => 'a restore is open'];
    $why = (string)$restore['why'];
    return ['action' => 'wait', 'verify' => false, 'why' => "a restore is open, but not ready: $why"];
  }
  $days = (int)$cfg['VERIFY_AUTO_DAYS'];
  $last = (int)($m['disks'][$disk]['last_verify']['time'] ?? 0);
  $due = $days > 0 && $now - $last >= $days * 86400;
  return ['action' => 'run', 'verify' => $due,
          'why' => $due ? ($last === 0 ? 'never verified' : 'last verified ' . date('Y-m-d', $last)) : ''];
}

/* ---- udev rule and cron file ---------------------------------------------------------------- */

/* Pure. The rule; always one: with AUTO_RUN off the trigger only notes the plug-in (history).
   $cfg stays for the callers ('' would remove the rule). */
function costrel_udev_rule(array $cfg): string {
  return "# Costrel - generated, do not edit. Notes a cold disk plugged in and starts its run (AUTO_RUN).\n"
       . 'ACTION=="add", SUBSYSTEM=="block", ENV{DEVTYPE}=="disk", RUN+="' . COSTREL_SCRIPTS_PATH . "/costrel-trigger\"\n";
}

/* Writes or removes the rule (RAM: again at every install and boot). True when it changed (the
   caller reloads udev). */
function costrel_udev_write(?array $cfg = null, string $path = COSTREL_UDEV_RULE): bool {
  $rule = costrel_udev_rule($cfg ?? costrel_cfg());
  $cur = is_file($path) ? (string)file_get_contents($path) : null;
  if ($rule === '') { if ($cur === null) return false; @unlink($path); return true; }
  if ($cur === $rule) return false;
  costrel_write_if_changed($path, $rule);
  return true;
}

/* Pure. The cron file: every 15 minutes the opportunistic inventory and the watcher's restart
   (costrel-auto cron), once a day the reminders. */
function costrel_cron_content(): string {
  return "# Costrel - generated, do not edit\n"
       . '*/15 * * * * ' . COSTREL_SCRIPTS_PATH . "/costrel-auto cron >/dev/null 2>&1\n"
       . '23 9 * * * ' . COSTREL_SCRIPTS_PATH . "/costrel-auto remind >/dev/null 2>&1\n";
}

/* Puts the cron file in place (flash only when it changed) and checks it reached cron: Unraid's
   update_cron scans only the folders of installed .plg names, and during the plugin's own install
   it is not listed yet (Shive) - then the file goes to dynamix/ as well. False: not in cron. */
function costrel_cron_install(): bool {
  $c = costrel_cron_content();
  costrel_write_if_changed(COSTREL_PLG . '/costrel.cron', $c);
  if (is_file(COSTREL_CRON_FALLBACK)) @unlink(COSTREL_CRON_FALLBACK);
  exec('/usr/local/sbin/update_cron 2>/dev/null');
  if (str_contains((string)@file_get_contents('/etc/cron.d/root'), 'costrel-auto cron')) return true;
  costrel_write_if_changed(COSTREL_CRON_FALLBACK, $c);
  exec('/usr/local/sbin/update_cron 2>/dev/null');
  return str_contains((string)@file_get_contents('/etc/cron.d/root'), 'costrel-auto cron');
}

/* ---- reminders (KONZEPT, WebUI: Erinnerung; Array-Inventar: Warnung) ----------------------- */

/* Pure. Reminders due now. $pending: costrel_journal_pending; $scans: slot => scan time of the
   newest inventory; $reminded: key => when last sent. Each key comes again at most once a week;
   a key no longer due is dropped, so it comes at once when it is due again.
   Returns [notices, reminded]: notice = ['key', 'level' => normal|warning, 'subject', 'text' (one message per line, joined by <br>)]. */
function costrel_remind_due(array $m, array $pending, array $scans, array $reminded, array $cfg, int $now, array $seen = []): array {
  $due = [];
  $pd = (int)$cfg['REMIND_PENDING_DAYS']; $ud = (int)$cfg['REMIND_UNSEEN_DAYS']; $id = (int)$cfg['INVENTORY_WARN_DAYS'];
  foreach ($pending['disks'] ?? [] as $x) {
    $oldest = PHP_INT_MAX; $n = 0;
    foreach ($x['units'] as $u) if (empty($u['busy'])) { $oldest = min($oldest, (int)$u['last']); $n++; }
    if ($pd > 0 && $n > 0 && $now - $oldest >= $pd * 86400) {
      $days = intdiv($now - $oldest, 86400);
      // two messages, one per line (cd_notify translates each): the count and the age, each with its own text for 1
      $units = $n === 1 ? '1 unit is waiting for it' : "$n units are waiting for it";
      $age = $days === 1 ? 'the oldest change is 1 day old' : "the oldest change is $days days old";
      $due['pending:' . $x['disk']] = ['level' => 'warning', 'subject' => "Costrel: plug in {$x['label']}", 'text' => "$units<br>$age"];
    }
  }
  foreach ($m['disks'] as $disk => $d) {
    if (($d['state'] ?? '') !== 'active' || $ud <= 0) continue;
    $last = max((int)($d['last_run']['time'] ?? 0), (int)($d['last_verify']['time'] ?? 0), (int)($d['registered'] ?? 0), (int)($seen[$disk] ?? 0));
    if ($last > 0 && $now - $last >= $ud * 86400) {
      $days = intdiv($now - $last, 86400);
      $due["unseen:$disk"] = ['level' => 'normal', 'subject' => $days === 1 ? "Costrel: {$d['label']} not plugged in for 1 day" : "Costrel: {$d['label']} not plugged in for $days days",
        'text' => 'plug it in now and then, so that it runs and shows it still works'];
    }
  }
  foreach ($scans as $slot => $t) {
    if ($id > 0 && (int)$t > 0 && $now - (int)$t >= $id * 86400) {
      $days = intdiv($now - (int)$t, 86400);
      $due["inventory:$slot"] = ['level' => 'warning', 'subject' => $days === 1 ? "Costrel: the inventory of $slot is 1 day old" : "Costrel: the inventory of $slot is $days days old",
        'text' => "$slot was never spinning when Costrel looked; a restore plan would miss what changed on it since (costrel-inventory --all $slot)"];
    }
  }
  $out = []; $next = [];
  foreach ($due as $k => $n) {
    $last = (int)($reminded[$k] ?? 0);
    if ($now - $last < COSTREL_REMIND_EVERY) { $next[$k] = $last; continue; }
    $out[] = ['key' => $k] + $n;
    $next[$k] = $now;
  }
  ksort($next);
  return [$out, $next];
}

function costrel_reminded_path(): string { return COSTREL_PLG . '/reminded.json'; }
function costrel_reminded_load(): array {
  $r = json_decode((string)@file_get_contents(costrel_reminded_path()), true);
  return is_array($r) ? array_map('intval', $r) : [];
}
/* Flash: only when it changed (at most a few times a week). */
function costrel_reminded_save(array $r): void {
  if (!$r) { if (is_file(costrel_reminded_path())) @unlink(costrel_reminded_path()); return; }
  costrel_write_if_changed(costrel_reminded_path(), costrel_json($r) . "\n");
}
