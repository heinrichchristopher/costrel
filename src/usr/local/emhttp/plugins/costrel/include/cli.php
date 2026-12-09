<?php
/* costrel - CLI entry point for the shell scripts (the one implementation shared with the GUI).
   php cli.php <command> [args]; JSON on stdout unless noted, messages on stderr.
     new-id                         a never-used 6-hex id
     cfg                            validated settings as JSON
     array-state                    the array's data slots as emhttpd reports them
     array-check                    the check before every run (with the newest inventory);
                                    exit 0 when runs may start, 1 otherwise
     source-add <share> [depth]     new source; depth defaults to the share's split level
     source-list                    the sources (id => share, depth, excludes)
     source-shares                  the shares of all sources, one per line (text)
     source-remove <source>         remove a source that has no cold disk
     source-excludes <source> [pattern...]   set its exclusion patterns (none given: clears them);
                                    --stdin: one pattern per line from stdin; prints {changed}
     inventory-plan [--all] [--force] [--accept=diskN]... [slot...]
                                    slots to scan now, "slot<TAB>mountpoint" lines (text);
                                    exit 3 when the array check refuses (reasons on stderr);
                                    --accept: the end of a restore, the slot's new disk is taken
     inventory-update [--accept=diskN]... [--started=<slot>:<epoch>]... <slot> <file> [<slot> <file>...]
                                    records the scans of one run as one generation; file =
                                    NUL-terminated find records `%H\t%s\t%T@\t%b\t%P`;
                                    --started: when that slot's find began (its scan time);
                                    exit 1 on refusal (nothing recorded)
     inventory-copies [--force]     newest generation onto the array disks that run anyway
     disk-plan <source> <label> <size>   plan a cold disk (placeholder, e.g. 8TB) at the end of the set
     disk-unplan <disk>             remove a planned disk
     disk-edit <disk> <label> <size>     change the label and size of a planned disk
     disk-list                      cold disks (id => label, source, state, capacity, ...)
     assign [--dry-run]             recompute the assignment from the newest inventory -> report
     assign-show [source]           "unit<TAB>disk label<TAB>bytes<TAB>state" lines (text)
     assign-set <source> <unit> <disk>    move a unit to another disk of its set
     assign-split|assign-join <source> <unit>   divide a unit one level deeper, or join it again
                                    (<source> = id or share, <disk> = id or label)
     disk-register <disk> <serial> <uuid> <capacity> [size]   a planned disk is set up (active)
     cold-record <disk> <file>      records a cold disk's content (find records of <mnt>/<share>)
     plan [--slot diskN]... [--present <share> <file>]...
                                    restore plan -> report; lists in /var/local/costrel/plan/.
                                    --present: NUL-separated paths of /mnt/user/<share> (find %P)
     plan-mode                      present | slots: what a restore's plan compares with now (text)
     cold-drop <disk>               a retired disk was set up again: forget its cold inventory and
                                    its verify state
     setup-check                    stdin: facts of the attached disks (costrel-setup) -> verdicts
     unraid-names                   device names assigned in Unraid (array, pools, flash), one per line
     auto-match <ID_SERIAL_SHORT> <ID_SERIAL> [--any]   the id of the active cold disk with that serial
                                    when plugging in starts its run (AUTO_RUN; --any: also when off),
                                    else nothing (text)
     auto-plan <disk>               what plugging in starts now -> {action: run|restore|wait, verify, why}
     udev-write                     the udev rule in place (or removed); exit 0 changed, 3 unchanged
     cron-write                     the cron file in place; exit 1 when it did not reach cron
     remind [--dry-run]             reminders due now -> [{key, level, subject, text}]; recorded
                                    unless --dry-run
     setup-target (--disk <planned> | --source <source> --label <label>)
                                    which disk record a setup fills -> {id, source, label, share}
     setup-marker <disk> <serial> <uuid>   /.costrel/disk.json for that disk (text)
     setup-readme <disk>            LIESMICH.txt (text)
     setup-contents <disk>          COSTREL-INHALT.txt before the first run (text)
     version                        the installed plugin version (text)
     run-prepare <disk> <mnt> <scan> [--full]  plan of a run (scan: find records of <mnt>/<share>) -> summary;
                                    fast (only the touched units) when the journal allows, --full: every unit
     run-items <disk> copy|dry|delete   NUL records: index, mode, source ('' for delete), target
                                    (dry: the copy items compared up front, costrel_run_deferred)
     run-dry <disk> <item>          a deferred item's dry run is done: its need into brake.json
     run-brake <disk>               the brake over the dry runs -> verdict, space need per item
     run-finish <disk> <scan|-> [--stopped] [--lost]   cold inventory, assignment, last run -> summary
     run-release <disk>             let the next braked run of this disk pass once
     verify-prepare <disk> <mnt> [--restart]   open or continue the verify cycle -> summary
     verify-items <disk>            NUL records: index, mode, source, target (the open units)
     verify-unit <disk> <i> ok|vanished|error   records item i (ok: its rsync output) -> result
     verify-finish <disk> [--stopped] [--lost]  closes a complete cycle, state to the flash -> summary
     verify-show <disk>             the verify state: progress, last complete cycle, differences
     verify-discard <disk>          drop the open cycle (not while it runs: costrel-verify discard)
                                    -> {discarded}
     restore-check                  can a restore run now (Unraid's part done)? exit 3 when not
     restore-targets <disk>         where its files may go: "target<TAB>path" lines (text)
     restore-prepare <disk> <mnt> [--user] [--avail=<target>:<bytes>]...
                                    the items of this cold disk from the current plan -> summary;
                                    exit 3 when refused (no target for a slot, not enough space)
     restore-items <disk>           NUL records: index, files to copy, mode, cold root, target
                                    root, unit folder
     restore-step <disk> <i> start | copied ok|partial|error | checked ok|error
     restore-finish <disk> [--stopped] [--lost]   the result of this disk, state to the flash
     restore-show                   the open restore: state per cold disk, what the plan still has
     restore-mark <diskN>           restore mode for that array disk by hand (costrel-restore mark)
     restore-close [--force]        may it end? report to the flash -> {accept, retired, archive};
                                    exit 3 with the reasons when not
     restore-clear                  the restore has ended: drop its state
     watch-check [--now]            may the watcher start? -> {ok, why, roots, watches}; exit 3 when not
     watch-journal <inotify stderr file>   the watcher's reader: stdin = costrel-inotify records
                                    (NUL-separated: events, cookie, path); runs until its input ends
     watch-status                   watcher, journal, pending per cold disk
     watch-flush                    let the running reader write the journal now; exit 3 if it did not
     share-status                   the share costrel: missing, exported or ok (text)
     share-dirs                     its folders on the mounted array disks: slot TAB folder
     share-forget                   no folder left: remove its settings file (exit 1 if a folder exists)
     inventory-latest               newest complete generation: source, created, slots
     inventory-units [share]        units per source share with files, sizes, slots
     history-add <kind> <disk|-> <status>   one event of the history (include/history.php); stdin:
                                    the script's summary JSON (numbers, reason, detached) or nothing
     history [disk]                 the history, newest first (at most 200 events)
     job-note <run|verify|restore> <status> <keep 0|1> <duration>   the end of a job in words
                                    (include/notify.php): {level, subject, lines, log}; stdin:
                                    the job's summary JSON
     lang                           the GUI's language: de or en (text)
     tr                             stdin: English messages, one per line - the same in the GUI's
                                    language (notifications; include/i18n.php costrel_tr)
     titles-sync | titles-remove    Costrel's tab titles in Unraid's language pack (text: what happened) */
declare(strict_types=1);
require_once __DIR__ . '/base.php';
require_once __DIR__ . '/array.php';
require_once __DIR__ . '/model.php';
require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/assign.php';
require_once __DIR__ . '/cold.php';
require_once __DIR__ . '/plan.php';
require_once __DIR__ . '/setup.php';
require_once __DIR__ . '/run.php';
require_once __DIR__ . '/verify.php';
require_once __DIR__ . '/restore.php';
require_once __DIR__ . '/journal.php';
require_once __DIR__ . '/auto.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/history.php';
require_once __DIR__ . '/notify.php';

$ident = costrel_ini_read('/boot/config/ident.cfg');
date_default_timezone_set(($ident['timeZone'] ?? '') !== '' && in_array($ident['timeZone'], timezone_identifiers_list(), true) ? $ident['timeZone'] : 'UTC');

// Unraid's PHP shows no errors: an uncaught one would end the command with 255 and no word
set_exception_handler(static function (Throwable $t): void {
  fwrite(STDERR, 'internal error: ' . $t->getMessage() . ' (' . basename($t->getFile()) . ':' . $t->getLine() . ")\n");
  exit(1);
});
// a file named on the command line ('' is no file: file_get_contents('') throws in PHP 8)
$read = static fn(string $f) => $f === '' ? false : @file_get_contents($f);

$cmd = $argv[1] ?? '';
$args = array_slice($argv, 2);
$out = static function ($v): void {
  echo json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
};
$errs = static function (array $e): void { foreach ($e as $m) fwrite(STDERR, $m . "\n"); };
$flags = array_values(array_filter($args, static fn($a) => strncmp($a, '--', 2) === 0));
$pos = array_values(array_filter($args, static fn($a) => strncmp($a, '--', 2) !== 0));
// --name=value options, every value of one name
$opt = static fn(string $n): array => array_values(array_map(static fn($f) => substr($f, strlen($n) + 3),
                                       array_filter($flags, static fn($f) => str_starts_with($f, "--$n="))));
$accept = $opt('accept');
foreach ($accept as $s) if (!preg_match('/^disk[1-9][0-9]*$/', $s)) { fwrite(STDERR, "bad --accept: $s\n"); exit(2); }

switch ($cmd) {
  case 'new-id': echo costrel_new_id(), "\n"; break;
  case 'watch-check':
    $r = costrel_watch_check(in_array('--now', $flags, true));
    $r['roots'] = (object)$r['roots'];
    $out($r);
    exit($r['ok'] ? 0 : 3);
  case 'watch-journal':
    if (!isset($pos[0])) { $errs(['usage: watch-journal <inotify stderr file>']); exit(2); }
    exit(costrel_watch_reader($pos[0]));
  case 'watch-status': $out(costrel_watch_status()); break;
  case 'watch-flush': exit(costrel_watch_flush() ? 0 : 3);
  case 'cfg': $out(costrel_cfg()); break;
  case 'array-state': $out(costrel_array_read()); break;
  case 'array-check':
    $c = costrel_inv_array_check();
    $out($c);
    exit($c['ok'] ? 0 : 1);
  case 'source-add':
    $depth = isset($pos[1]) ? (ctype_digit($pos[1]) ? (int)$pos[1] : -1) : null;
    [$id, $e] = costrel_source_add($pos[0] ?? '', $depth);
    if ($e) { $errs($e); exit(1); }
    echo $id, "\n"; break;
  case 'source-list': $out((object)costrel_model()['sources']); break;
  case 'source-shares': foreach (costrel_source_shares() as $s => $_) echo $s, "\n"; break;
  case 'source-remove':
    $sid = costrel_source_resolve($pos[0] ?? '');
    if ($sid === '') { $errs(['unknown source']); exit(1); }
    $e = costrel_source_remove($sid);
    if ($e) { $errs($e); exit(1); }
    break;
  case 'source-excludes':
    $sid = costrel_source_resolve($pos[0] ?? '');
    if ($sid === '') { $errs(['unknown source']); exit(1); }
    $list = in_array('--stdin', $flags, true) ? explode("\n", str_replace("\r", '', (string)stream_get_contents(STDIN))) : array_slice($pos, 1);
    [$changed, $e] = costrel_source_excludes($sid, $list);
    if ($e) { $errs($e); exit(1); }
    $out(['changed' => $changed]);
    break;
  case 'inventory-plan':
    [$plan, $e] = costrel_inv_plan(in_array('--all', $flags, true), in_array('--force', $flags, true), $pos, null, $accept);
    if ($e) { $errs($e); exit(3); }
    foreach ($plan as $slot => $mp) echo "$slot\t$mp\n";
    break;
  case 'inventory-update':
    $scans = [];
    for ($i = 0; $i + 1 < count($pos); $i += 2) {
      $data = $read($pos[$i + 1]);
      if (!preg_match('/^disk[1-9][0-9]*$/', $pos[$i]) || $data === false) { $scans = []; break; }
      $scans[$pos[$i]] = $data;
    }
    if (!$scans || count($pos) % 2) { $errs(['usage: inventory-update <slot> <file> [<slot> <file>...]']); exit(2); }
    $started = [];
    foreach ($opt('started') as $s) {
      if (!preg_match('/^(disk[1-9][0-9]*):([0-9]{1,12})$/', $s, $mm)) { $errs(["bad --started: $s"]); exit(2); }
      $started[$mm[1]] = (int)$mm[2];
    }
    $r = costrel_inv_update($scans, null, $accept, $started);
    $out($r);
    if ($r['errors']) { $errs($r['errors']); exit(1); }
    break;
  case 'inventory-copies':
    [$done, $e] = costrel_inv_copies(in_array('--force', $flags, true));
    $out(['written' => $done, 'errors' => $e]);
    if ($e) { $errs($e); exit(1); }
    break;
  case 'disk-plan':
    $sid = costrel_source_resolve($pos[0] ?? '');
    if ($sid === '') { $errs(['unknown source']); exit(1); }
    [$id, $e] = costrel_disk_plan($sid, $pos[1] ?? '', $pos[2] ?? '');
    if ($e) { $errs($e); exit(1); }
    echo $id, "\n"; break;
  case 'disk-unplan':
    $e = costrel_disk_unplan(costrel_disk_resolve($pos[0] ?? ''));
    if ($e) { $errs($e); exit(1); }
    break;
  case 'disk-edit':
    $id = costrel_disk_resolve($pos[0] ?? '');
    if ($id === '') { $errs(['unknown disk']); exit(1); }
    $e = costrel_disk_edit($id, $pos[1] ?? '', $pos[2] ?? '');
    if ($e) { $errs($e); exit(1); }
    break;
  case 'disk-list': $out((object)costrel_model()['disks']); break;
  case 'assign':
    [$r, $e] = costrel_assign_run(in_array('--dry-run', $flags, true), null, !in_array('--no-wake', $flags, true));
    if ($e) { $errs($e); exit(1); }
    $out((object)$r); break;
  case 'assign-show':
    $m = costrel_model();
    $only = isset($pos[0]) ? costrel_source_resolve($pos[0], $m) : '';
    foreach (costrel_assign_load()['sources'] as $sid => $src) {
      if ($only !== '' && (string)$sid !== $only) continue;
      foreach ($src['units'] as $u => $e) {
        $label = $e['disk'] !== null ? ($m['disks'][$e['disk']]['label'] ?? $e['disk']) : '-';
        $state = $e['disk'] === null ? 'unprotected' : ($e['gone'] ? 'gone' : ($e['from'] !== '' ? 'moving from ' . ($m['disks'][$e['from']]['label'] ?? $e['from']) : 'ok'));
        echo costrel_tsv_esc((string)$u), "\t$label\t$e[size]\t$state\n";
      }
    }
    break;
  case 'assign-set':
    $m = costrel_model();
    $e = costrel_assign_set(costrel_source_resolve($pos[0] ?? '', $m), $pos[1] ?? '', costrel_disk_resolve($pos[2] ?? '', $m));
    if ($e) { $errs($e); exit(1); }
    break;
  case 'assign-split': case 'assign-join':
    $e = costrel_assign_split(costrel_source_resolve($pos[0] ?? ''), $pos[1] ?? '', $cmd === 'assign-split');
    if ($e) { $errs($e); exit(1); }
    break;
  case 'disk-register':
    $e = costrel_disk_register(costrel_disk_resolve($pos[0] ?? ''), $pos[1] ?? '', $pos[2] ?? '', ctype_digit($pos[3] ?? '') ? (int)$pos[3] : 0,
                               ctype_digit($pos[4] ?? '') ? (int)$pos[4] : (isset($pos[4]) ? -1 : 0));
    if ($e) { $errs($e); exit(1); }
    break;
  case 'cold-record':
    $data = $read($pos[1] ?? '');
    $id = costrel_disk_resolve($pos[0] ?? '');
    if ($data === false || $id === '') { $errs(['usage: cold-record <disk> <file>']); exit(2); }
    $e = costrel_cold_record($id, $data);
    if ($e) { $errs($e); exit(1); }
    break;
  case 'plan-mode': echo costrel_plan_mode(costrel_array_read()), "\n"; break;
  case 'plan':
    $slots = []; $present = null;
    for ($i = 0, $n = count($args); $i < $n; $i++) {
      if ($args[$i] === '--slot' && preg_match('/^disk[1-9][0-9]*$/', $args[$i + 1] ?? '')) { $slots[] = $args[++$i]; continue; }
      if ($args[$i] === '--present' && isset($args[$i + 2]) && ($d = $read($args[$i + 2])) !== false) {
        $present[$args[$i + 1]] = $d; $i += 2; continue;
      }
      $errs(['usage: plan [--slot diskN]... [--present <share> <file>]...']); exit(2);
    }
    [$r, $e] = costrel_plan_run(array_values(array_unique($slots)), $present);
    if ($e) { $errs($e); exit(1); }
    $out($r); break;
  case 'cold-drop':
    $e = costrel_cold_drop($pos[0] ?? '');
    if (!$e) $e = costrel_verify_forget($pos[0]);
    if ($e) { $errs($e); exit(1); }
    break;
  case 'setup-check':
    $facts = json_decode((string)stream_get_contents(STDIN), true);
    if (!is_array($facts)) { $errs(['setup-check: facts JSON expected on stdin']); exit(2); }
    $out((object)costrel_setup_verdicts($facts, costrel_model(), costrel_unraid_devices(), costrel_shive_dock()));
    break;
  case 'setup-target':
    $o = ['--disk' => '', '--source' => '', '--label' => ''];
    for ($i = 0; $i < count($args); $i += 2) {
      if (!array_key_exists($args[$i], $o) || !isset($args[$i + 1])) { $errs(['usage: setup-target (--disk <planned> | --source <source> --label <label>)']); exit(2); }
      $o[$args[$i]] = $args[$i + 1];
    }
    $m = costrel_model();
    [$id, $sid, $label, $e] = costrel_setup_target($o['--disk'], $o['--source'], $o['--label'], $m);
    if ($e) { $errs($e); exit(1); }
    $out(['id' => $id, 'source' => $sid, 'label' => $label, 'share' => (string)$m['sources'][$sid]['share']]);
    break;
  case 'setup-marker': case 'setup-readme': case 'setup-contents':
    $m = costrel_model();
    $id = costrel_disk_resolve($pos[0] ?? '', $m);
    if ($id === '') { $errs(['unknown disk']); exit(1); }
    $d = $m['disks'][$id];
    if ($cmd === 'setup-marker') echo costrel_setup_marker($id, $m, $pos[1] ?? '', $pos[2] ?? '', costrel_version());
    elseif ($cmd === 'setup-readme') echo costrel_setup_readme($d['label'], (string)$m['sources'][$d['source']]['share']);
    else echo costrel_setup_contents_empty($d['label']);
    break;
  case 'version': echo costrel_version(), "\n"; break;
  case 'lang': echo costrel_lang(), "\n"; break;
  case 'tr': echo costrel_tr(rtrim((string)stream_get_contents(STDIN), "\n")), "\n"; break;
  case 'titles-sync': echo costrel_titles_sync(), "\n"; break;
  case 'titles-remove': costrel_titles_remove(); break;
  case 'auto-match':
    if (!in_array('--any', $flags, true) && costrel_cfg()['AUTO_RUN'] !== 'yes') break;
    $id = costrel_auto_match((string)($pos[0] ?? ''), (string)($pos[1] ?? ''), costrel_model());
    if ($id !== '') echo $id, "\n";
    break;
  case 'auto-plan':
    $m = costrel_model(); $id = costrel_disk_resolve($pos[0] ?? '');
    if ($id === '' || ($m['disks'][$id]['state'] ?? '') !== 'active') { $errs(['auto-plan: not an active cold disk']); exit(1); }
    $out(costrel_auto_plan($id, $m, costrel_cfg(), costrel_restore_check(), time()));
    break;
  case 'udev-write': exit(costrel_udev_write() ? 0 : 3);
  case 'cron-write': exit(costrel_cron_install() ? 0 : 1);
  case 'remind':
    $now = time(); $m = costrel_model();
    [$g] = costrel_inv_latest(null, false);
    $scans = [];
    foreach (array_keys($g['slots']) as $slot) $scans[(string)$slot] = costrel_inv_scanned_at($g, (string)$slot);
    $pend = costrel_journal_pending(costrel_journal_load(), costrel_watch_alive(), $m, costrel_assign_load(), $g, $now,
                                    (int)costrel_cfg()['WATCH_QUIET_MIN'] * 60);
    [$notes, $next] = costrel_remind_due($m, $pend, $scans, costrel_reminded_load(), costrel_cfg(), $now, costrel_history_seen());
    if (!in_array('--dry-run', $flags, true)) costrel_reminded_save($next);
    $out($notes);
    break;
  case 'unraid-names': foreach (array_keys(costrel_unraid_devices()[0]) as $n) echo $n, "\n"; break;
  case 'run-prepare':
    $id = costrel_disk_resolve($pos[0] ?? '');
    $data = $read($pos[2] ?? '');
    if ($id === '' || ($pos[1] ?? '') === '' || $data === false) { $errs(['usage: run-prepare <disk> <mnt> <scan>']); exit(2); }
    [$p, $e] = costrel_run_prepare($id, $pos[1], $data, null, in_array('--full', $flags, true));
    if ($e) { $errs($e); exit(1); }
    $out(['disk' => $id, 'label' => $p['label'], 'share' => $p['share'], 'totals' => $p['totals'], 'copy' => count($p['copy']),
          'delete' => count($p['delete']), 'keep' => $p['keep'], 'unknown' => $p['unknown'], 'unsafe' => $p['unsafe'],
          'first' => count(array_filter($p['copy'], static fn($x) => $x['first'])), 'rename' => $p['rename'], 'exempt' => $p['exempt'], 'hold' => $p['hold'],
          'mode' => $p['mode'], 'mode_why' => $p['mode_why'], 'skipped' => $p['skipped'], 'order' => $p['order'],
          'reserve' => costrel_run_reserve((int)(costrel_model()['disks'][$id]['capacity'] ?? 0), costrel_cfg())]);
    break;
  case 'run-items':
    $id = costrel_disk_resolve($pos[0] ?? '');
    $p = $id === '' ? null : costrel_run_load_plan($id);
    if (!$p || !in_array($pos[1] ?? '', ['copy', 'dry', 'delete'], true)) { $errs(['usage: run-items <disk> copy|dry|delete (after run-prepare)']); exit(2); }
    echo costrel_run_items($p, $pos[1]);
    break;
  case 'run-dry':
    $id = costrel_disk_resolve($pos[0] ?? '');
    if ($id === '' || !ctype_digit($pos[1] ?? '')) { $errs(['usage: run-dry <disk> <item>']); exit(2); }
    [$r, $e] = costrel_run_dry_item($id, (int)$pos[1]);
    if ($e) { $errs($e); exit(1); }
    $out($r);
    break;
  case 'run-brake':
    [$r, $e] = costrel_run_brake(costrel_disk_resolve($pos[0] ?? ''));
    if ($e) { $errs($e); exit(1); }
    $out($r);
    break;
  case 'run-finish':
    $id = costrel_disk_resolve($pos[0] ?? '');
    $data = ($pos[1] ?? '') === '-' ? null : $read($pos[1] ?? '');
    if ($id === '' || $data === false) { $errs(['usage: run-finish <disk> <scan|-> [--stopped] [--lost]']); exit(2); }
    [$r, $e] = costrel_run_finish($id, $data, in_array('--stopped', $flags, true), in_array('--lost', $flags, true));
    if ($e) { $errs($e); exit(1); }
    $out($r);
    break;
  case 'history-add':
    if (count($pos) < 3) { $errs(['usage: history-add <kind> <disk|-> <status>']); exit(2); }
    $raw = stream_isatty(STDIN) ? '' : (string)stream_get_contents(STDIN);
    $in = trim($raw) === '' ? [] : json_decode($raw, true);
    if (!is_array($in)) { $errs(['history-add: stdin is not a JSON object']); exit(2); }
    $e = costrel_history_add($pos[0], $pos[1] === '-' ? '' : costrel_disk_resolve($pos[1]), $pos[2], $in);
    if ($e) { $errs($e); exit(1); }
    break;
  case 'job-note':
    if (count($pos) < 4 || !in_array($pos[0], ['run', 'verify', 'restore'], true) || !in_array($pos[2], ['0', '1'], true)) {
      $errs(['usage: job-note <run|verify|restore> <status> <keep 0|1> <duration>']); exit(2);
    }
    $s = json_decode(stream_isatty(STDIN) ? '' : (string)stream_get_contents(STDIN), true);
    [$level, $subject, $lines, $log] = costrel_job_note($pos[0], $pos[1], is_array($s) ? $s : [], $pos[2] === '1', $pos[3]);
    $out(['level' => $level, 'subject' => $subject, 'lines' => $lines, 'log' => $log]);
    break;
  case 'history':
    $out(costrel_history_view(costrel_history_load(), costrel_model(), isset($pos[0]) ? costrel_disk_resolve($pos[0]) : '', 0, 200));
    break;
  case 'run-release':
    $id = costrel_disk_resolve($pos[0] ?? '');
    if ($id === '' || (costrel_model()['disks'][$id]['state'] ?? '') !== 'active') { $errs(['unknown or inactive disk']); exit(1); }
    @mkdir(COSTREL_VAR . '/run', 0755, true);
    if (@file_put_contents(costrel_run_release_flag($id), (string)time()) === false) { $errs(['cannot write the release flag']); exit(1); }
    break;
  case 'verify-discard':
    $id = costrel_disk_resolve($pos[0] ?? '');
    if ($id === '') { $errs(['usage: verify-discard <disk>']); exit(2); }
    [$r, $e] = costrel_verify_discard($id);
    if ($e) { $errs($e); exit(1); }
    $out(['discarded' => $r]);
    break;
  case 'verify-prepare':
    $id = costrel_disk_resolve($pos[0] ?? '');
    if ($id === '' || ($pos[1] ?? '') === '') { $errs(['usage: verify-prepare <disk> <mnt> [--restart]']); exit(2); }
    [$r, $e] = costrel_verify_prepare($id, $pos[1], in_array('--restart', $flags, true));
    if ($e) { $errs($e); exit(1); }
    $out($r);
    break;
  case 'verify-items':
    $id = costrel_disk_resolve($pos[0] ?? '');
    $p = $id === '' ? null : costrel_verify_items_load($id);
    if (!$p) { $errs(['usage: verify-items <disk> (after verify-prepare)']); exit(2); }
    echo costrel_verify_items($p);
    break;
  case 'verify-unit':
    $id = costrel_disk_resolve($pos[0] ?? '');
    if ($id === '' || !preg_match('/^\d+$/', $pos[1] ?? '')) { $errs(['usage: verify-unit <disk> <i> ok|vanished|error']); exit(2); }
    [$r, $e] = costrel_verify_unit($id, (int)$pos[1], $pos[2] ?? '');
    if ($e) { $errs($e); exit(1); }
    $out($r);
    break;
  case 'verify-finish':
    $id = costrel_disk_resolve($pos[0] ?? '');
    if ($id === '') { $errs(['usage: verify-finish <disk> [--stopped] [--lost]']); exit(2); }
    [$r, $e] = costrel_verify_finish($id, in_array('--stopped', $flags, true), in_array('--lost', $flags, true));
    if ($e) { $errs($e); exit(1); }
    $out($r);
    break;
  case 'verify-show':
    [$r, $e] = costrel_verify_show(costrel_disk_resolve($pos[0] ?? ''));
    if ($e) { $errs($e); exit(1); }
    $out($r);
    break;
  case 'restore-check':
    $r = costrel_restore_check();
    $out($r);
    exit($r['ready'] ? 0 : 3);
  case 'restore-targets':
    [$r, $e] = costrel_restore_targets(costrel_disk_resolve($pos[0] ?? ''));
    if ($e) { $errs($e); exit(1); }
    foreach ($r as $t => $path) echo "$t\t$path\n";
    break;
  case 'restore-prepare':
    $id = costrel_disk_resolve($pos[0] ?? '');
    if ($id === '' || ($pos[1] ?? '') === '') { $errs(['usage: restore-prepare <disk> <mnt> [--user] [--avail=<target>:<bytes>]...']); exit(2); }
    $avail = [];
    foreach ($opt('avail') as $a) {
      if (!preg_match('/^(disk[1-9][0-9]*|user):(\d+)$/', $a, $mm)) { $errs(["bad --avail: $a"]); exit(2); }
      $avail[$mm[1]] = (int)$mm[2];
    }
    [$r, $e] = costrel_restore_prepare($id, $pos[1], in_array('--user', $flags, true), $avail);
    if ($e) { $errs($e); exit(1); }
    $out($r);
    if ($r['refused']) exit(3);
    break;
  case 'restore-items':
    $id = costrel_disk_resolve($pos[0] ?? '');
    $p = $id === '' ? null : costrel_restore_items_load($id);
    if (!$p) { $errs(['usage: restore-items <disk> (after restore-prepare)']); exit(2); }
    echo costrel_restore_items_out($p);
    break;
  case 'restore-step':
    $id = costrel_disk_resolve($pos[0] ?? '');
    if ($id === '' || !preg_match('/^\d+$/', $pos[1] ?? '')) { $errs(['usage: restore-step <disk> <i> start | copied ok|partial|error | checked ok|error']); exit(2); }
    [$r, $e] = costrel_restore_step($id, (int)$pos[1], $pos[2] ?? '', $pos[3] ?? '');
    if ($e) { $errs($e); exit(1); }
    $out($r);
    break;
  case 'restore-finish':
    $id = costrel_disk_resolve($pos[0] ?? '');
    if ($id === '') { $errs(['usage: restore-finish <disk> [--stopped] [--lost]']); exit(2); }
    [$r, $e] = costrel_restore_finish($id, in_array('--stopped', $flags, true), in_array('--lost', $flags, true));
    if ($e) { $errs($e); exit(1); }
    $out($r);
    break;
  case 'restore-show': $out(costrel_restore_show()); break;
  case 'restore-mark':
    $array = costrel_array_read();
    [$g] = costrel_inv_latest($array);
    [$r, $e] = costrel_restore_mark((string)($pos[0] ?? ''), costrel_inv_array_check($array, $g), $array, $g);
    if ($e) { $errs($e); exit(1); }
    $out($r);
    break;
  case 'restore-close':
    [$r, $e] = costrel_restore_close(in_array('--force', $flags, true));
    if ($e) { $errs($e); exit(1); }
    $out($r);
    if (isset($r['refused'])) exit(3);
    break;
  case 'restore-clear':
    if ($e = costrel_restore_clear()) { $errs($e); exit(1); }
    break;
  case 'share-status': echo costrel_share_status(), "\n"; break;
  case 'share-dirs': foreach (costrel_share_dirs() as $s => $d) echo "$s\t$d\n"; break;
  case 'share-forget': exit(costrel_share_forget() ? 0 : 1);
  case 'inventory-latest':
    [$g, $src] = costrel_inv_latest();
    $out(['source' => $src, 'created' => $g['created'], 'slots' => (object)$g['slots']]);
    break;
  case 'inventory-units':
    [$g] = costrel_inv_latest();
    $shares = costrel_source_shares();
    if (isset($pos[0])) $shares = array_intersect_key($shares, [$pos[0] => 1]);
    $out((object)array_map(static fn($u) => (object)$u, costrel_inv_units($g, $shares)));
    break;
  default:
    fwrite(STDERR, "unknown command: $cmd\n");
    exit(2);
}
