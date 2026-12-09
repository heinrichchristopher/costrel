<?php
/* Cases for the automation (include/auto.php): which disk a udev event means, what plugging in
   starts, the udev rule, the cron file, the reminders. Printed as JSON keyed by case; test/run.sh
   checks them. */
declare(strict_types=1);
$inc = '/usr/local/emhttp/plugins/costrel/include';
foreach (['base', 'model', 'setup', 'auto'] as $mod) require_once "$inc/$mod.php";
$out = [];
$day = 86400; $now = 1000 * $day;
$m = ['sources' => ['ssssss' => ['share' => 'm', 'depth' => 2, 'excludes' => []]],
      'disks' => ['aaaaaa' => ['label' => 'm1', 'source' => 'ssssss', 'state' => 'active', 'serial' => 'WX12A3BC4D5E', 'registered' => $now - 200 * $day,
                               'last_run' => ['time' => $now - 100 * $day], 'last_verify' => ['time' => $now - 40 * $day]],
                  'bbbbbb' => ['label' => 'm2', 'source' => 'ssssss', 'state' => 'active', 'serial' => 'USB_DISK_ABC', 'registered' => $now - 5 * $day],
                  'cccccc' => ['label' => 'old', 'source' => 'ssssss', 'state' => 'retired', 'serial' => 'OLDONE'],
                  'dddddd' => ['label' => 'm3', 'source' => 'ssssss', 'state' => 'planned'],
                  'eeeeee' => ['label' => 'm4', 'source' => 'ssssss', 'state' => 'active', 'serial' => 'EEE', 'registered' => $now - 300 * $day,
                               'last_run' => ['time' => $now - 100 * $day]]]];

// ---- which disk: ID_SERIAL_SHORT first, else ID_SERIAL without -N:N (costrel_disk_serial)
$out['match'] = [
  costrel_auto_match('WX12A3BC4D5E', 'WDC_WD80EFZZ-68BTXN0_WX12A3BC4D5E', $m),   // aaaaaa
  costrel_auto_match('', 'USB_DISK_ABC-0:0', $m),                         // bbbbbb
  costrel_auto_match('OLDONE', '', $m),                                   // retired: ''
  costrel_auto_match('NOSUCH', 'NOSUCH', $m),                             // ''
  costrel_auto_match('', '', $m),                                         // no serial: ''
  costrel_auto_match('A B', '', $m),                                      // not a valid serial: ''
];

// ---- what plugging in starts
$cfg = ['VERIFY_AUTO_DAYS' => '0'];
$no = ['open' => false, 'ready' => false, 'why' => 'no failed disk'];
$out['plan'] = [
  costrel_auto_plan('aaaaaa', $m, $cfg, $no, $now),
  costrel_auto_plan('aaaaaa', $m, $cfg, ['open' => true, 'ready' => true, 'why' => ''], $now),
  costrel_auto_plan('aaaaaa', $m, $cfg, ['open' => true, 'ready' => false, 'why' => 'disk3 is not formatted yet'], $now),
  costrel_auto_plan('aaaaaa', $m, ['VERIFY_AUTO_DAYS' => '30'], $no, $now),      // verified 40 days ago: due
  costrel_auto_plan('aaaaaa', $m, ['VERIFY_AUTO_DAYS' => '60'], $no, $now),      // not due
  costrel_auto_plan('bbbbbb', $m, ['VERIFY_AUTO_DAYS' => '60'], $no, $now),      // never verified: due
];

// ---- udev rule and cron file
$tmp = sys_get_temp_dir() . '/costrel-udev-' . getmypid() . '.rules';
@unlink($tmp);
$out['udev'] = [
  costrel_udev_rule(['AUTO_RUN' => 'no']),
  costrel_udev_rule(['AUTO_RUN' => 'yes']),
  costrel_udev_write(['AUTO_RUN' => 'yes'], $tmp),    // written: true
  costrel_udev_write(['AUTO_RUN' => 'yes'], $tmp),    // unchanged: false
  costrel_udev_write(['AUTO_RUN' => 'no'], $tmp),     // the same rule: false
  is_file($tmp),
  costrel_udev_write(['AUTO_RUN' => 'no'], $tmp),     // still the same: false
];
$out['cron'] = costrel_cron_content();

// ---- reminders
$rcfg = ['REMIND_PENDING_DAYS' => '14', 'REMIND_UNSEEN_DAYS' => '90', 'INVENTORY_WARN_DAYS' => '14'];
$pend = ['disks' => [
  ['disk' => 'aaaaaa', 'label' => 'm1', 'units' => [['last' => $now - 20 * $day, 'busy' => false], ['last' => $now - 2 * $day, 'busy' => false],
                                                    ['last' => $now - 30 * $day, 'busy' => true]]],
  ['disk' => 'bbbbbb', 'label' => 'm2', 'units' => [['last' => $now - 3 * $day, 'busy' => false]]],
]];
$scans = ['disk1' => $now - 20 * $day, 'disk2' => $now - $day];
[$n1, $r1] = costrel_remind_due($m, $pend, $scans, [], $rcfg, $now);
$out['remind'] = array_map(static fn($n) => [$n['key'], $n['level'], $n['subject']], $n1);
$out['remind_text'] = $n1[0]['text'] ?? '';
$out['remind_state'] = $r1;
// three days later: nothing again; the pending of m1 is gone (plugged in): its key is dropped
[$n2, $r2] = costrel_remind_due($m, ['disks' => []], $scans, $r1, $rcfg, $now + 3 * $day);
$out['remind_again'] = [count($n2), array_keys($r2)];
// a week after the first: the inventory again
[$n3] = costrel_remind_due($m, ['disks' => []], $scans, $r2, $rcfg, $now + 7 * $day);
$out['remind_week'] = array_column($n3, 'key');
// m4 plugged in 10 days ago (the history's seen.json), its run refused: not "not plugged in"
[$n5] = costrel_remind_due($m, ['disks' => []], [], [], $rcfg, $now, ['eeeeee' => $now - 10 * $day]);
$out['remind_seen'] = array_column($n5, 'key');
// off
[$n4] = costrel_remind_due($m, $pend, $scans, [], ['REMIND_PENDING_DAYS' => '0', 'REMIND_UNSEEN_DAYS' => '0', 'INVENTORY_WARN_DAYS' => '14'], $now);
$out['remind_off'] = array_column($n4, 'key');
// one unit, one day (thresholds of 1 day): the texts for 1
[$n6] = costrel_remind_due($m, ['disks' => [['disk' => 'bbbbbb', 'label' => 'm2', 'units' => [['last' => $now - $day - 60, 'busy' => false]]]]],
  ['disk2' => $now - $day - 60], [], ['REMIND_PENDING_DAYS' => '1', 'REMIND_UNSEEN_DAYS' => '1', 'INVENTORY_WARN_DAYS' => '1'], $now, ['eeeeee' => $now - $day - 60]);
$k6 = array_column($n6, null, 'key');
$out['remind_one'] = [$k6['pending:bbbbbb']['text'] ?? '', $k6['unseen:eeeeee']['subject'] ?? '', $k6['inventory:disk2']['subject'] ?? ''];

echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
