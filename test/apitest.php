<?php
/* Drives include/api.php from the command line (Shive's harness):
   php test/apitest.php GET|POST 'op=...&k=v' [nocsrf|badcsrf]
   POST sends the token of /var/local/emhttp/var.ini unless nocsrf (none) or badcsrf (a wrong one). */
[, $method, $qs] = $argv + [2 => ''];
$_SERVER['REQUEST_METHOD'] = $method;
parse_str($qs, $p);
preg_match('/^csrf_token="?([^"\n]*)"?$/m', (string)@file_get_contents('/var/local/emhttp/var.ini'), $m);
$mode = $argv[3] ?? '';
$tok = $mode === 'nocsrf' ? null : ($mode === 'badcsrf' ? 'WRONG' : ($m[1] ?? ''));
if ($method === 'POST') { $_POST = $p; if ($tok !== null) $_POST['csrf_token'] = $tok; } else $_GET = $p;
// test/run.sh: every message of a reply (the fields include/i18n.php translates) goes to the corpus
// that the suite's last section checks for German - only while the replies are English
if ($corpus = getenv('COSTREL_TEST_CORPUS')) ob_start(static function (string $out) use ($corpus): string {
  if (!function_exists('costrel_lang') || costrel_lang() !== 'en') return $out;
  $msgs = [];
  $walk = static function ($v, bool $msg) use (&$walk, &$msgs): void {
    if (is_string($v)) { if ($msg) foreach (explode("\n", $v) as $l) if (trim($l) !== '') $msgs[] = $l; return; }
    if (is_array($v)) foreach ($v as $k => $x) $walk($x, $msg || (is_string($k) && in_array($k, COSTREL_TR_KEYS, true)));
  };
  $walk(json_decode($out, true), false);
  if ($msgs) file_put_contents($corpus, implode('', array_map(static fn($m) => "API: $m\n", $msgs)), FILE_APPEND);
  return $out;
});
require '/usr/local/emhttp/plugins/costrel/include/api.php';
