<?php
/* costrel - the Unraid array as emhttpd reports it, and the one check every run passes first.

   Without parity a dead disk never turns red (docs/ANNAHMEN.md, A5): it is missing and the array
   does not start; a new disk is DISK_WRONG; after New Config every slot is DISK_NEW; once started
   the new disk is "Unmountable" while the share is already served; after the format it is an
   empty, healthy disk. Only the disk id per slot, compared with the array inventory, tells that
   apart from normal operation - so the check needs what the inventory knows. */
declare(strict_types=1);
require_once __DIR__ . '/base.php';

/* Data slots only: parity and pools are not Costrel's business. Sizes in bytes. */
function costrel_array_read(string $dir = COSTREL_EMHTTP): array {
  $var = costrel_ini_read("$dir/var.ini");
  $disks = [];
  foreach (costrel_ini_read("$dir/disks.ini", true) as $name => $d) {
    if (($d['type'] ?? '') !== 'Data' || !preg_match('/^disk[1-9][0-9]*$/', (string)$name)) continue;
    $status = $d['status'] ?? '';
    if ($status === 'DISK_NP' && ($d['idSb'] ?? '') === '') continue;   // slot never used
    $disks[$name] = [
      'idx'        => (int)($d['idx'] ?? 0),
      'id'         => $d['id'] ?? '',
      'id_sb'      => $d['idSb'] ?? '',
      'status'     => $status,
      'fs_status'  => $d['fsStatus'] ?? '',
      'fs_type'    => $d['fsType'] ?? '',
      'fs_empty'   => ($d['fsEmpty'] ?? '') === 'yes',
      'spundown'   => ($d['spundown'] ?? '0') === '1',
      'device'     => $d['device'] ?? '',
      'mountpoint' => ($d['fsMountpoint'] ?? '') !== '' ? $d['fsMountpoint'] : "/mnt/$name",
      'fs_size'    => (int)($d['fsSize'] ?? 0) * 1024,
      'fs_used'    => (int)($d['fsUsed'] ?? 0) * 1024,
      'fs_free'    => (int)($d['fsFree'] ?? 0) * 1024,
      'errors'     => (int)($d['numErrors'] ?? 0),
    ];
  }
  uasort($disks, static fn($a, $b) => $a['idx'] <=> $b['idx']);
  return [
    'readable'    => $var !== [],
    'version'     => $var['version'] ?? '',
    'md_state'    => $var['mdState'] ?? '',
    'fs_state'    => $var['fsState'] ?? '',
    'unmountable' => (int)($var['fsNumUnmountable'] ?? 0),
    'disks'       => $disks,
  ];
}

/* The check before every run, and what the restore assistant shows.
   $known:   slot => ['id' => disk id, 'files' => n] from the newest array inventory ([] = none yet)
   $retired: slots removed on purpose (their data was moved away first)
   $restoring: slots of a restore that has begun: in restore mode until costrel-restore finish,
              also once such a disk looks normal (a disk emptied, not replaced, holds files again)
   Returns ok (a backup run or an inventory scan may start), stage (the first problem in the order
   below, or ok/stopped), restore (the state points to a failed and replaced disk), the affected
   slots and every problem found, each {code, slot, msg} with an English message.

   Stages: unreadable, new_config, disk_missing, disk_wrong, array_error (any other state that is
   not STARTED), stopped, replaced_unformatted, unmountable, disk_error, replaced, disk_empty,
   slot_gone, restoring, ok. */
function costrel_array_check(array $a, array $known = [], array $retired = [], array $restoring = []): array {
  $p = [];   // [stage, slot, message, restore]
  $add = static function (string $code, string $slot, string $msg, bool $restore) use (&$p) {
    $p[] = ['code' => $code, 'slot' => $slot, 'msg' => $msg, 'restore' => $restore];
  };
  $md = $a['md_state'] ?? '';
  $disks = $a['disks'] ?? [];
  $retired = array_flip($retired);
  $known_id = static fn(string $s) => (string)($known[$s]['id'] ?? '');
  $replaced = static fn(string $s, array $d) => $known_id($s) !== '' && $d['id'] !== '' && $d['id'] !== $known_id($s);

  if (empty($a['readable'])) {
    $add('unreadable', '', 'the array state is not readable (emhttpd not running?)', false);
  } elseif ($md === 'NEW_ARRAY') {
    $slots = [];
    foreach ($disks as $s => $d) if ($replaced($s, $d)) $slots[] = $s;
    if ($slots) foreach ($slots as $s) $add('new_config', $s, "New Config: $s holds a different disk than in the inventory", true);
    else $add('new_config', '', 'New Config: the array is not started yet', false);
  } else {
    foreach ($disks as $s => $d) {
      if ($d['status'] === 'DISK_NP_MISSING') $add('disk_missing', $s, "$s is missing", true);
      elseif ($d['status'] === 'DISK_WRONG') $add('disk_wrong', $s, "$s holds a different disk than before", true);
    }
    if ($md !== 'STARTED' && $md !== 'STOPPED') $add('array_error', '', "the array is not started ($md)", false);
  }

  if (!$p && $md === 'STOPPED') {
    $stage = 'stopped';
  } elseif (!$p) {   // STARTED
    foreach ($disks as $s => $d) {
      if ($d['status'] !== 'DISK_OK') {
        $add('disk_error', $s, "$s is not healthy ({$d['status']})", false);
      } elseif ($d['fs_status'] !== 'Mounted') {
        if ($replaced($s, $d)) $add('replaced_unformatted', $s, "$s is a new disk and not formatted yet", true);
        else $add('unmountable', $s, "$s is not mounted ({$d['fs_status']})", false);
      } elseif ($replaced($s, $d)) {
        $add('replaced', $s, "$s holds a different disk than in the inventory", true);
      } elseif ($d['fs_empty'] && (int)($known[$s]['files'] ?? 0) > 0) {
        $add('disk_empty', $s, "$s is empty, the inventory lists files on it", true);
      }
    }
    if (!$p && ($a['unmountable'] ?? 0) > 0) $add('unmountable', '', 'a disk of the array is not mounted', false);
    foreach ($known as $s => $_) {
      if (!isset($disks[$s]) && !isset($retired[$s])) $add('slot_gone', (string)$s, "$s is no longer in the array", true);
    }
    $stage = 'ok';
  }
  foreach ($restoring as $s) {
    $s = (string)$s;
    if (isset($disks[$s]) && !in_array($s, array_column($p, 'slot'), true)) $add('restoring', $s, "$s is being restored (costrel-restore finish ends it)", true);
  }
  // order of the stages: the first problem in this list names the state
  $order = ['unreadable', 'new_config', 'disk_missing', 'disk_wrong', 'array_error', 'replaced_unformatted',
            'unmountable', 'disk_error', 'replaced', 'disk_empty', 'slot_gone', 'restoring'];
  usort($p, static fn($x, $y) => array_search($x['code'], $order, true) <=> array_search($y['code'], $order, true));
  if ($p) $stage = $p[0]['code'];
  $slots = array_values(array_unique(array_filter(array_column($p, 'slot'))));
  $notes = [];
  foreach ($disks as $s => $d) {
    if ($known && !isset($known[$s])) $notes[] = "$s is new in the array";
  }
  return [
    'ok'       => !$p && $stage === 'ok',
    'stage'    => $stage,
    'restore'  => (bool)array_filter(array_column($p, 'restore')),
    'slots'    => $slots,
    'problems' => array_map(static fn($x) => ['code' => $x['code'], 'slot' => $x['slot'], 'msg' => $x['msg']], $p),
    'notes'    => $notes,
  ];
}
