#!/bin/bash
# dev/vm/guest/real-setup.sh - set up the array with Unraid's own emhttpd (VM with a licence/trial).
# Runs in the VM (vm.sh provision, USB-stick mode). Same steps as the WebUI, sent with emcmd:
# slot count, disk assignment, pools, file systems, share "media" (split level 2), start, format.
#
# Environment (vm.sh passes it):
#   DISKS="ID1 ID2 ..."                      array disks in slot order (devs.ini ids)
#   POOLS="name=ID:fstype ..."               e.g. minikeg=QEMU_HARDDISK_STAVEPOOL1:luks:zfs
#   LUKS_PASS=...                            passphrase for encrypted pools (test VM only)
set -euo pipefail
EM=/var/local/emhttp
die() { echo "real-setup: $*" >&2; exit 1; }
say() { echo "--> $*"; }
ini() { sed -n "s/^$1=\"\(.*\)\"$/\1/p" "$EM/var.ini"; }
em() { emcmd "$1" || die "emcmd $1"; sleep 1; }
idx_of() {   # slot index of a disks.ini section
  awk -v s="[\"$1\"]" '$0==s {f=1; next} /^\[/ {f=0} f && /^idx=/ {gsub(/idx=|"/, ""); print; exit}' "$EM/disks.ini"
}

[ "$(ini regTy)" != Unregistered ] || die "no licence/trial (regTy=Unregistered)"
[ "$(ini mdState)" != STARTED ] || { say "array is started already"; exit 0; }
read -r -a disks <<<"${DISKS:?}"

say "array slots: $(( ${#disks[@]} + 2 )) (2 parity slots stay empty)"
em "changeSlots=apply&SYS_ARRAY_SLOTS=$(( ${#disks[@]} + 2 ))"
for i in "${!disks[@]}"; do
  n=$((i + 1)); say "disk$n = ${disks[$i]}"
  em "changeDevice=apply&slotId.$n=${disks[$i]}"
  em "changeDisk=apply&diskFsType.$n=xfs"
done

for p in ${POOLS:-}; do
  name=${p%%=*}; rest=${p#*=}; id=${rest%%:*}; fs=${rest#*:}
  [ -f "/boot/config/pools/$name.cfg" ] || { say "pool $name"; em "changeSlots=apply&poolName=$name&poolSlots=1"; }
  i=$(idx_of "$name"); [ -n "$i" ] || die "pool $name has no slot"
  say "pool $name = $id ($fs)"
  em "changeDevice=apply&slotId.$i=$id"
  em "changeDisk=apply&diskFsType.$i=$fs"
done

mkdir -p /boot/config/shares
[ -f /boot/config/shares/media.cfg ] || cat > /boot/config/shares/media.cfg <<'CFG'
shareComment="Costrel test data"
shareInclude=""
shareExclude=""
shareUseCache="no"
shareCachePool=""
shareCachePool2=""
shareCOW="auto"
shareAllocator="highwater"
shareSplitLevel="2"
shareFloor="0"
shareExport="e"
shareSecurity="public"
CFG

wait_started() {
  local i; for ((i=0; i<90; i++)); do [ "$(ini fsState)" = Started ] && return 0; sleep 2; done
  die "array did not start (mdState=$(ini mdState), fsState=$(ini fsState))"
}
say "start ($(ini mdState))"
em "cmdStart=Start&startState=$(ini mdState)&luksKey=$(printf %s "${LUKS_PASS:?}" | base64)"
wait_started
mask=$(ini fsUnmountableMask)
if [ -n "$mask" ]; then
  say "format unmountable devices (mask $mask)"
  em "cmdFormat=Format&unmountable_mask=$mask&confirmFormat=ON"
  for ((i=0; i<90; i++)); do [ -z "$(ini fsUnmountableMask)" ] && break; sleep 2; done
fi
say "autostart on (the go file writes the keyfile)"
em "changeDisk=apply&startArray=yes"
mkdir -p /mnt/user/media
grep -E '^(mdState|fsState|fsNumUnmountable|shareCount)=' "$EM/var.ini"
