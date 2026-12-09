#!/bin/bash
# dev/vm/preflight-vm.sh - runs preflight/costrel-preflight.sh in the test VM, including the
# hardware rounds (--hw): the script's prompts are answered through a FIFO, and the cold disk is
# plugged and pulled with vm.sh at the right moments - USB dock first, then the hot-swap bay.
#   dev/vm/preflight-vm.sh [COLD_DISK_NAME] [extra preflight options]   (default disk: media1)
# The report lands in dev/vm/.state/preflight-<time>.tar.gz.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
VM="$HERE/vm.sh"
DISK="${1:-media1}"; shift || true
LOG=/tmp/pf-vm.log; FIFO=/tmp/pf-vm.in; OUT=/tmp/pf-vm
vs() { "$VM" ssh "$@"; }
say() { echo "==> $*"; }
answer() { vs "echo '$1' > $FIFO"; }
wait_for() {   # wait_for TEXT [SECONDS]
  local i
  for ((i=0; i<${2:-120}; i++)); do
    [ "$(vs "grep -cF -- '$1' $LOG || true")" -gt 0 ] && return 0
    sleep 1
  done
  echo "timeout waiting for: $1"; vs "tail -20 $LOG"; exit 1
}
wait_count() {   # wait_for TEXT to appear N times (prompts printed without newline: count occurrences)
  local i
  for ((i=0; i<${3:-120}; i++)); do
    [ "$(vs "grep -oF -- '$1' $LOG | wc -l")" -ge "$2" ] && return 0
    sleep 1
  done
  echo "timeout waiting for: $1 (x$2)"; vs "tail -20 $LOG"; exit 1
}

[ "$("$VM" cold-list | grep -c "^$DISK ")" -gt 0 ] || { "$VM" cold-create "$DISK" 2G; NEWDISK=1; }
if [ "${NEWDISK:-0}" = 1 ]; then   # label + XFS like the real cold disks (compatible feature set)
  "$VM" plug "$DISK" usb; sleep 3
  vs "d=\$(lsblk -dn -o NAME,SERIAL | awk '/STAVE-${DISK^^}/{print \$1}'); sgdisk -o -n 1:0:0 -t 1:8300 /dev/\$d >/dev/null; partprobe /dev/\$d; udevadm settle; mkfs.xfs -q -f -c options=/usr/share/xfsprogs/mkfs/lts_5.15.conf -L $DISK /dev/\${d}1"
  "$VM" unplug "$DISK"; sleep 2
fi
"$VM" push >/dev/null
vs "rm -rf $OUT $OUT.tar.gz $FIFO; mkfifo $FIFO; : > $LOG
    (COSTREL_PF_TTY=$FIFO nohup bash /root/costrel/preflight/costrel-preflight.sh --hw --out $OUT $* > $LOG 2>&1 &)"
round=0
for port in usb bay; do
  round=$((round+1))
  wait_count "Anschluss: [u]sb-Dock" "$round" 300
  answer "${port:0:1}"
  wait_for "Stecke die Cold-Platte jetzt ein ($port)"
  sleep 2; say "plug $DISK ($port)"; "$VM" plug "$DISK" "$port"
  wait_count "Warte 20 s" "$round"
  wait_count "jetzt per sysfs abmelden?" "$round" 90
  answer j
  wait_count "Jetzt die Platte herausziehen" "$round"
  say "pull $DISK"; "$VM" unplug "$DISK"; answer ""
  wait_count "erneut einstecken" "$round"
  answer j
  wait_count "Einstecken … (max. 3 Minuten)" "$round"
  sleep 2; say "plug $DISK again"; "$VM" plug "$DISK" "$port"
  wait_count "Die Platte bleibt angemeldet" "$round" 200
  sleep 2; "$VM" unplug "$DISK"
done
wait_count "Anschluss: [u]sb-Dock" 3 120
answer f
wait_for "Gepackt:" 120
F="$HERE/.state/preflight-$(date +%Y%m%d-%H%M%S).tar.gz"
vs "cat $OUT.tar.gz" > "$F"
vs "sed -n '/=== Zusammenfassung/,\$p' $LOG"
say "report: $F"
