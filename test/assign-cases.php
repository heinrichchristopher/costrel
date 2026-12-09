<?php
/* Cases for costrel_assign_source(), printed as JSON keyed by case; test/run.sh checks them.
   Disks of 1000 bytes: buffer line 925 (7.5 %), hard limit 980 (98 %). */
declare(strict_types=1);
$inc = '/usr/local/emhttp/plugins/costrel/include';
foreach (['base', 'model', 'inventory', 'assign'] as $m) require_once "$inc/$m.php";
$cfg = ['ASSIGN_BUFFER_PCT' => '7.5', 'ASSIGN_HARD_PCT' => '98'];
$disk = fn($label, $state = 'active', $cap = 1000) => ['label' => $label, 'state' => $state, 'capacity' => $cap, 'order' => 0];
$AB = ['aaaaaa' => $disk('A'), 'bbbbbb' => $disk('B')];
$e = fn($d, $size, $base = null, $from = '', $gone = 0) => ['disk' => $d, 'from' => $from, 'size' => $size, 'base' => $base ?? $size, 'since' => 1, 'gone' => $gone];
$u = fn(array $sizes) => array_map(fn($s) => ['used' => $s], $sizes);
$run = function (array $entries, array $units, array $set, array $split = []) use ($cfg) {
  [$t, $r] = costrel_assign_source($entries, $units, $set, $cfg, 100, $split);
  return ['t' => array_map(fn($x) => $x['disk'] . ($x['from'] !== '' ? "<$x[from]" : '') . ($x['gone'] ? ' gone' : ''), $t)] + $r;
};
$out = [
  'firstfit'  => $run([], $u(['c' => 300, 'a' => 500, 'b' => 400]), $AB),
  'stable'    => $run(['b' => $e('bbbbbb', 400)], $u(['a' => 500, 'b' => 400]), $AB),
  'growth'    => $run(['a' => $e('aaaaaa', 560, 500), 'b' => $e('aaaaaa', 400)], $u(['a' => 560, 'b' => 400, 'c' => 10]), $AB),
  'overflow'  => $run(['a' => $e('aaaaaa', 600, 500), 'b' => $e('aaaaaa', 400)], $u(['a' => 600, 'b' => 400]), $AB),
  'overflow_planned' => $run(['a' => $e('aaaaaa', 600, 500), 'b' => $e('aaaaaa', 400)], $u(['a' => 600, 'b' => 400]),
                             ['aaaaaa' => $disk('A', 'planned'), 'bbbbbb' => $disk('B')]),
  'full'      => $run([], $u(['a' => 900, 'b' => 100]), ['aaaaaa' => $disk('A')]),
  'toobig'    => $run([], $u(['x' => 2000]), $AB),
  'nodisks'   => $run([], $u(['x' => 1]), []),
  'gone'      => $run(['a' => $e('aaaaaa', 300), 'p' => $e('pppppp', 5)], $u(['b' => 700]), $AB + ['pppppp' => $disk('P', 'planned')]),
  'leftset'   => $run(['a' => $e('cccccc', 300)], $u(['a' => 300]), $AB),
  'split'     => $run(['S/X' => $e('aaaaaa', 800)], $u(['S/X/s1' => 400, 'S/X/s2' => 400]), $AB, ['S/X']),
  'split_move'=> $run(['S/X' => $e('aaaaaa', 800), 'T' => $e('aaaaaa', 300)], $u(['S/X/s1' => 400, 'S/X/s2' => 400, 'T' => 300]), $AB, ['S/X']),
  'join'      => $run(['S/X/s1' => $e('bbbbbb', 400), 'S/X/s2' => $e('aaaaaa', 200)], $u(['S/X' => 600]), $AB),
  'hint'      => $run(['a' => $e('aaaaaa', 970, 900)], $u(['a' => 970]), $AB),
  'numeric'   => $run([], $u(['2012' => 10, '10' => 10, '9' => 10]), $AB),
  // ids of digits only (handed out before costrel_new_id refused them) are int keys in PHP
  'digit_ids' => $run(['a' => $e('111111', 600, 500), 'b' => $e('111111', 400)], $u(['a' => 600, 'b' => 400, 'c' => 10]),
                      ['111111' => $disk('A'), '222222' => $disk('B')]),
];
echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
