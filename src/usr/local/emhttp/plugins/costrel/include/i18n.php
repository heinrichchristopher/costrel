<?php
/* costrel - translation, Shive's model (docs/ARCHITECTURE.md, GUI). German when Unraid's locale is
   German (de_*) AND that language pack is installed; English otherwise. English is the source language everywhere: code, state files,
   logs and run messages are English; translation happens only on the way out.

   - costrel_t($fmt, ...$args)  forward: look up an English format, fill %s/%d (pages, PHP output)
   - costrel_tr($text)          reverse: an English message built elsewhere (bash, PHP, state files)
                              is matched against the catalog formats and rebuilt in German - so
                              messages stay English where they are produced and stored
   - costrel_tr_reply($data)    applies costrel_tr to the message fields of an API reply
   The catalog is include/lang/de_DE.json: {"English format": "German format"}. Placeholders are
   %s (text) and %d (number); every other "%" is literal. No sprintf: "% full" must stay text. */

const COSTREL_LANG_DIR = '/usr/local/emhttp/languages';
const COSTREL_DYNAMIX_CFG = '/boot/config/plugins/dynamix/dynamix.cfg';
// keys of API replies whose string values are human-readable messages
const COSTREL_TR_MIN_LITERAL = 7;
// the prefix of a script's log lines ("setup: "), dropped where a line becomes a message for a person
const COSTREL_SCRIPT_PREFIX = '(?:run|verify|restore|setup|assign|share|inventory|plan|watch|auto|trigger): ';
const COSTREL_TR_KEYS = ['error', 'errors', 'warnings', 'messages', 'msg', 'text', 'reason', 'reasons', 'message', 'hint',
                         'why', 'mode_why', 'problems', 'subject'];

/* The one language rule. Unraid keeps the display language in dynamix.cfg ([display] locale) and
   copies it into the session at login; the pack itself is unpacked to COSTREL_LANG_DIR/<locale>. */
function costrel_locale(): string {
  static $loc = null;
  if ($loc !== null) return $loc;
  $c = @parse_ini_file(COSTREL_DYNAMIX_CFG, true) ?: [];
  $loc = (string)($c['display']['locale'] ?? $c['locale'] ?? '');
  return $loc;
}
function costrel_lang(): string {
  static $lang = null;
  if ($lang !== null) return $lang;
  if (defined('COSTREL_LANG_FORCE')) return $lang = COSTREL_LANG_FORCE;   // test/i18n.php only
  $loc = costrel_locale();
  $lang = (preg_match('/^de_[A-Z]{2}$/', $loc) && is_dir(COSTREL_LANG_DIR . "/$loc")) ? 'de' : 'en';
  return $lang;
}
function costrel_catalog(): array {
  static $cat = null;
  if ($cat !== null) return $cat;
  if (costrel_lang() !== 'de') return $cat = [];
  $cat = json_decode((string)@file_get_contents(__DIR__ . '/lang/de_DE.json'), true);
  return $cat = is_array($cat) ? $cat : [];
}

// fill %s / %d in order; a literal "%" that is not followed by s or d stays as it is. A %d in German
// writes a decimal comma ("1,05 GB"), like the GUI's Costrel.util.num
function costrel_fill(string $fmt, array $args): string {
  $i = 0;
  $de = costrel_lang() === 'de';
  return preg_replace_callback('/%[sd]/', function ($m) use (&$i, $args, $de) {
    $v = $args[$i++] ?? '';
    if ($m[0] !== '%d' || !is_numeric($v)) return (string)$v;
    $n = (string)(0 + $v);
    return $de ? str_replace('.', ',', $n) : $n;
  }, $fmt);
}
function costrel_t(string $fmt, ...$args): string {
  $c = costrel_catalog();
  return costrel_fill($c[$fmt] ?? $fmt, $args);
}

/* Reverse matching. Formats are tried most specific first (longest literal text), each as an
   anchored regex: %s = any text (also none), %d = a number. Captured %s values are translated too (they are
   often messages themselves, or lists of them joined with "; " / ", "). */
function costrel_patterns(): array {
  static $p = null;
  if ($p !== null) return $p;
  $p = [];
  foreach (costrel_catalog() as $en => $de) {
    // short formats ("keep %s", "%s (new)") are for t() only: as patterns they would catch
    // unrelated text, so a pattern needs at least COSTREL_TR_MIN_LITERAL characters of its own
    if (!preg_match('/%[sd]/', $en) || strlen(preg_replace('/%[sd]/', '', $en)) < COSTREL_TR_MIN_LITERAL) continue;
    $re = '';
    foreach (preg_split('/(%[sd])/', $en, -1, PREG_SPLIT_DELIM_CAPTURE) as $part)
      $re .= $part === '%s' ? '(.*?)' : ($part === '%d' ? '(-?[0-9]+(?:\.[0-9]+)?)' : preg_quote($part, '/'));
    $p[] = ['re' => '/^' . $re . '$/su', 'de' => $de, 'lit' => strlen(preg_replace('/%[sd]/', '', $en)), 'en' => $en];
  }
  usort($p, fn($a, $b) => $b['lit'] <=> $a['lit'] ?: strcmp($a['en'], $b['en']));
  return $p;
}
function costrel_tr(string $text, int $depth = 0): string {
  $c = costrel_catalog();
  if (!$c || $text === '' || $depth > 4) return $text;
  if (isset($c[$text])) return $c[$text];
  if (str_contains($text, "\n")) return implode("\n", array_map(fn($l) => costrel_tr($l, $depth + 1), explode("\n", $text)));
  foreach (costrel_patterns() as $p) {
    if (!preg_match($p['re'], $text, $m)) continue;
    array_shift($m);
    return costrel_fill($p['de'], array_map(fn($a) => costrel_tr_part($a, $depth + 1), $m));
  }
  // several messages joined with "; " (e.g. all validation errors in one "error" field)
  if (str_contains($text, '; ')) return implode('; ', array_map(fn($x) => costrel_tr($x, $depth + 1), explode('; ', $text)));
  return $text;
}
// a captured value: a message itself, or a list of messages
function costrel_tr_part(string $a, int $depth): string {
  $t = costrel_tr($a, $depth);
  if ($t !== $a) return $t;
  foreach (['; ', ', '] as $sep)
    if (str_contains($a, $sep)) {
      $parts = explode($sep, $a);
      $tp = array_map(fn($x) => costrel_tr($x, $depth), $parts);
      if ($tp !== $parts) return implode($sep, $tp);
    }
  return $a;
}
function costrel_tr_reply($v, bool $msg = false) {
  if (costrel_lang() !== 'de') return $v;
  if (is_string($v)) return $msg ? costrel_tr($v) : $v;
  if (!is_array($v)) return $v;
  foreach ($v as $k => $x) $v[$k] = costrel_tr_reply($x, $msg || (is_string($k) && in_array($k, COSTREL_TR_KEYS, true)));
  return $v;
}

/* Tab titles are translated by Unraid itself (its _() on the .page Title), from the language
   pack's directory: for /Settings/Costrel it also reads <pack>/costrel.txt. Costrel writes that file
   from its catalog - only into an installed pack, never over a file the pack ships itself (ours
   carry COSTREL_TITLES_MARK), and drops Unraid's cached .dot so a change takes effect. The pack
   lives in RAM, so this costs no flash writes; it runs at install/boot and on every Costrel page. */
const COSTREL_TITLES_MARK = '; generated by Costrel - translations of its tab titles';
const COSTREL_TITLES = ['Overview', 'Sources & Assignment', 'Restore', 'History & Logs', 'Options'];
// Unraid's _() key normalisation (Translations.php, default branch)
function costrel_unraid_key(string $t): string {
  return preg_replace(['/\&amp;|[\?\{\}\|\&\~\!\[\]\(\)\/\\\\:\*^\.\"\']|<.+?\/?>/', '/^(null|yes|no|true|false|on|off|none)$/i', '/  +/'], ['', '$1.', ' '], trim($t));
}
function costrel_titles_sync(): string {
  $loc = costrel_locale();
  if (!preg_match('/^[a-z]{2}_[A-Z]{2}$/', $loc) || !is_dir(COSTREL_LANG_DIR . "/$loc")) return 'no pack';
  $f = COSTREL_LANG_DIR . "/$loc/costrel.txt";
  $cur = @file_get_contents($f);
  if ($cur !== false && !str_starts_with($cur, COSTREL_TITLES_MARK)) return 'pack has its own';
  if (costrel_lang() !== 'de') {   // a pack Costrel has no translation for: nothing of ours may stay
    if ($cur !== false) { @unlink($f); @unlink(COSTREL_LANG_DIR . "/$loc/costrel.dot"); }
    return 'not translated';
  }
  $c = costrel_catalog();
  $lines = [COSTREL_TITLES_MARK];
  foreach (COSTREL_TITLES as $en) if (isset($c[$en])) $lines[] = costrel_unraid_key($en) . '=' . $c[$en];
  $new = implode("\n", $lines) . "\n";
  if ($cur === $new) return 'current';
  if (@file_put_contents($f, $new) === false) return 'not writable';
  @unlink(COSTREL_LANG_DIR . "/$loc/costrel.dot");
  return 'written';
}
function costrel_titles_remove(): void {
  foreach (glob(COSTREL_LANG_DIR . '/*/costrel.txt') ?: [] as $f)
    if (str_starts_with((string)@file_get_contents($f), COSTREL_TITLES_MARK)) { @unlink($f); @unlink(substr($f, 0, -3) . 'dot'); }
}

// for the browser: the catalog (German only) as a script tag
function costrel_i18n_script(): string {
  $c = costrel_catalog();
  return '<script>window.COSTREL_LANG = ' . json_encode(costrel_lang()) . '; window.COSTREL_I18N = '
       . ($c ? json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) : '{}') . ";</script>\n";
}
