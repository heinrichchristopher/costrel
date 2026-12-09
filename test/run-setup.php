<?php
/* test helper: assigns every unit of /mnt/user/<share> (depth of the source) to disk <d>, except
   the units given after it, which go to disk <e>.  php run-setup.php <source> <d> <e> [unit...] */
declare(strict_types=1);
$inc = '/usr/local/emhttp/plugins/costrel/include';
foreach (['base', 'model', 'inventory', 'assign'] as $m) require_once "$inc/$m.php";
[, $sid, $d, $e] = $argv; $other = array_flip(array_slice($argv, 4));
$src = costrel_model()['sources'][$sid];
$root = "/mnt/user/$src[share]";
$units = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
  if (!$f->isFile()) continue;
  $units[costrel_unit_of(substr($f->getPathname(), strlen($root) + 1), (int)$src['depth'])] = true;
}
[, $err] = costrel_assign_update(static function (array $a) use ($sid, $d, $e, $other, $units) {
  $a['sources'][$sid] = ['units' => [], 'split' => []];
  foreach ($units as $u => $_) $a['sources'][$sid]['units'][(string)$u] = ['disk' => isset($other[(string)$u]) ? $e : $d, 'from' => '', 'size' => 1, 'base' => 1, 'since' => 1, 'gone' => 0, 'ready' => 0];
  return [$a, null];
});
echo $err ? implode("\n", $err) . "\n" : count($units) . "\n";
exit($err ? 1 : 0);
