<?php
/* costrel - exclusions per source (docs/KONZEPT.md, Randfälle: Ausschlüsse).

   One pattern language, two engines: costrel_excl_path() here (assignment, watcher, restore plan)
   and rsync in the run and the verify (costrel_excl_unit() turns the patterns into rules for one
   unit's folder). test/run.sh compares both on a real tree. So the language is small:
     name pattern  no "/" (but a trailing one): the name of a file or folder at any depth
                   (`*.partial`, `.Trash*`, `.DS_Store`, `@eaDir/`)
     path pattern  with "/": from the share's root, folder by folder (`Musik/Sortieren/`; a
                   folder `*` stands for any one folder: Filme, any title, Extras)
     trailing "/"  folders only; a folder that matches takes everything below it along
     wildcards     `*` any characters but "/", `?` one character, `[abc]` `[a-z]` `[!abc]`
   Not allowed: a backslash (rsync reads it literally in a pattern without wildcards, fnmatch as
   an escape), `**`, a leading "/", an empty, "." or ".." folder, other brackets. Matching is by
   bytes, like rsync (a `?` is one byte: one letter of ASCII, half of an umlaut). Blanks at both
   ends of a pattern are dropped (they come from a text field).

   Excluded counts as deleted from the share: not backed up, not pending, not counted in the
   assignment. What a cold disk holds of it goes like any deletion (KONZEPT, Löschregeln): a file
   in a unit with the next run (rsync hide rules: the receiver's copy is extraneous for --delete),
   counted by the brake, so a pattern added by mistake (`*.mkv`) stops at it; a unit whose folder is
   excluded vanishes from the assignment and keeps its grace period. Rules are "H" (sender side),
   never "-" or --delete-excluded: the loose files' subfolder rule ("-") protects the other units' folders.
   The restore plan restores an excluded file a cold disk still has; one it has not is "excluded on
   purpose", not lost. A change of the patterns makes the next run of each disk of the source a full
   one (source excl_at): a fast run looks only at what the journal saw. */
declare(strict_types=1);
require_once __DIR__ . '/base.php';

const COSTREL_EXCL_MAX = 64;            // patterns per source
const COSTREL_EXCL_LEN = 255;           // bytes per pattern
// one folder name of a pattern: literal bytes but / \ [ ], or a class of letters, digits, blank _ . -
const COSTREL_EXCL_COMP_RE = '/^(?:[^\/\\\\\[\]]|\[!?[A-Za-z0-9 _.\-]+\])+$/';

/* Checks a list of patterns. Returns [clean list (trimmed, empty lines and doubles dropped),
   errors (English, one per problem)]. */
function costrel_excl_check(array $list): array {
  $out = []; $err = [];
  foreach ($list as $p) {
    if (!is_string($p)) { $err[] = 'a pattern must be text'; continue; }
    $p = trim($p, " \t");
    if ($p === '') continue;
    if (!costrel_utf8($p)) { $err[] = 'a pattern is not valid UTF-8'; continue; }
    if (strlen($p) > COSTREL_EXCL_LEN) { $err[] = "$p: too long"; continue; }
    if (preg_match('/[\x00-\x1f\x7f]/', $p)) { $err[] = "$p: no control characters"; continue; }
    if ($p[0] === '/') { $err[] = "$p: no leading / (a path pattern starts at the share's root anyway)"; continue; }
    if (str_contains($p, '\\')) { $err[] = "$p: no backslash"; continue; }
    if (str_contains($p, '**')) { $err[] = "$p: no **"; continue; }
    $body = substr($p, -1) === '/' ? substr($p, 0, -1) : $p;
    $bad = '';
    foreach (explode('/', $body) as $c) {
      if ($c === '') { $bad = "$p: an empty folder name"; break; }
      if ($c === '.' || $c === '..') { $bad = "$p: no . or .. folder"; break; }
      if (!preg_match(COSTREL_EXCL_COMP_RE, $c)) { $bad = "$p: [ ] only as a class like [abc], [a-z] or [!abc]"; break; }
    }
    if ($bad !== '') { $err[] = $bad; continue; }
    if (!in_array($p, $out, true)) $out[] = $p;
  }
  $max = COSTREL_EXCL_MAX;
  if (count($out) > $max) $err[] = "at most $max patterns";
  return [$out, $err];
}

/* One folder name of a pattern as a byte regex (no /u: rsync matches bytes). */
function costrel_excl_re(string $c): string {
  $re = '';
  preg_match_all('/\[!?[^\]]+\]|./s', $c, $m);
  foreach ($m[0] as $t) {
    if ($t === '*') $re .= '[^\/]*';
    elseif ($t === '?') $re .= '[^\/]';
    elseif ($t[0] === '[' && strlen($t) > 2) {
      $neg = $t[1] === '!';
      $body = substr($t, $neg ? 2 : 1, -1);
      $re .= '[' . ($neg ? '^\/' : '') . str_replace(['\\', ']', '^', '/'], ['\\\\', '\]', '\^', '\/'], $body) . ']';
    } else $re .= preg_quote($t, '/');
  }
  return '/^' . $re . '$/s';
}

/* The checked patterns of a source, ready to match: names => [[regex, glob, dir only]],
   paths => [[[regex...], [glob...], dir only]]. Patterns that do not pass the check are left out
   (the model never holds one). */
function costrel_excl_compile(array $list): array {
  static $cache = [];
  $key = implode("\0", $list);
  if (isset($cache[$key])) return $cache[$key];
  [$clean] = costrel_excl_check($list);
  $c = ['names' => [], 'paths' => []];
  foreach ($clean as $p) {
    $dir = substr($p, -1) === '/';
    $body = $dir ? substr($p, 0, -1) : $p;
    $parts = explode('/', $body);
    if (count($parts) === 1) $c['names'][] = [costrel_excl_re($body), $body, $dir];
    else $c['paths'][] = [array_map('costrel_excl_re', $parts), $parts, $dir];
  }
  return $cache[$key] = $c;
}
function costrel_excl_empty(): array { return ['names' => [], 'paths' => []]; }
function costrel_excl_none(array $c): bool { return !$c['names'] && !$c['paths']; }
/* The compiled patterns of a source of the model. */
function costrel_excl_of(array $src): array { return costrel_excl_compile(array_values(array_filter((array)($src['excludes'] ?? []), 'is_string'))); }

/* Is this path below the share excluded? $dir: the path is a folder (its last name may match a
   folders-only pattern), else a file. */
function costrel_excl_path(array $c, string $path, bool $dir = false): bool {
  if (costrel_excl_none($c) || $path === '') return false;
  $comps = explode('/', $path);
  $n = count($comps);
  foreach ($c['names'] as [$re, , $donly]) {
    foreach ($comps as $i => $name) {
      if ($donly && $i === $n - 1 && !$dir) continue;
      if (preg_match($re, $name)) return true;
    }
  }
  foreach ($c['paths'] as [$res, , $donly]) {
    $k = count($res);
    if ($k > $n || ($k === $n && $donly && !$dir)) continue;
    $all = true;
    for ($i = 0; $i < $k; $i++) if (!preg_match($res[$i], $comps[$i])) { $all = false; break; }
    if ($all) return true;
  }
  return false;
}

/* The rsync rules (without the rule terminator) for the folder of one unit, relative to it, or
   null when the unit's folder itself is excluded (then nothing of it is backed up). */
function costrel_excl_unit(array $c, string $unit): ?array {
  $folder = $unit === '/' ? '' : rtrim($unit, '/');
  $f = $folder === '' ? [] : explode('/', $folder);
  $m = count($f);
  $rules = [];
  foreach ($c['names'] as [$re, $glob, $donly]) {
    foreach ($f as $name) if (preg_match($re, $name)) return null;
    $rules[] = 'H ' . $glob . ($donly ? '/' : '');
  }
  foreach ($c['paths'] as [$res, $globs, $donly]) {
    $k = count($res);
    $match = true;
    for ($i = 0; $i < min($k, $m); $i++) if (!preg_match($res[$i], $f[$i])) { $match = false; break; }
    if (!$match) continue;
    if ($k <= $m) return null;
    $rules[] = 'H /' . implode('/', array_slice($globs, $m)) . ($donly ? '/' : '');
  }
  return $rules;
}

/* The merge file (rsync --from0) of one unit's rules; '' when none. A unit whose folder is
   excluded (only until the assignment ran after the change: then it has vanished) gets "- *":
   nothing is sent and nothing on the cold disk deleted - its grace period decides. */
function costrel_excl_rules(array $c, string $unit): string {
  $r = costrel_excl_unit($c, $unit);
  if ($r === null) $r = ['- *'];
  return $r ? implode("\0", $r) . "\0" : '';
}
