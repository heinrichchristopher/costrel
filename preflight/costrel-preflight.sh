#!/bin/bash
# costrel-preflight.sh - checks the assumptions of the Costrel concept on a real Unraid box.
#
# Phase 0 of Costrel (docs/KONZEPT.md, "Ungeprüfte Annahmen"). Run as root on the Unraid server:
#
#   bash costrel-preflight.sh                     passive checks + inotify test on the share
#   bash costrel-preflight.sh --help              all options
#
# The script never writes to a cold disk and never changes the Unraid configuration. Writes:
#   - the report directory (default /tmp/costrel-preflight-<time>, RAM)
#   - a small hidden test folder /mnt/user/<share>/.costrel-preflight-<hex> (removed at the end),
#     plus one file written directly to the array disk that holds it (skip all with --no-write)
# With --hw it sends a disk you plug in to standby (hdparm -y) and, after asking, detaches it
# through sysfs. Disks that belong to the array, a pool or the flash drive are never touched.
#
# Output and prompts are German (dev tool for the owner); code and comments are English.
# German typographic quotes („…“) in messages are intended:
# shellcheck disable=SC1111
set -uo pipefail
export LC_ALL=C
VERSION=2026.12.01

# ------------------------------------------------------------------ options
SHARE=media
OUT=""
DO_WRITE=1; DO_DOCKER=0; DO_SMB=0; DO_MOVER=0; DO_SCAN=0; DO_WATCHCOST=0; DO_HW=0
SPIN_MIN=0; ASSUME_YES=0; WAKE=0
usage() {
  cat <<'EOF'
Costrel Preflight - prüft die Annahmen des Costrel-Konzepts auf der echten Unraid-Box.

Aufruf: bash costrel-preflight.sh [Optionen]

Ohne Optionen: passive Prüfungen (Version, Werkzeuge, Array-Zustand, Share, Pools,
Unassigned Devices, inotify-Limits, Spin-Status) und der inotify-Test auf dem Share.

  --share NAME       Quelle (Standard: media)
  --no-write         keinen Testordner anlegen (inotify-Test entfällt)
  --docker           inotify-Test zusätzlich mit einem Container (braucht ein lokales Image mit sh)
  --smb              inotify-Test zusätzlich mit einer SMB-Kopie (interaktiv)
  --mover            inotify-Test zusätzlich mit dem Mover (interaktiv, nur wenn der Share Cache nutzt)
  --scan             Einheiten pro Array-Disk zählen (nur Disks, die gerade laufen; mit --wake alle)
  --watch-cost       rekursive Watches auf /mnt/user/<share> setzen und messen, ob dabei Disks
                     anlaufen. Aussagekräftig nur, wenn die Disks vorher schlafen.
  --spin-watch MIN   Spin-Status MIN Minuten lang jede Minute mit hdparm -C vergleichen
  --hw               Hardware-Test mit einer Cold-Platte (USB-Dock / Hot-Swap-Schacht, interaktiv)
  --all              --docker --scan (alles Nicht-Interaktive)
  --wake             --scan darf schlafende Disks wecken
  --yes              Rückfragen außer beim Abmelden einer Platte mit „ja" beantworten
  --out DIR          Berichtsordner (Standard: /tmp/costrel-preflight-<Zeit>)
  --help             diese Hilfe

Ergebnis: <Berichtsordner>/report.txt, results.tsv, raw/…, gepackt als .tar.gz daneben.
EOF
}
while [ $# -gt 0 ]; do
  case "$1" in
    --share) SHARE="${2:-}"; shift ;;
    --no-write) DO_WRITE=0 ;;
    --docker) DO_DOCKER=1 ;;
    --smb) DO_SMB=1 ;;
    --mover) DO_MOVER=1 ;;
    --scan) DO_SCAN=1 ;;
    --watch-cost) DO_WATCHCOST=1 ;;
    --spin-watch) SPIN_MIN="${2:-}"; shift ;;
    --hw) DO_HW=1 ;;
    --all) DO_DOCKER=1; DO_SCAN=1 ;;
    --wake) WAKE=1 ;;
    --yes) ASSUME_YES=1 ;;
    --out) OUT="${2:-}"; shift ;;
    -h|--help) usage; exit 0 ;;
    *) echo "Unbekannte Option: $1 (--help zeigt alle)"; exit 2 ;;
  esac
  shift
done
[[ "$SHARE" =~ ^[A-Za-z0-9._-]+$ ]] || { echo "Ungültiger Share-Name: $SHARE"; exit 2; }
[[ "$SPIN_MIN" =~ ^[0-9]+$ ]] || { echo "--spin-watch braucht Minuten (Zahl)"; exit 2; }

# ------------------------------------------------------------------ paths (overridable for tests)
EMHTTP="${COSTREL_PF_EMHTTP:-/var/local/emhttp}"
TTY="${COSTREL_PF_TTY:-/dev/tty}"   # answers to the prompts; the VM tests feed a FIFO here
BOOTCFG="${COSTREL_PF_BOOTCFG:-/boot/config}"
MNT="${COSTREL_PF_MNT:-/mnt}"
SYSLOG="${COSTREL_PF_SYSLOG:-/var/log/syslog}"

# ------------------------------------------------------------------ helpers
# ini_get FILE KEY            value of KEY="value" in a flat ini (var.ini)
# ini_get FILE KEY SECTION    the same inside ["SECTION"] / [SECTION] (disks.ini, shares.ini)
ini_get() {
  local f="$1" k="$2" s="${3:-}"
  [ -r "$f" ] || return 0
  # files on the flash may have CRLF line endings (edited on Windows): strip the CR
  awk -v k="$k" -v s="$s" '
    { sub(/\r$/, "") }
    /^\[/ { sec=$0; gsub(/^\["?|"?\]$/, "", sec); next }
    (s == "" || sec == s) {
      i = index($0, "="); if (i == 0) next
      key = substr($0, 1, i - 1); gsub(/[ \t]/, "", key)
      if (key != k) next
      v = substr($0, i + 1); sub(/^[ \t]*"/, "", v); sub(/"[ \t]*$/, "", v)
      print v; exit
    }' "$f"
}
# disks_tsv FILE: one line per section of disks.ini:
#   section name device id status type fsType fsStatus spundown color rotational
# An empty value is printed as "-": "read" with IFS=tab would merge empty fields (tab is whitespace).
disks_tsv() {
  [ -r "$1" ] || return 0
  awk '
    { sub(/\r$/, "") }
    function f(k) { return (k in v && v[k] != "") ? v[k] : "-" }
    function flush() { if (sec != "") print sec "\t" f("name") "\t" f("device") "\t" f("id") "\t" f("status") "\t" f("type") "\t" f("fsType") "\t" f("fsStatus") "\t" f("spundown") "\t" f("color") "\t" f("rotational") }
    /^\[/ { flush(); sec=$0; gsub(/^\["?|"?\]$/, "", sec); split("", v); next }
    { i = index($0, "="); if (i == 0) next
      key = substr($0, 1, i - 1); gsub(/[ \t]/, "", key)
      val = substr($0, i + 1); sub(/^[ \t]*"/, "", val); sub(/"[ \t]*$/, "", val); v[key] = val }
    END { flush() }' "$1"
}

if [ "${COSTREL_PF_LIBONLY:-0}" = 1 ]; then return 0 2>/dev/null || exit 0; fi   # test/run.sh sources the helpers

[ "$(id -u)" = 0 ] || { echo "Bitte als root ausführen."; exit 1; }
[ -r /etc/unraid-version ] || echo "WARNUNG: /etc/unraid-version fehlt - ist das ein Unraid-Server?"

STAMP=$(date +%Y%m%d-%H%M%S)
OUT="${OUT:-/tmp/costrel-preflight-$STAMP}"
mkdir -p "$OUT/raw" || exit 1
RES="$OUT/results.tsv"; : > "$RES"
exec > >(tee -a "$OUT/report.txt") 2>&1
T0=$(date +%s)
SYSLOG_START=$(wc -l < "$SYSLOG" 2>/dev/null || echo 0)
BG_PIDS=()
TESTDIR=""
cleanup() {
  local p
  for p in "${BG_PIDS[@]}"; do kill "$p" 2>/dev/null; done
  if [ -n "$TESTDIR" ] && [ -d "$TESTDIR" ]; then rm -rf -- "$TESTDIR"; fi
}
trap cleanup EXIT
trap 'echo; echo "Abbruch."; exit 130' INT TERM

H()   { printf '\n=== %s\n' "$*"; }
say() { printf '  %s\n' "$*"; }
have() { command -v "$1" >/dev/null 2>&1; }
# res ID STATUS TEXT   STATUS: OK | ABWEICHUNG | WARN | INFO | OFFEN
res() { printf '%s\t%s\t%s\n' "$1" "$2" "$3" >> "$RES"; printf '  [%s] %s: %s\n' "$2" "$1" "$3"; }
ask() {   # ask "Frage" -> 0 for yes
  [ "$ASSUME_YES" = 1 ] && return 0
  local a; printf '%s' "  $1 [j/N] "; read -r a <"$TTY" || return 1
  [[ "$a" =~ ^[jJyY] ]]
}
ask_always() { local a; printf '%s' "  $1 [j/N] "; read -r a <"$TTY" || return 1; [[ "$a" =~ ^[jJyY] ]]; }
pause() { local a; printf '%s' "  $1 (Enter) "; read -r -t "${2:-600}" a <"$TTY"; return 0; }
raw() { local name="$1"; shift; { "$@"; } > "$OUT/raw/$name" 2>&1; }
hex() { od -An -N3 -tx1 /dev/urandom | tr -d ' \n'; }

echo "Costrel Preflight $VERSION  ·  $(date '+%d.%m.%Y %H:%M:%S')  ·  Share: $SHARE"
echo "Bericht: $OUT"

# ================================================================== 1. system
H "1. System"
UNRAID_VER=$(ini_get /etc/unraid-version version)
say "Unraid: ${UNRAID_VER:-?}   Kernel: $(uname -r)   Host: $(hostname)"
raw uname.txt uname -a
raw unraid-version.txt cat /etc/unraid-version
raw plugins.txt ls -l /var/log/plugins
raw lsblk.json lsblk -J -O
raw by-id.txt ls -l /dev/disk/by-id
raw findmnt.txt findmnt -l -o TARGET,SOURCE,FSTYPE,OPTIONS
raw sysctl-inotify.txt sysctl fs.inotify
case "$UNRAID_VER" in
  7.*) res SYS OK "Unraid $UNRAID_VER" ;;
  *)   res SYS WARN "Unraid ${UNRAID_VER:-unbekannt} - Costrel plant mit 7.2+" ;;
esac

# ================================================================== 2. tools
H "2. Werkzeuge"
missing=()
for t in rsync inotifywait perl php jq at flock hdparm smartctl mkfs.xfs xfs_admin xfs_db parted sgdisk \
         wipefs blkid lsblk findmnt udevadm setsid timeout gzip sha256sum logger; do
  if have "$t"; then printf '  %-12s %s\n' "$t" "$(command -v "$t")"; else printf '  %-12s FEHLT\n' "$t"; missing+=("$t"); fi
done
[ ${#missing[@]} -eq 0 ] && res TOOLS OK "alle Werkzeuge vorhanden" || res TOOLS WARN "fehlt: ${missing[*]}"
if have rsync; then
  rv=$(rsync --version 2>/dev/null | head -1); say "$rv"
  rsync --version > "$OUT/raw/rsync-version.txt" 2>&1
  caps=$(rsync --version 2>/dev/null | tr ',' '\n' | sed 's/^ *//' | grep -E '^(ACLs|xattrs|no ACLs|no xattrs)$' | tr '\n' ' ')
  say "rsync-Fähigkeiten: $caps"
fi
INW_COOKIE=0
if have inotifywait; then
  iv=$(inotifywait --help 2>&1 | head -1); say "inotifywait: $iv"
  inotifywait --help > "$OUT/raw/inotifywait-help.txt" 2>&1
  # Does --format know the cookie (%c)? Costrel pairs MOVED_FROM/MOVED_TO by cookie. The help text
  # of inotify-tools 4.26 does not mention %c although it works, so try it on a scratch dir in RAM.
  pd=$(mktemp -d); : > "$pd/a"
  inotifywait -q -t 3 -e moved_from --format '%e|%c' "$pd" > "$pd.out" 2>/dev/null & ip=$!
  sleep 0.5; mv "$pd/a" "$pd/b"; wait $ip 2>/dev/null
  grep -qiE '^MOVED_FROM\|0*[1-9a-f][0-9a-f]*$' "$pd.out" && INW_COOKIE=1
  rm -rf "$pd" "$pd.out"
  res A9 OK "inotifywait vorhanden ($iv), Cookie im --format: $([ $INW_COOKIE = 1 ] && echo ja || echo nein)"
else
  res A9 ABWEICHUNG "inotifywait fehlt - das Plugin muss inotify-tools mitbringen"
fi
if pgrep -x atd >/dev/null 2>&1; then say "atd läuft"; else res TOOLS WARN "atd läuft nicht (Costrel übergibt den Lauf per at)"; fi
for k in max_user_watches max_user_instances max_queued_events; do
  say "fs.inotify.$k = $(cat /proc/sys/fs/inotify/$k 2>/dev/null)"
done

# ================================================================== 3. array health (A5)
H "3. Array-Zustand (var.ini / disks.ini)"
VAR="$EMHTTP/var.ini"; DISKS="$EMHTTP/disks.ini"
cp -a "$VAR" "$DISKS" "$EMHTTP/shares.ini" "$EMHTTP/devs.ini" "$OUT/raw/" 2>/dev/null
for k in mdState mdNumDisks mdNumDisabled mdNumInvalid mdNumMissing mdNumNew mdNumErased mdResync mdResyncAction \
         sbSynced sbClean fsState fsNumMounted fsNumUnmountable shareCount; do
  printf '  %-18s %s\n' "$k" "$(ini_get "$VAR" "$k")"
done
echo
printf '  %-10s %-6s %-30s %-14s %-8s %-6s %-10s %-4s %-12s\n' Slot Device Id Status Typ FS fsStatus Spin Farbe
DISKS_TSV="$OUT/raw/disks.tsv"; disks_tsv "$DISKS" > "$DISKS_TSV"
while IFS=$'\t' read -r sec name dev id status type fst fss spd color rot; do
  printf '  %-10s %-6s %-30.30s %-14s %-8s %-6s %-10s %-4s %-12s\n' "$sec" "$dev" "$id" "$status" "$type" "$fst" "$fss" "$spd" "$color"
done < "$DISKS_TSV"
if [ -s "$DISKS_TSV" ] && [ -n "$(ini_get "$VAR" mdState)" ]; then
  bad=$(awk -F'\t' '$6=="Data" && $5!="DISK_OK"' "$DISKS_TSV" | cut -f1 | tr '\n' ' ')
  ndata=$(awk -F'\t' '$6=="Data" && $3!="-"' "$DISKS_TSV" | wc -l)
  if [ "$ndata" = 0 ]; then
    res A5 INFO "var.ini/disks.ini lesbar, aber keine Data-Disk zugewiesen"
  elif [ -z "$bad" ]; then
    res A5 OK "var.ini/disks.ini lesbar, alle Data-Disks DISK_OK. Fehlerfall (fehlend/ersetzt) erst beim echten Tausch sichtbar"
  else
    res A5 WARN "Data-Disks nicht DISK_OK: $bad"
  fi
else
  res A5 ABWEICHUNG "var.ini oder disks.ini nicht lesbar"
fi
[ "$(ini_get "$VAR" mdState)" = STARTED ] || res ARRAY WARN "Array nicht gestartet (mdState=$(ini_get "$VAR" mdState)) - mehrere Tests entfallen"

# protected block devices: everything Unraid knows (array, pools, flash) + whatever is mounted or in a zpool
protected_disks() {
  {
    cut -f3 "$DISKS_TSV"
    findmnt -rn -o SOURCE 2>/dev/null | sed -n 's#^/dev/##p' | while read -r s; do
      lsblk -no PKNAME "/dev/$s" 2>/dev/null; echo "$s"; done
    have zpool && zpool status -LP 2>/dev/null | awk '$1 ~ /^\/dev\// {print $1}' | sed 's#^/dev/##' | while read -r s; do
      lsblk -no PKNAME "/dev/$s" 2>/dev/null; echo "$s"; done
    b=$(findmnt -n -o SOURCE /boot 2>/dev/null); [ -n "$b" ] && lsblk -no PKNAME "$b" 2>/dev/null
  } | sed 's/[0-9]*$//; s/p$//' | grep -E '^(sd[a-z]+|nvme[0-9]+n[0-9]+|vd[a-z]+)$' | sort -u
}
protected_disks > "$OUT/raw/protected.txt"
say "Geschützte Geräte: $(tr '\n' ' ' < "$OUT/raw/protected.txt")"

# ================================================================== 4. share (A7)
H "4. Share $SHARE"
SCFG="$BOOTCFG/shares/$SHARE.cfg"
if [ -r "$SCFG" ]; then
  cp -a "$SCFG" "$OUT/raw/"
  for k in shareSplitLevel shareAllocator shareInclude shareExclude shareUseCache shareCachePool shareCachePool2 \
           shareFloor shareExport shareExportNFS shareCOW; do
    printf '  %-16s %s\n' "$k" "$(ini_get "$SCFG" "$k")"
  done
  SPLIT=$(ini_get "$SCFG" shareSplitLevel)
  case "$SPLIT" in
    '') res A7 WARN "shareSplitLevel leer = „beliebig teilen“ - Costrel kann daraus keine Tiefe vorschlagen" ;;
    *[!0-9]*) res A7 WARN "shareSplitLevel=„$SPLIT“ ist keine Zahl" ;;
    0) res A7 INFO "shareSplitLevel=0 (manuell, nicht automatisch teilen)" ;;
    *) res A7 OK "shareSplitLevel=$SPLIT lesbar (Konzept: Tiefe 2)" ;;
  esac
else
  res A7 ABWEICHUNG "$SCFG fehlt"
fi
USECACHE=$(ini_get "$SCFG" shareUseCache)
UFS=$(findmnt -n -o FSTYPE --target "$MNT/user/$SHARE" 2>/dev/null)
say "/mnt/user/$SHARE: Dateisystem ${UFS:-?} (fuse.shfs = User-Share über FUSE)"
if [ "$UFS" = fuse.mergerfs ]; then res A8 INFO "/mnt/user ist mergerfs - simuliertes Array der Costrel-Test-VM, nicht Unraids shfs"
elif [ -d "$MNT/user/$SHARE" ] && [ "$UFS" != fuse.shfs ]; then res A8 WARN "/mnt/user/$SHARE ist kein fuse.shfs (${UFS:-?}) - exklusiver Share? inotify-Annahmen anders"; fi
onDisks=()
for d in "$MNT"/disk[0-9]*; do [ -d "$d/$SHARE" ] && onDisks+=("${d##*/}"); done
say "liegt auf: ${onDisks[*]:-(keiner Array-Disk)}"
# name collision for the planned share "costrel"
if [ -e "$BOOTCFG/shares/costrel.cfg" ] || compgen -G "$MNT/disk[0-9]*/costrel" >/dev/null || [ -e "$MNT/user/costrel" ]; then
  res A6 WARN "ein Share/Ordner „costrel“ existiert schon"
else
  res A6 OFFEN "Name „costrel“ frei; Anlegen ohne Export + Schreiben auf /mnt/diskN/costrel wird beim ersten Plugin-Test geprüft"
fi
cp -a "$BOOTCFG/share.cfg" "$OUT/raw/share-global.cfg" 2>/dev/null

# ================================================================== 5. pools
H "5. Pools"
ls "$BOOTCFG/pools/" > "$OUT/raw/pools.txt" 2>&1
for p in "$BOOTCFG"/pools/*.cfg; do
  [ -e "$p" ] || continue
  n=$(basename "$p" .cfg)
  src=$(findmnt -n -o SOURCE,FSTYPE "$MNT/$n" 2>/dev/null)
  enc=""
  if [ -n "$src" ]; then
    fst=$(lsblk -s -no FSTYPE "$(findmnt -n -o SOURCE "$MNT/$n" | head -1)" 2>/dev/null || true)
    [[ "$fst" == *crypto_LUKS* ]] && enc=" (LUKS)"
  fi
  if [[ "$src" == *zfs* ]] && have zfs && [ "$(zfs get -H -o value keystatus "$n" 2>/dev/null)" = available ]; then enc="$enc (ZFS-Verschlüsselung)"; fi
  say "$n: ${src:-nicht eingehängt}$enc"
done
have zpool && raw zpool-status.txt zpool status -LP

# ================================================================== 6. unassigned devices (A3, passive part)
H "6. Unassigned Devices"
if [ -e /var/log/plugins/unassigned.devices.plg ]; then
  UDCFG="$BOOTCFG/plugins/unassigned.devices/unassigned.devices.cfg"
  say "installiert: $(readlink -f /var/log/plugins/unassigned.devices.plg)"
  if [ -r "$UDCFG" ]; then
    cp -a "$UDCFG" "$OUT/raw/"
    awk '/^\[/{s=$0} s=="[Config]"' "$UDCFG" | sed 's/^/  /'
    grep -c '^\[' "$UDCFG" | xargs -I{} echo "  {} Abschnitte (Geräte + Config) in unassigned.devices.cfg"
  fi
  res A3 OFFEN "UD installiert - Auto-Mount einer Cold-Platte zeigt --hw"
else
  res A3 INFO "Unassigned Devices nicht installiert - kein Auto-Mount-Risiko"
fi

# ================================================================== 7. spin status (A11)
H "7. Spin-Status: disks.ini gegen hdparm -C"
say "disks.ini zuletzt geändert vor $(( $(date +%s) - $(stat -c %Y "$DISKS" 2>/dev/null || date +%s) )) s"
spin_compare() {   # prints mismatches count
  local mism=0 sec name dev id status type fst fss spd color rot hp
  while IFS=$'\t' read -r sec name dev id status type fst fss spd color rot; do
    [ "$dev" != - ] && [ -b "/dev/$dev" ] || continue
    [ "$rot" = 0 ] || [ "$type" = Flash ] && continue
    case "$dev" in nvme*) continue ;; esac
    hp=$(hdparm -C "/dev/$dev" 2>/dev/null | awk -F': *' '/drive state/ {print $2}')
    local want=active; [[ "$hp" == *standby* || "$hp" == *sleep* ]] && want=standby
    local got=active; [ "$spd" = 1 ] && got=standby
    printf '  %-10s %-5s disks.ini=%-8s hdparm=%s\n' "$sec" "$dev" "$got" "${hp:-?}"
    [ -n "$hp" ] && [ "$want" != "$got" ] && mism=$((mism+1))
  done < <(disks_tsv "$DISKS")
  return $mism
}
if have hdparm; then
  spin_compare; m=$?
  [ $m = 0 ] && res A11 OK "disks.ini stimmt mit hdparm -C überein (Momentaufnahme)" || res A11 WARN "$m Abweichung(en) zwischen disks.ini und hdparm -C"
  if [ "$SPIN_MIN" -gt 0 ]; then
    say "Beobachte $SPIN_MIN Minute(n) …"; tot=0
    for ((i=1; i<=SPIN_MIN; i++)); do sleep 60; echo "  -- Minute $i"; spin_compare; tot=$((tot+$?)); done
    [ $tot = 0 ] && res A11 OK "über $SPIN_MIN min keine Abweichung" || res A11 WARN "$tot Abweichung(en) über $SPIN_MIN min - Verzögerung von disks.ini prüfen (raw/report)"
  fi
else
  res A11 OFFEN "hdparm fehlt"
fi

# ================================================================== 8. inotify on the user share (A8, A12)
H "8. inotify auf /mnt/user/$SHARE"
EV="$OUT/raw/inotify-events.txt"
ev_has() { grep -E -- "$1" "$EV" >/dev/null 2>&1; }
ev_wait() {   # ev_wait REGEX SECONDS
  local i; for ((i=0; i<${2:-5}*10; i++)); do ev_has "$1" && return 0; sleep 0.1; done; return 1
}
if [ "$DO_WRITE" = 0 ]; then
  res A8 OFFEN "--no-write: inotify-Test übersprungen"
elif ! have inotifywait; then
  res A8 OFFEN "inotifywait fehlt"
elif [ "$(ini_get "$VAR" mdState)" != STARTED ] || [ ! -d "$MNT/user/$SHARE" ]; then
  res A8 OFFEN "Array nicht gestartet oder /mnt/user/$SHARE fehlt"
else
  NAME=".costrel-preflight-$(hex)"
  TESTDIR="$MNT/user/$SHARE/$NAME"
  mkdir -- "$TESTDIR" || { res A8 ABWEICHUNG "kann $TESTDIR nicht anlegen"; TESTDIR=""; }
fi
if [ -n "$TESTDIR" ]; then
  say "Testordner: $TESTDIR"
  FMT='%T|%e|%w|%f'; [ "$INW_COOKIE" = 1 ] && FMT='%T|%e|%w|%f|%c'
  : > "$EV"
  inotifywait -m -r --timefmt '%H:%M:%S' --format "$FMT" \
    -e close_write -e moved_to -e moved_from -e create -e delete -e modify -e attrib "$TESTDIR" \
    > "$EV" 2> "$OUT/raw/inotifywait-stderr.txt" &
  BG_PIDS+=($!)
  for _ in $(seq 1 100); do grep -q 'Watches established' "$OUT/raw/inotifywait-stderr.txt" 2>/dev/null && break; sleep 0.1; done
  # 1) mkdir through the user share
  mkdir "$TESTDIR/sub"
  ev_wait "CREATE,ISDIR\|$TESTDIR/\|sub" 5 && res A8.mkdir OK "Ordner anlegen meldet CREATE,ISDIR" || res A8.mkdir ABWEICHUNG "kein CREATE,ISDIR für einen neuen Ordner"
  sleep 0.5   # inotifywait adds the watch on sub asynchronously
  # 2) write a file through the user share
  dd if=/dev/urandom of="$TESTDIR/sub/a.bin" bs=1M count=4 status=none
  if ev_wait "CLOSE_WRITE.*\|$TESTDIR/sub/\|a.bin" 5; then
    sz=$(stat -c %s "$TESTDIR/sub/a.bin")
    res A8.write OK "Schreiben über den User-Share meldet CLOSE_WRITE (Größe per stat: $sz)"
  else
    res A8.write ABWEICHUNG "kein CLOSE_WRITE für eine über /mnt/user geschriebene Datei"
  fi
  # 3) rename a file
  mv "$TESTDIR/sub/a.bin" "$TESTDIR/sub/b.bin"
  if ev_wait "MOVED_TO\|$TESTDIR/sub/\|b.bin" 5 && ev_has "MOVED_FROM\|$TESTDIR/sub/\|a.bin"; then
    pair=$(grep -nE 'MOVED_(FROM|TO)' "$EV" | head -2 | cut -d: -f1 | tr '\n' ' ')
    if [ "$INW_COOKIE" = 1 ]; then
      c1=$(grep 'MOVED_FROM' "$EV" | head -1 | awk -F'|' '{print $5}'); c2=$(grep 'MOVED_TO' "$EV" | head -1 | awk -F'|' '{print $5}')
      [ -n "$c1" ] && [ "$c1" = "$c2" ] && res A12 OK "Umbenennen: MOVED_FROM/MOVED_TO mit gleichem Cookie ($c1)" \
                                       || res A12 ABWEICHUNG "Umbenennen: Cookies verschieden oder leer ($c1/$c2)"
    else
      res A12 OK "Umbenennen: MOVED_FROM + MOVED_TO direkt hintereinander (Zeilen $pair); Cookie zeigt inotifywait hier nicht"
    fi
  else
    res A12 ABWEICHUNG "Umbenennen liefert kein MOVED_FROM/MOVED_TO-Paar"
  fi
  # 4) rename a directory, then write inside it: does inotifywait report the new path?
  mv "$TESTDIR/sub" "$TESTDIR/sub2"; sleep 0.5
  echo x > "$TESTDIR/sub2/c.txt"
  if ev_wait "CLOSE_WRITE.*\|$TESTDIR/sub2/\|c.txt" 3; then res A12.dirmove OK "nach Ordner-Umbenennung stimmt der Pfad (sub2/)"
  elif ev_has "CLOSE_WRITE.*\|c.txt"; then res A12.dirmove WARN "nach Ordner-Umbenennung meldet inotifywait den ALTEN Pfad - costrel-watch muss Umbenennungen selbst nachführen"
  else res A12.dirmove ABWEICHUNG "nach Ordner-Umbenennung kein Ereignis mehr"; fi
  # 5) delete
  rm "$TESTDIR/sub2/b.bin"
  ev_wait "DELETE\|$TESTDIR/sub2/\|b.bin" 3 && res A8.delete OK "Löschen meldet DELETE" || res A8.delete ABWEICHUNG "kein DELETE beim Löschen"
  # 6) write directly to the array disk (or pool) that holds the test folder
  holder=""
  for d in "$MNT"/disk[0-9]* "$MNT"/*; do
    case "$d" in "$MNT/user"|"$MNT/user0"|"$MNT/disks"|"$MNT/remotes"|"$MNT/addons"|"$MNT/rootshare") continue ;; esac
    [ -d "$d/$SHARE/$NAME" ] && { holder="$d"; break; }
  done
  if [ -n "$holder" ]; then
    say "Testordner liegt auf $holder"
    echo direct > "$holder/$SHARE/$NAME/direct.txt"
    if ev_wait "direct.txt" 3; then res A8.direct INFO "direkt auf $holder geschrieben: inotify auf /mnt/user meldet es DOCH"
    else res A8.direct OK "direkt auf $holder geschrieben: kein Ereignis auf /mnt/user (wie erwartet, Vollinventur nötig)"; fi
  else
    res A8.direct OFFEN "Testordner auf keiner Disk/keinem Pool gefunden"
  fi
  # 7) container
  if [ "$DO_DOCKER" = 1 ]; then
    img=""
    if have docker && docker info >/dev/null 2>&1; then
      # alpine/busybox first, otherwise any local image that has a shell (nothing is pulled)
      while read -r cand; do
        [ -n "$cand" ] && [ "$cand" != "<none>:<none>" ] || continue
        if timeout 60 docker run --rm --entrypoint sh "$cand" -c 'exit 0' >/dev/null 2>&1; then img=$cand; break; fi
      done < <(docker image ls --format '{{.Repository}}:{{.Tag}}' 2>/dev/null | awk '/(^|\/)(alpine|busybox):/ {print; next} {rest[++n]=$0} END {for (i=1; i<=n; i++) print rest[i]}')
    fi
    if [ -n "$img" ]; then
      echo "  Container-Image: $img"
      docker run --rm --entrypoint sh -v "$MNT/user/$SHARE:/m" "$img" -c "echo c > '/m/$NAME/docker.txt'" >/dev/null 2>&1
      ev_wait "CLOSE_WRITE.*docker.txt" 5 && res A8.docker OK "Container ($img, /mnt/user/$SHARE gemappt): CLOSE_WRITE gemeldet" \
                                         || res A8.docker ABWEICHUNG "Container ($img): kein Ereignis"
    else
      res A8.docker OFFEN "kein Docker oder kein lokales Image mit sh"
    fi
  fi
  # 8) SMB (interactive)
  if [ "$DO_SMB" = 1 ]; then
    say "Kopiere jetzt per SMB eine kleine Datei in den Ordner"
    say "  \\\\$(hostname)\\$SHARE\\$NAME\\     (versteckter Ordner: Pfad direkt eintippen)"
    say "Ich warte bis zu 5 Minuten …"
    before=$(grep -c . "$EV")
    smb_seen() { [ "$(tail -n +$((before+1)) "$EV" | grep -c CLOSE_WRITE)" -gt 0 ]; }
    for _ in $(seq 1 300); do smb_seen && break; sleep 1; done
    if smb_seen; then res A8.smb OK "SMB-Kopie meldet CLOSE_WRITE"
    else res A8.smb ABWEICHUNG "keine SMB-Kopie gesehen (oder nicht kopiert)"; fi
  fi
  # 9) mover (interactive)
  if [ "$DO_MOVER" = 1 ]; then
    if [ "$USECACHE" = yes ] || [ "$USECACHE" = prefer ]; then
      dd if=/dev/urandom of="$TESTDIR/mover.bin" bs=1M count=2 status=none
      where=""
      for f in "$MNT"/*/"$SHARE/$NAME/mover.bin"; do
        case "$f" in "$MNT/user/"*|"$MNT/user0/"*) continue ;; esac
        [ -e "$f" ] && { where="$f"; break; }
      done
      say "mover.bin liegt auf: ${where:-?}"
      before=$(grep -c . "$EV")
      say "Starte jetzt den Mover (Main → Move). Ich warte bis die Datei auf einer Array-Disk liegt (max. 30 min)."
      moved=""
      for _ in $(seq 1 360); do
        moved=$(ls -d "$MNT"/disk[0-9]*/"$SHARE/$NAME/mover.bin" 2>/dev/null | head -1); [ -n "$moved" ] && break; sleep 5
      done
      if [ -n "$moved" ]; then
        sleep 5; n=$(tail -n +$((before+1)) "$EV" | grep -c 'mover.bin')
        res A8.mover INFO "Mover hat nach $moved verschoben; Ereignisse dabei: $n (siehe raw/inotify-events.txt)"
      else
        res A8.mover OFFEN "Datei nicht verschoben (Mover nicht gelaufen?)"
      fi
    else
      res A8.mover OFFEN "Share nutzt keinen Cache (shareUseCache=$USECACHE)"
    fi
  fi
  sleep 1
  rm -rf -- "$TESTDIR"; TESTDIR=""
  sleep 1
  kill "${BG_PIDS[-1]}" 2>/dev/null
  say "Ereignisse: $(grep -c . "$EV") (raw/inotify-events.txt)"
fi

# ================================================================== 9. scan: units per disk (A4 info)
spinning() {   # spinning DISKNAME -> 0 if disks.ini says it spins
  local s; s=$(awk -F'\t' -v n="$1" '$1==n {print $9}' "$DISKS_TSV"); [ "$s" != 1 ]
}
if [ "$DO_SCAN" = 1 ]; then
  H "9. Einheiten pro Disk (Tiefe ${SPLIT:-2})"
  depth="${SPLIT:-2}"; [[ "$depth" =~ ^[1-9]$ ]] || depth=2
  U="$OUT/raw/units.tsv"; : > "$U"
  for d in "$MNT"/disk[0-9]*; do
    n="${d##*/}"; [ -d "$d" ] || continue
    if ! spinning "$n" && [ "$WAKE" = 0 ]; then say "$n schläft - übersprungen (--wake erzwingt)"; continue; fi
    [ -d "$d/$SHARE" ] || continue
    c=0
    while IFS= read -r -d '' u; do printf '%s\t%s\n' "$n" "${u#"$d/$SHARE/"}" >> "$U"; c=$((c+1)); done \
      < <(find "$d/$SHARE" -mindepth "$depth" -maxdepth "$depth" -type d -print0 2>/dev/null)
    say "$n: $c Einheiten"
  done
  multi=$(cut -f2 "$U" | sort | uniq -d | wc -l)
  if [ "$multi" = 0 ]; then res SCAN OK "jede Einheit liegt auf genau einer Disk (gescannte Disks)"
  else res SCAN INFO "$multi Einheit(en) liegen auf mehreren Disks (raw/units-multi.txt)"; cut -f2 "$U" | sort | uniq -d > "$OUT/raw/units-multi.txt"; fi
fi

# ================================================================== 10. watch cost (A4, A10)
if [ "$DO_WATCHCOST" = 1 ]; then
  H "10. Kosten der rekursiven Watches"
  if have inotifywait; then
    # asked from the drive itself (hdparm -C does not wake it), data disks with a device only;
    # taken right after inotifywait, before anything else walks the share
    snap() {
      local slot dev st
      while IFS=$'\t' read -r slot dev; do
        st=$(hdparm -C "/dev/$dev" 2>/dev/null | awk -F: '/drive state/ {gsub(/ /, "", $2); print $2}')
        printf '%s=%s ' "$slot" "$([ "$st" = standby ] && echo schläft || echo läuft)"
      done < <(awk -F'\t' '$6=="Data" && $3!="-" {print $1 "\t" $3}' <(disks_tsv "$DISKS"))
    }
    before=$(snap); say "vorher: $before"
    t1=$(date +%s.%N)
    timeout 1800 inotifywait -r -e create --timeout 1 "$MNT/user/$SHARE" > /dev/null 2> "$OUT/raw/watchcost-stderr.txt"
    t2=$(date +%s.%N)
    after=$(snap); say "nachher: $after"
    dirs=$(find "$MNT/user/$SHARE" -type d 2>/dev/null | wc -l)
    say "Dauer: $(awk -v a="$t1" -v b="$t2" 'BEGIN{printf "%.1f", b-a}') s   Ordner: $dirs   max_user_watches: $(cat /proc/sys/fs/inotify/max_user_watches)"
    woke=$(diff <(tr ' ' '\n' <<<"$before") <(tr ' ' '\n' <<<"$after") | grep -c '^> .*=läuft')
    if ! grep -q 'schläft' <<<"$before"; then res A10 OFFEN "alle Disks liefen schon - Test wiederholen, wenn sie schlafen"
    elif [ "$woke" = 0 ]; then res A10 OK "Watches gesetzt ($dirs Ordner), keine Disk aufgewacht"
    else res A10 ABWEICHUNG "$woke Disk(s) beim Setzen der Watches aufgewacht"; fi
    res A4 INFO "$dirs Ordner im Share; Watch-Limit muss ≥ $dirs sein"
  else
    res A10 OFFEN "inotifywait fehlt"
  fi
fi

# ================================================================== 11. cold disk hardware test (A1, A2, A3, A13)
hw_round() {
  local port="$1" mon
  mon="$OUT/raw/udev-$port-$(date +%H%M%S).txt"
  local before after new="" i
  before=$(lsblk -dn -o NAME | sort)
  udevadm monitor --udev --property --subsystem-match=block > "$mon" 2>&1 &
  local mpid=$!; BG_PIDS+=("$mpid")
  say "Stecke die Cold-Platte jetzt ein ($port). Ich warte bis zu 3 Minuten auf ein neues Gerät …"
  for i in $(seq 1 180); do
    after=$(lsblk -dn -o NAME | sort)
    new=$(comm -13 <(echo "$before") <(echo "$after") | grep -E '^sd[a-z]+$' | head -1)
    [ -n "$new" ] && break; sleep 1
  done
  if [ -z "$new" ]; then res "A1.$port" ABWEICHUNG "kein neues Gerät erschienen"; kill "$mpid" 2>/dev/null; return; fi
  if grep -qx "$new" "$OUT/raw/protected.txt"; then res "A1.$port" ABWEICHUNG "/dev/$new ist geschützt - Abbruch"; kill "$mpid"; return; fi
  sleep 3
  local adds; adds=$(grep -c '^UDEV.*add' "$mon")
  local serial; serial=$(udevadm info --query=property --name="/dev/$new" | sed -n 's/^ID_SERIAL=//p')
  local short; short=$(udevadm info --query=property --name="/dev/$new" | sed -n 's/^ID_SERIAL_SHORT=//p')
  local bus; bus=$(udevadm info --query=property --name="/dev/$new" | sed -n 's/^ID_BUS=//p')
  [ "$adds" -gt 0 ] && res "A1.$port" OK "Einstecken: udev add für /dev/$new, ID_SERIAL=$serial (Bus $bus)" \
                    || res "A1.$port" ABWEICHUNG "/dev/$new erschien ohne udev-add-Ereignis"
  say "ID_SERIAL_SHORT=$short"
  udevadm info --query=property --name="/dev/$new" > "$OUT/raw/udev-info-$port-$new.txt"
  for p in /dev/"$new"[0-9]*; do [ -b "$p" ] && udevadm info --query=property --name="$p" >> "$OUT/raw/udev-info-$port-$new.txt"; done
  lsblk -o NAME,SIZE,TYPE,FSTYPE,LABEL,UUID,PARTTYPENAME "/dev/$new" | sed 's/^/  /'
  blkid -p "/dev/$new"* > "$OUT/raw/blkid-$port-$new.txt" 2>&1
  # A3: did anything mount it?
  say "Warte 20 s, ob etwas die Platte einhängt …"; sleep 20
  local mnts; mnts=$(lsblk -nr -o MOUNTPOINT "/dev/$new" | grep -v '^$' | tr '\n' ' ')
  [ -z "$mnts" ] && res "A3.$port" OK "nicht automatisch eingehängt" || res "A3.$port" ABWEICHUNG "automatisch eingehängt: $mnts"
  # A13: SMART
  local smart="" dt
  for dt in auto sat scsi; do
    # smartctl's exit status is a bit mask (error log entries etc.), so judge by the output
    smartctl -d "$dt" -i -H -A "/dev/$new" > "$OUT/raw/smart-$port-$dt.txt" 2>&1
    if grep -q -E 'SMART overall-health|SMART Health Status' "$OUT/raw/smart-$port-$dt.txt"; then
      smart="$dt"; break
    fi
  done
  if [ -n "$smart" ]; then
    local attrs; attrs=$(grep -E '^ *(5|9|187|188|197|198|199) ' "$OUT/raw/smart-$port-$smart.txt" | awk '{print $2"="$10}' | tr '\n' ' ')
    res "A13.$port" OK "SMART mit -d $smart: $attrs"
  else
    res "A13.$port" ABWEICHUNG "SMART weder mit auto, sat noch scsi lesbar"
  fi
  # standby
  if [ -n "$mnts" ]; then res "A2.$port" OFFEN "eingehängt - kein Spin-down/Abmelden"; kill "$mpid"; return; fi
  if hdparm -y "/dev/$new" > "$OUT/raw/hdparm-y-$port.txt" 2>&1; then
    sleep 3; local st; st=$(hdparm -C "/dev/$new" 2>/dev/null | awk -F': *' '/drive state/ {print $2}')
    res "SPIN.$port" INFO "hdparm -y ok, danach hdparm -C: ${st:-?}"
  else
    res "SPIN.$port" WARN "hdparm -y fehlgeschlagen: $(tail -1 "$OUT/raw/hdparm-y-$port.txt")"
  fi
  # A2: detach through sysfs - always asked, never assumed
  if [ -n "$(ls -A "/sys/block/$new/holders" 2>/dev/null)" ]; then res "A2.$port" OFFEN "Platte hat Holder - kein Abmelden"; kill "$mpid"; return; fi
  if ask_always "Platte /dev/$new ($serial) jetzt per sysfs abmelden?"; then
    local ln; ln=$(wc -l < "$SYSLOG" 2>/dev/null || echo 0)
    sync; echo 1 > "/sys/block/$new/device/delete"
    sleep 5
    if [ -e "/sys/block/$new" ]; then res "A2.$port" ABWEICHUNG "/dev/$new nach delete noch vorhanden"
    else
      local rem; rem=$(grep -c '^UDEV.*remove' "$mon")
      local logs; logs=$(tail -n +$((ln+1)) "$SYSLOG" 2>/dev/null | grep -v -E 'kernel: .*(sd |Synchronizing SCSI cache|Stopping disk)|sshd|elogind' | tail -20)
      printf '%s\n' "$logs" > "$OUT/raw/syslog-after-delete-$port.txt"
      res "A2.$port" OK "abgemeldet, $rem udev-remove-Ereignisse; Syslog danach: raw/syslog-after-delete-$port.txt"
      [ -n "$logs" ] && { say "Syslog nach dem Abmelden (ohne Kernel-Routine):"; printf '%s\n' "$logs" | sed 's/^/    /'; }
    fi
    pause "Jetzt die Platte herausziehen, dann Enter" 300
    sleep 3
    if ask_always "Platte erneut einstecken, um die Wiedererkennung zu prüfen?"; then
      before=$(lsblk -dn -o NAME | sort); new=""
      say "Einstecken … (max. 3 Minuten)"
      for i in $(seq 1 180); do
        after=$(lsblk -dn -o NAME | sort); new=$(comm -13 <(echo "$before") <(echo "$after") | grep -E '^sd[a-z]+$' | head -1)
        [ -n "$new" ] && break; sleep 1
      done
      [ -n "$new" ] && res "A1.$port.re" OK "nach Abmelden + Ziehen wieder erkannt als /dev/$new" || res "A1.$port.re" ABWEICHUNG "nach erneutem Einstecken kein Gerät"
      say "Die Platte bleibt angemeldet; sie ist nicht eingehängt und kann gezogen werden, wenn sie still ist."
    fi
  else
    res "A2.$port" OFFEN "Abmelden nicht bestätigt"
  fi
  sleep 1; kill "$mpid" 2>/dev/null
}
if [ "$DO_HW" = 1 ]; then
  H "11. Hardware-Test Cold-Platte"
  say "Es wird nichts auf die Platte geschrieben. Geschützt: $(tr '\n' ' ' < "$OUT/raw/protected.txt")"
  while true; do
    printf '%s' "  Anschluss: [u]sb-Dock, [b]ay (Hot-Swap), [f]ertig? "; read -r a <"$TTY" || break
    case "$a" in u|U) hw_round usb ;; b|B) hw_round bay ;; *) break ;; esac
  done
fi

# ================================================================== summary
H "Zusammenfassung"
printf '  %-14s %-11s %s\n' Annahme Status Ergebnis
sort -t$'\t' -k1,1V "$RES" | while IFS=$'\t' read -r id st txt; do printf '  %-14s %-11s %s\n' "$id" "$st" "$txt"; done
echo
say "Nicht geprüft: A6 Share „costrel“ anlegen (erster Plugin-Test), A5 Fehlerfall (Disk-Tausch)."
[ "$DO_HW" = 1 ] || say "Hardware (A1, A2, A3, A13) fehlt noch: erneut mit --hw ausführen."
[ "$DO_WATCHCOST" = 1 ] || say "A4/A10 (Disks wecken): mit --watch-cost ausführen, während die Disks schlafen."
tail -n +$((SYSLOG_START+1)) "$SYSLOG" 2>/dev/null > "$OUT/raw/syslog-during-run.txt"
trap - EXIT; cleanup
echo "Dauer: $(( $(date +%s) - T0 )) s"
tar -C "$(dirname "$OUT")" -czf "$OUT.tar.gz" "$(basename "$OUT")" 2>/dev/null && echo "Gepackt: $OUT.tar.gz"
