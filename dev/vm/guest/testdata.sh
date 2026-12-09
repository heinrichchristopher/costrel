#!/bin/bash
# Runs INSIDE the Unraid VM: test data in /mnt/user/<share> (default media) with the layout of
# the real server - Filme/<Filmreihe>/<Film>/<Film>.mkv and Serien/<Serie>/Season N/<Folge>.mkv -
# including names with special characters. Random content, so checksums differ per file.
#   SCALE=1 (MB multiplier, default 1 -> about 1.5 GB in total)   SHARE=media
# German typographic quotes in folder names are test data:
# shellcheck disable=SC1111
set -euo pipefail
SHARE=${SHARE:-media}; SCALE=${SCALE:-1}
R="/mnt/user/$SHARE"; [ -d /mnt/user ] || { echo "array not started"; exit 1; }
mkdir -p "$R"
# Level-1 folders on every disk: the union (mergerfs epmfs) then puts each new unit (level 2) on
# the disk with the most free space and keeps its contents there - like Unraid's split level 2.
for d in /mnt/disk[0-9]*; do mountpoint -q "$d" && mkdir -p "$d/$SHARE/Filme" "$d/$SHARE/Serien"; done
n=0
mk() {   # mk RELPATH MB
  local f="$R/$1"; mkdir -p "$(dirname "$f")"
  [ -f "$f" ] && return 0
  head -c $(( $2 * SCALE * 1024 * 1024 )) /dev/urandom > "$f"; n=$((n+1))
}
film() {  # film REIHE FILM MB
  mk "Filme/$1/$2/$2.mkv" "$3"; mk "Filme/$1/$2/$2.nfo" 0; echo "<movie><title>$2</title></movie>" > "$R/Filme/$1/$2/$2.nfo"
}
serie() { # serie NAME SEASONS EPISODES MB
  local s e
  for ((s=1; s<=$2; s++)); do for ((e=1; e<=$3; e++)); do
    mk "Serien/$1/Season $s/$1 - S$(printf %02d $s)E$(printf %02d $e).mkv" "$4"
  done; done
}
film "Alien Filmreihe" "Alien (1979)" 40
film "Alien Filmreihe" "Aliens (1986)" 45
film "Alien Filmreihe" "Alien³ (1992)" 35
film "Dune Filmreihe" "Dune (2021)" 60
film "Dune Filmreihe" "Dune Part Two (2024)" 65
film "Inception (2010)" "Inception (2010)" 50
film "[REC] Filmreihe" "[REC] (2007)" 20
film "[REC] Filmreihe" "[REC]² (2009)" 20
film "Die fabelhafte Welt der Amélie (2001)" "Die fabelhafte Welt der Amélie (2001)" 30
film "Schindlers Liste (1993)" "Schindlers Liste (1993)" 55
film "Ocean's Filmreihe" "Ocean's Eleven (2001)" 30
film "Ocean's Filmreihe" "Ocean's Twelve (2004)" 30
film "„Das Boot“ (1981)" "„Das Boot“ (1981)" 45
film "Wall·E (2008)" "Wall·E (2008)" 25
film "Fack ju Göhte Filmreihe" "Fack ju Göhte (2013)" 25
film "Fack ju Göhte Filmreihe" "Fack ju Göhte 2 (2015)" 25
film "Tom & Jerry (2021)" "Tom & Jerry (2021)" 15
film "50% Rabatt (2020)" "50% Rabatt (2020)" 10
film "It’s a Wonderful Life (1946)" "It’s a Wonderful Life (1946)" 20
film "\$9.99 (2008)" "\$9.99 (2008)" 10
film "-Dash am Anfang (2019)" "-Dash am Anfang (2019)" 5
film "Leerzeichen  doppelt (2018)" "Leerzeichen  doppelt (2018)" 5
serie "Fallout" 1 8 12
serie "Willkommen in Gravity Falls" 2 6 6
serie "Dark" 3 4 10
serie "Haus des Geldes – Teil ¡1!" 1 5 8
echo "lose Datei auf Ebene 1" > "$R/Filme/Liesmich – lose Datei.txt"
mk "Serien/Fallout/fallout-poster.jpg" 1
# One unit deliberately spread over two disks (as after a full disk): Costrel must report it.
first=$(for d in /mnt/disk[0-9]*; do [ -d "$d/$SHARE/Serien/Dark" ] && echo "$d"; done | head -1 || true)
other=$(for d in /mnt/disk[0-9]*; do [ "$d" != "$first" ] && mountpoint -q "$d" && echo "$d"; done | head -1 || true)
if [ -n "$first" ] && [ -n "$other" ] && [ ! -d "$other/$SHARE/Serien/Dark/Season 4" ]; then
  mkdir -p "$other/$SHARE/Serien/Dark/Season 4"
  head -c $(( 10 * SCALE * 1024 * 1024 )) /dev/urandom > "$other/$SHARE/Serien/Dark/Season 4/Dark - S04E01.mkv"; n=$((n+1))
fi
echo "$n files written; $(du -sh "$R" | cut -f1) in $R"
for d in /mnt/disk[0-9]*; do printf '%s: %s units\n' "${d##*/}" "$(find "$d/$SHARE" -mindepth 2 -maxdepth 2 -type d 2>/dev/null | wc -l)"; done
