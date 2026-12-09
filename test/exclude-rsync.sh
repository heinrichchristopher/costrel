#!/bin/bash
# costrel - test/run.sh helper: the exclusion matcher of include/exclude.php (assignment, watcher,
# restore plan) against rsync's decision with the rules exclude.php writes for the run and the
# verify, on a real tree with the mandatory awkward names; then the deletion semantics (hide
# rules delete the cold disk's excluded copies, the loose files' subfolder rule protects folders).
# Exit 0 when both agree everywhere; prints the differences otherwise.
set -o pipefail
INC=${INC:-/usr/local/emhttp/plugins/costrel/include}
T=$(mktemp -d); S=$T/share
mk() { mkdir -p -- "$S/$(dirname -- "$1")"; printf x > "$S/$1"; }
for f in "Filme/Alien (1979)/Alien.mkv" "Filme/Alien (1979)/Extras/Making of.mkv" "Filme/Alien (1979)/x.partial" \
         "Filme/Tom & Jerry [REC]/a.mkv" "Filme/Tom & Jerry [REC]/.DS_Store" "Filme/-lead/\$dollar.mkv" "Filme/-lead/Extras" \
         "Filme/Über·Ä/Extras/b.nfo" "Filme/Über·Ä/.Trash-1000/c" "Musik/Sortieren/a.mp3" "Musik/Sortieren2/a.mp3" \
         "Musik/Album/@eaDir/t.jpg" "Musik/Album/song.mp3" "Musik/@eaDir" "Musik/loose.partial" "Musik/loose.mp3" \
         "Serien/S1/E1.mkv" "Serien/S1/Extras.txt" "top.partial" "top.txt" "Serien/x.y/z" "Musik/Album/Sortieren/k" "Serien/Andere/e" "Musik/x.yz/f" "Musik/Album/x.y" "Musik/Album/Sortieren2.partialx" "Musik/-lead" "Filme/Tom & Jerry REC/k"; do mk "$f"; done
PATS=$'*.partial\n.DS_Store\n.Trash*\n@eaDir/\nMusik/Sortieren/\nFilme/*/Extras/\nSerien/S[0-9]/Extras.txt\nx.?\nÜber*/b.nfo\nSerien/[!S]*\n-lead\n  Tom & Jerry [R]EC  '
fail=0
# units: depth 1 and 2 folders, and the loose files of each folder (and of the root)
mapfile -d '' units < <(cd "$S" && { find . -mindepth 1 -maxdepth 3 -type d -printf '%P\0'; printf '/\0'; find . -mindepth 1 -maxdepth 1 -type d -printf '%P/\0'; })
for u in "${units[@]}"; do
  php -r 'require "'"$INC"'/exclude.php"; $c = costrel_excl_compile(explode("\n", $argv[1])); file_put_contents($argv[3], costrel_excl_rules($c, $argv[2]));
    $dir = $argv[2] === "/" ? "" : rtrim($argv[2], "/"); $loose = substr($argv[2], -1) === "/";
    $root = $argv[4] . ($dir === "" ? "" : "/$dir");
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $o = [];
    foreach ($it as $f) { if (!$f->isFile()) continue; $rel = substr($f->getPathname(), strlen($root) + 1);
      if ($loose && str_contains($rel, "/")) continue;
      if (!costrel_excl_path($c, ($dir === "" ? "" : "$dir/") . $rel)) $o[] = $rel; }
    sort($o, SORT_STRING); echo implode("\n", $o), $o ? "\n" : "";' "$PATS" "$u" "$T/rules" "$S" > "$T/php"
  dir=${u%/}; [ "$u" = / ] && dir=
  src="$S${dir:+/$dir}"; f=(); [ -s "$T/rules" ] && f+=(--from0 --filter="merge $T/rules"); [ "${u: -1}" = / ] && f+=(--filter='- /*/')
  rm -rf "$T/dst"; mkdir "$T/dst"
  rsync -a "${f[@]}" "$src/" "$T/dst/"
  (cd "$T/dst" && find . -type f -printf '%P\n' | LC_ALL=C sort) > "$T/rs"
  LC_ALL=C sort "$T/php" -o "$T/php"
  if ! cmp -s "$T/php" "$T/rs"; then echo "DIFF unit '$u':"; diff "$T/php" "$T/rs"; fail=1; fi
done
# deletion: hide rules delete the receiver's excluded copies; the loose subfolder rule protects folders
rm -rf "$T/dst"; mkdir -p "$T/dst/Sub"; printf y > "$T/dst/Sub/keep"; printf y > "$T/dst/old.partial"; printf y > "$T/dst/loose.mp3"
php -r 'require "'"$INC"'/exclude.php"; file_put_contents($argv[2], costrel_excl_rules(costrel_excl_compile(explode("\n", $argv[1])), "Musik/"));' "$PATS" "$T/rules"
rsync -a --delete --from0 --filter="merge $T/rules" --filter='- /*/' "$S/Musik/" "$T/dst/"
[ -f "$T/dst/Sub/keep" ] && [ ! -e "$T/dst/old.partial" ] && [ -f "$T/dst/loose.mp3" ] || { echo "DIFF deletion"; ls -laR "$T/dst"; fail=1; }
[ "$fail" = 0 ] || echo "units compared: ${#units[@]}"
rm -rf "$T"; exit $fail
