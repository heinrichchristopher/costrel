#!/bin/bash
# Runs INSIDE the Unraid VM: English demo data for the README screenshots (docs/images/), in
# /mnt/diskN/<share> directly, one unit after the other on disk1, disk2, ... so that every array
# disk holds some (the share's allocator would put it all on one disk). ERASES the share's content
# first (the test data of testdata.sh). Random content; about 7.2 GB.
#   demodata.sh            the data      SHARE=media
#   demodata.sh later      one more film in a collection that is backed up (a pending change)
set -euo pipefail
SHARE=${SHARE:-media}
[ -d /mnt/user ] || { echo "array not started"; exit 1; }
mapfile -t DISKS < <(for d in /mnt/disk[0-9]*; do mountpoint -q "$d" && echo "$d"; done | sort -V)
[ "${#DISKS[@]}" -gt 0 ] || { echo "no array disk mounted"; exit 1; }
i=0
mk() {   # mk DISK RELPATH MB
  local f="$1/$SHARE/$2"; mkdir -p "$(dirname "$f")"
  head -c $(( $3 * 1024 * 1024 )) /dev/urandom > "$f"
}
next() { D=${DISKS[$(( i % ${#DISKS[@]} ))]}; i=$((i + 1)); }
film() {  # film COLLECTION TITLE MB (COLLECTION = TITLE: a film of its own); on disk $D
  mk "$D" "Movies/$1/$2/$2.mkv" "$3"
  printf '<movie><title>%s</title></movie>\n' "$2" > "$D/$SHARE/Movies/$1/$2/$2.nfo"
}
show() {  # show NAME SEASONS EPISODES MB
  local s e
  for ((s = 1; s <= $2; s++)); do for ((e = 1; e <= $3; e++)); do
    mk "$D" "TV/$1/Season $s/$1 - S$(printf %02d $s)E$(printf %02d $e).mkv" "$4"
  done; done
}
if [ "${1:-}" = later ]; then
  # through the user share, so that the watcher sees it (Unraid keeps it on the collection's disk)
  D=/mnt/user; film "Alien Collection" "Alien Romulus (2024)" 225
  echo "added: Movies/Alien Collection/Alien Romulus (2024)"; exit 0
fi
for d in "${DISKS[@]}"; do rm -rf "${d:?}/$SHARE"; mkdir -p "$d/$SHARE"; done
next; film "Alien Collection" "Alien (1979)" 350; film "Alien Collection" "Aliens (1986)" 400; film "Alien Collection" "Alien 3 (1992)" 325
next; film "Amélie (2001)" "Amélie (2001)" 225
next; film "Blade Runner (1982)" "Blade Runner (1982)" 375
next; film "Dune Collection" "Dune (2021)" 450
next; film "Inception (2010)" "Inception (2010)" 400
next; film "Interstellar (2014)" "Interstellar (2014)" 425
next; film "Ocean's Collection" "Ocean's Eleven (2001)" 250; film "Ocean's Collection" "Ocean's Twelve (2004)" 250
next; film "Spirited Away (2001)" "Spirited Away (2001)" 250
next; film "The Lord of the Rings Collection" "The Fellowship of the Ring (2001)" 300
      film "The Lord of the Rings Collection" "The Two Towers (2002)" 300
      film "The Lord of the Rings Collection" "The Return of the King (2003)" 300
next; show "Dark" 3 4 45
next; show "Fallout" 1 8 50
next; show "Severance" 2 5 45
next; show "The Expanse" 2 5 40
next; show "Slow Horses" 4 6 35
du -sh "/mnt/user/$SHARE"
