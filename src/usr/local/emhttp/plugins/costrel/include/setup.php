<?php
/* costrel - "set up disk": which attached disk may become a cold disk, and the files Costrel puts
   on it. The shell side (costrel-setup) collects the facts of every disk and does the formatting;
   every decision is here.

   A disk is offered only when ALL of this holds (docs/KONZEPT.md, Schutzregeln):
     - it is attached through USB (the dock; internal disks are never offered - this also keeps a
       new array disk that is not formatted yet out of reach)
     - it is not the boot device and not known to emhttpd (any slot of disks.ini: array, parity,
       pools, flash - by device name and by disk id)
     - it is not the RDX dock registered in Shive (same author; rdx.cfg DOCK_SERIAL / DOCK_BYID),
       whether Shive's RDX is switched on or not: a blank cartridge in it is Shive's
     - nothing on it is mounted, used as swap or held by another device (LUKS, md, dm)
     - it has a serial number (ID_SERIAL_SHORT, else ID_SERIAL without "-N:N") and is at least 1 GB
     - it is empty (no partition table, no file system signature - wipefs lists none, blkid alone
       says nothing when it finds several - and no partition the kernel sees), or Costrel knows it as one of
       its own retired cold disks (same serial). An active cold disk is never set up again; a disk
       with foreign content is refused. */
declare(strict_types=1);
require_once __DIR__ . '/base.php';
require_once __DIR__ . '/model.php';

const COSTREL_SETUP_MIN = 1000000000;
const COSTREL_SHIVE_RDX_CFG = '/boot/config/plugins/shive/rdx/rdx.cfg';

/* The serial a cold disk is recognised by. */
function costrel_disk_serial(string $short, string $serial): string {
  if ($short !== '') return $short;
  return (string)preg_replace('/-\d+:\d+$/', '', $serial);
}

/* Every device and disk id emhttpd knows (all sections of disks.ini). */
function costrel_unraid_devices(string $dir = COSTREL_EMHTTP): array {
  $dev = []; $ids = [];
  foreach (costrel_ini_read("$dir/disks.ini", true) as $d) {
    if (($d['device'] ?? '') !== '') $dev[$d['device']] = true;
    foreach (['id', 'idSb'] as $k) {
      if (($d[$k] ?? '') === '') continue;
      $ids[$d[$k]] = true;
      $ids[(string)preg_replace('/-\d+:\d+$/', '', $d[$k])] = true;   // the flash's id carries "-0:0"
    }
  }
  return [$dev, $ids];
}

/* The RDX dock registered in Shive: ['serial' => udev ID_SERIAL, 'byid' => usb-...], '' when none. */
function costrel_shive_dock(string $file = COSTREL_SHIVE_RDX_CFG): array {
  $c = is_file($file) ? costrel_ini_read($file) : [];
  return ['serial' => trim((string)($c['DOCK_SERIAL'] ?? '')), 'byid' => trim((string)($c['DOCK_BYID'] ?? ''))];
}

/* One verdict per disk. $facts: {boot, swap: [dev...], devices: [{name, size, serial_short,
   serial, usb, byid, pttype, sigs: [{dev, type, uuid, label}] (the disk and every partition the
   kernel sees), mounted, holders, probed, unclear (a probe failed), signatures (wipefs: every
   signature of the disk and its partitions)}]}.
   Returns name => {ok, content, reason, serial, ...} where content is blank | retired (own
   retired disk; its label in `disk`, its id in `disk_id`) | active | foreign | unknown. */
function costrel_setup_verdicts(array $facts, array $m, array $unraid, array $dock = ['serial' => '', 'byid' => '']): array {
  [$udev, $uids] = $unraid;
  $swap = array_flip(array_map('basename', (array)($facts['swap'] ?? [])));
  $out = [];
  foreach ((array)($facts['devices'] ?? []) as $d) {
    $name = (string)($d['name'] ?? '');
    if (!preg_match('/^[a-z][a-z0-9]*$/', $name)) continue;
    $serial = costrel_disk_serial((string)($d['serial_short'] ?? ''), (string)($d['serial'] ?? ''));
    $full = (string)preg_replace('/-\d+:\d+$/', '', (string)($d['serial'] ?? ''));
    $v = ['name' => $name, 'serial' => $serial, 'size' => (int)($d['size'] ?? 0), 'byid' => (string)($d['byid'] ?? ''),
          'ok' => false, 'content' => 'unknown', 'reason' => '', 'disk' => '', 'disk_id' => ''];
    $sigs = array_values(array_filter((array)($d['sigs'] ?? []), static fn($s) => ($s['type'] ?? '') !== ''));
    $parts = array_map(static fn($s) => basename((string)($s['dev'] ?? '')), (array)($d['sigs'] ?? []));
    // a partition the kernel sees is content, even when blkid names no type for it
    $kparts = array_filter($parts, static fn($p) => $p !== $name);
    // what is on it
    $known = null;
    foreach ($m['disks'] as $id => $x) if ($serial !== '' && ($x['serial'] ?? '') === $serial && $x['state'] !== 'planned') { $known = [(string)$id, $x]; if ($x['state'] === 'active') break; }
    if ($known) { $v['content'] = $known[1]['state'] === 'active' ? 'active' : 'retired'; $v['disk'] = (string)$known[1]['label']; $v['disk_id'] = $known[0]; }
    elseif (($d['probed'] ?? true) === false) $v['content'] = 'unknown';   // not read (costrel-setup facts)
    elseif (($d['pttype'] ?? '') === '' && !$sigs && !$kparts && empty($d['unclear']) && (int)($d['signatures'] ?? 0) === 0) $v['content'] = 'blank';
    else $v['content'] = 'foreign';
    // may it be set up? (first reason wins; the order goes from "never" to "not now")
    $reason = '';
    if (empty($d['usb'])) $reason = 'not attached through USB';
    elseif ($name === (string)($facts['boot'] ?? '')) $reason = 'the Unraid boot device';
    elseif (($dock['serial'] !== '' && ($d['serial'] ?? '') === $dock['serial']) || ($dock['byid'] !== '' && $v['byid'] === $dock['byid']))
      $reason = 'the RDX dock registered in Shive';
    elseif (isset($udev[$name]) || ($full !== '' && isset($uids[$full])) || ($serial !== '' && isset($uids[$serial]))
            || (($d['serial'] ?? '') !== '' && isset($uids[(string)$d['serial']]))) $reason = 'assigned in Unraid (array, pool or flash)';
    elseif (!empty($d['mounted'])) $reason = 'mounted';
    elseif (!empty($d['holders']) || isset($swap[$name]) || array_intersect_key($swap, array_flip($parts))) $reason = 'in use (swap, LUKS, RAID or device mapper)';
    elseif ($serial === '') $reason = 'no serial number';
    elseif (!costrel_valid_serial($serial)) $reason = 'serial number with unusual characters';
    elseif ($v['size'] < COSTREL_SETUP_MIN) $reason = 'smaller than 1 GB';
    elseif ($v['content'] === 'active') $reason = "it is the cold disk {$v['disk']}";
    elseif ($v['content'] === 'foreign') $reason = 'it holds data (partition table or file system) and is not a retired cold disk of Costrel';
    $v['reason'] = $reason;
    $v['ok'] = $reason === '';
    $out[$name] = $v;
  }
  ksort($out, SORT_NATURAL);
  return $out;
}

/* Which disk record a setup fills: a planned disk (by id or label), or a new one for a source.
   Returns [id ('' = new), source id, label, errors]. Nothing is changed. */
function costrel_setup_target(string $disk, string $source, string $label, array $m): array {
  if ($disk !== '') {
    $id = costrel_disk_resolve($disk, $m);
    if ($id === '' || $m['disks'][$id]['state'] !== 'planned') return ['', '', '', ["$disk is not a planned disk"]];
    return [$id, (string)$m['disks'][$id]['source'], (string)$m['disks'][$id]['label'], []];
  }
  $sid = costrel_source_resolve($source, $m);
  if ($sid === '') return ['', '', '', ['unknown source']];
  if (!costrel_valid_label($label)) return ['', '', '', ['invalid label (1-12 characters: letters, digits, . _ -)']];
  foreach ($m['disks'] as $x) if ($x['state'] !== 'retired' && $x['label'] === $label) return ['', '', '', ["the label $label is already used"]];
  return ['', $sid, $label, []];
}

/* /.costrel/disk.json: the disk's identity, readable without Costrel. */
function costrel_setup_marker(string $id, array $m, string $serial, string $uuid, string $version): string {
  $d = $m['disks'][$id];
  $src = $m['sources'][$d['source']];
  return json_encode(['costrel' => 1, 'id' => $id, 'label' => $d['label'], 'serial' => $serial,
                      'xfs_uuid' => $uuid, 'source' => (string)$d['source'], 'share' => $src['share'],
                      'set_position' => (int)$d['order'] + 1, 'created' => gmdate('Y-m-d\TH:i:s\Z'),
                      'costrel_version' => $version],
                     JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

/* The installed plugin's version (from the .plg Unraid installed), "dev" otherwise. */
function costrel_version(): string {
  $t = (string)@file_get_contents('/var/log/plugins/costrel.plg');
  // the .plg keeps its entities: the version is in <!ENTITY version "...">
  return preg_match('/<!ENTITY version\s+"([^"&]+)">/', $t, $v) ? $v[1] : 'dev';
}

/* LIESMICH.txt: what this disk is and how to read it on any Linux (for people, German). */
function costrel_setup_readme(string $label, string $share): string {
  return <<<TXT
Costrel-Sicherung „{$label}“
============================

Diese USB-Platte ist eine Sicherung des Unraid-Plugins Costrel. Sie enthält
eine Kopie eines Teils der Freigabe „{$share}“: ganze Ordner (Einheiten), mit den
Pfaden ab der Freigabe, z. B. {$share}/Filme/<Titel>/…

Lesen ohne Unraid (jedes Linux, Kernel 5.15 oder neuer):
  1. USB-Platte anschließen, mit  lsblk -o NAME,SIZE,FSTYPE,LABEL  suchen
     (Dateisystem xfs, Label „{$label}“).
  2. Nur lesend einhängen:  sudo mount -o ro /dev/sdX1 /mnt
  3. Die Dateien liegen als normale Ordner unter /mnt/{$share}/.
  4. Danach:  sudo umount /mnt

Was auf der Sicherung liegt, steht in COSTREL-INHALT.txt (nach jedem Lauf neu).
.costrel/disk.json ist die Kennung der Sicherung, .costrel/manifest.tsv.gz die
Dateiliste (Pfad, Größe, Änderungszeit). Bitte nichts davon von Hand ändern.

TXT;
}

/* COSTREL-INHALT.txt before the first run. */
function costrel_setup_contents_empty(string $label): string {
  return "Costrel – Inhalt der Sicherung „{$label}“\n\nStand: " . date('d.m.Y H:i') . "\n\nNoch leer: der erste Sicherungslauf füllt sie.\n";
}
