#!/bin/bash
# dev/vm/vm.sh - Unraid test VM for Costrel (KVM/libvirt, qemu:///system, NAT network "default").
#
# Setup
#   vm.sh create              download Unraid, build the flash image, create disks, define the VM
#   vm.sh start | stop | kill | status | ip | console
#   vm.sh ssh [CMD...]        root shell / command in the VM (key from .state/, password "password")
#   vm.sh provision           array, pools, share media (split level 2): emhttpd (stick) or array-sim
#   vm.sh sim CMD             array simulator in the VM: start|stop|status|fail N|replace N|spin N up|down
#   vm.sh testdata [SCALE]    test data in /mnt/user/media (Filme/…, Serien/…, special names)
#   vm.sh push                copy this checkout to /root/costrel in the VM
#   vm.sh destroy             remove VM and all its volumes (asks)
# Snapshots (VM must be shut off)
#   vm.sh save NAME | restore NAME | saves | unsave NAME
# Cold disks
#   vm.sh cold-create NAME [SIZE] [SERIAL]   blank virtual disk (default 4G), serial STAVE-<NAME>
#                                   or SERIAL (e.g. for screenshots; kept in .state/serial-NAME)
#   vm.sh cold-delete NAME
#   vm.sh plug NAME usb|bay         hot-plug: usb = USB dock, bay = hot-swap bay (virtio-scsi)
#   vm.sh unplug NAME               hot-unplug (like pulling the disk)
#   vm.sh cold-list
# Failure drill (VM must be shut off)
#   vm.sh fail-disk N               replace array disk N by a new, blank disk (new serial)
# Real USB stick as flash (normal trial, Unraid's own emhttpd/shfs)
#   vm.sh usb-list                  USB sticks on the host
#   vm.sh usb-flash [VID:PID]       ERASES the stick, writes a fresh flash, boots the VM from it
#   vm.sh usb-off                   back to the virtual flash (array-sim)
#   vm.sh go-update                 write the current config/go onto the flash of the running VM
#
# Settings: defaults below, override in dev/vm/local.conf (not in git).
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
STATE="$HERE/.state"

VM_NAME=stave-unraid
UNRAID_VERSION=7.4.1
VM_RAM_MB=6144
VM_CPUS=4
FLASH_SIZE_MB=4096
ARRAY_DISKS=4
ARRAY_DISK_SIZE=10G
POOL_NAME=minikeg          # stand-in for the real minikeg (set up as an encrypted pool in the GUI)
POOL_DISK_SIZE=4G
CACHE_DISK_SIZE=4G         # optional cache pool, for mover tests
ROOT_PASSWORD=password     # test VM only: libvirt NAT network, no port forwarding
NET=default
STORAGE_POOL=default
MERGERFS_VERSION=2.42.0   # FUSE union for the simulated user shares (Unraid's shfs needs a licence)
MERGERFS_SHA256=0cf8692e1687c8a1140c714966c6f5f4b498a1537f1a0bef5665082ecb35fc12
OVMF_CODE=/usr/share/qemu/ovmf-x86_64-4m-code.bin
OVMF_VARS=/usr/share/qemu/ovmf-x86_64-4m-vars.bin
# shellcheck disable=SC1091
[ -f "$HERE/local.conf" ] && source "$HERE/local.conf"
export LIBVIRT_DEFAULT_URI=qemu:///system

die() { echo "vm.sh: $*" >&2; exit 1; }
msg() { echo "==> $*"; }
V() { LC_ALL=C.UTF-8 LANGUAGE='' virsh -q "$@"; }   # English output: states are compared as text
vol() { echo "$VM_NAME-$1"; }                       # volume name
vol_exists() { V vol-info --pool "$STORAGE_POOL" "$1" >/dev/null 2>&1; }
vol_path() { V vol-path --pool "$STORAGE_POOL" "$1"; }
dom_exists() { V dominfo "$VM_NAME" >/dev/null 2>&1; }
dom_state() { V domstate "$VM_NAME" 2>/dev/null || echo "undefined"; }
need_off() { [ "$(dom_state)" = "shut off" ] || die "the VM must be shut off (vm.sh stop)"; }

# ------------------------------------------------------------------ persistent state (.state/)
# disks.conf: one line per SATA slot: <slot> <volume> <serial>   (slots: disk1..N, pool, cache)
init_state() {
  mkdir -p "$STATE/cache" "$STATE/saves"
  [ -f "$STATE/id_ed25519" ] || ssh-keygen -q -t ed25519 -N '' -C "stave-dev-vm" -f "$STATE/id_ed25519"
  # flash serial: 16 hex digits - Unraid derives the flash GUID (trial licence) from vendor/product/serial
  [ -f "$STATE/flash-serial" ] || od -An -N8 -tx1 /dev/urandom | tr -d ' \n' | tr a-f A-F > "$STATE/flash-serial"
  [ -f "$STATE/mac" ] || printf '52:54:00:%02x:%02x:%02x\n' $((RANDOM%256)) $((RANDOM%256)) $((RANDOM%256)) > "$STATE/mac"
  if [ ! -f "$STATE/disks.conf" ]; then
    local i
    for ((i=1; i<=ARRAY_DISKS; i++)); do echo "disk$i $(vol "disk$i.qcow2") STAVEDISK$i"; done > "$STATE/disks.conf"
    echo "pool $(vol "$POOL_NAME.qcow2") STAVEPOOL1" >> "$STATE/disks.conf"
    echo "cache $(vol cache.qcow2) STAVECACHE1" >> "$STATE/disks.conf"
  fi
}
slot_size() { case "$1" in disk*) echo "$ARRAY_DISK_SIZE" ;; pool) echo "$POOL_DISK_SIZE" ;; cache) echo "$CACHE_DISK_SIZE" ;; esac; }

# ------------------------------------------------------------------ Unraid download
zip_path() { echo "$STATE/cache/unRAIDServer-$UNRAID_VERSION-x86_64.zip"; }
fetch() {
  local z; z=$(zip_path)
  [ -f "$z" ] && { msg "Unraid $UNRAID_VERSION already downloaded"; return; }
  msg "looking up Unraid $UNRAID_VERSION"
  local meta url sha
  meta=$(curl -fsSL --max-time 30 https://releases.unraid.net/json) || die "cannot reach releases.unraid.net"
  url=$(jq -r --arg v "$UNRAID_VERSION" '.[] | select(.version==$v) | .url' <<<"$meta")
  sha=$(jq -r --arg v "$UNRAID_VERSION" '.[] | select(.version==$v) | .sha256' <<<"$meta")
  [ -n "$url" ] && [ "$url" != null ] || die "Unraid $UNRAID_VERSION not in the release list"
  msg "downloading $(basename "${url%%\?*}")"
  curl -fL --progress-bar -o "$z.part" "$url"
  echo "$sha  $z.part" | sha256sum -c --quiet || { rm -f "$z.part"; die "sha256 mismatch"; }
  mv "$z.part" "$z"
}

# ------------------------------------------------------------------ flash image
FLASHTOOL=localhost/costrel-flashtool
flashtool() {
  podman image exists "$FLASHTOOL" && return
  msg "building flash tool image (alpine + dosfstools/mtools)"
  podman build -q -t "$FLASHTOOL" - >/dev/null <<'EOF'
FROM docker.io/library/alpine:3.22
RUN apk add --no-cache dosfstools mtools unzip sfdisk coreutils
EOF
}
go_file() {   # config/go of the dev flash (vm.sh go-update writes it onto the running VM)
  cat <<EOF
#!/bin/bash
# --- Costrel dev VM (dev/vm/vm.sh): fixed root password + SSH key. Test VM only. ---
echo 'root:$ROOT_PASSWORD' | chpasswd
mkdir -p /root/.ssh && chmod 700 /root/.ssh
cp /boot/config/stave-dev/authorized_keys /root/.ssh/authorized_keys && chmod 600 /root/.ssh/authorized_keys
# passphrase of the encrypted test pool, so the array starts unattended (startArray=yes)
printf '%s' '$ROOT_PASSWORD' > /root/keyfile && chmod 600 /root/keyfile
# flash config/ restore from vm.sh restore (tar on a transfer disk; go itself and the key stay)
x=\$(ls /dev/disk/by-id/*STAVEXFER* 2>/dev/null | grep -v -- -part | head -1)
if [ -n "\$x" ]; then
  find /boot/config -mindepth 1 -maxdepth 1 ! -name go ! -name '*.key' -exec rm -rf {} +
  tar --no-same-owner --no-same-permissions --exclude=./go --exclude='./*.key' -C /boot/config -xf "\$x" && sync
  echo "\$x" > /var/log/stave-xfer.done
fi
# --- end Costrel dev VM ---
# Start the Management Utility
/usr/local/sbin/emhttp
# Costrel dev VM: simulated array (Unraid refuses a licence for QEMU's USB stick), see array-sim
[ -f /boot/config/stave-dev/autostart ] && bash /boot/config/stave-dev/array-sim start >/var/log/array-sim.log 2>&1 &
EOF
}
flash_root() {   # unpacked, patched flash content in $STATE/flash-build/root
  fetch; flashtool
  local B="$STATE/flash-build" z; z=$(zip_path)
  rm -rf "$B"; mkdir -p "$B"
  msg "unpacking Unraid $UNRAID_VERSION"
  podman run --rm --security-opt label=disable -v "$B":/b -v "$z":/u.zip:ro "$FLASHTOOL" unzip -q /u.zip -d /b/root
  local R="$B/root"
  [ -f "$R/bzimage" ] && [ -d "$R/EFI/boot" ] || die "unexpected zip layout (no bzimage or EFI/boot)"
  # boot faster, kernel messages on the serial console as well (vm.sh console)
  sed -i -e 's/^timeout 50/timeout 10/' \
         -e '0,/append initrd=\/bzroot\r\?$/s//append initrd=\/bzroot console=tty0 console=ttyS0,115200/' "$R/syslinux/syslinux.cfg"
  sed -i -e 's/^NAME=.*/NAME="stave-vm"/' -e 's#^timeZone=.*#timeZone="Europe/Berlin"#' "$R/config/ident.cfg"
  grep -q '^USE_SSH=' "$R/config/ident.cfg" || echo 'USE_SSH="yes"' >> "$R/config/ident.cfg"
  mkdir -p "$R/config/stave-dev"
  cp "$STATE/id_ed25519.pub" "$R/config/stave-dev/authorized_keys"
  go_file > "$R/config/go"
}
build_flash() {
  flash_root
  local B="$STATE/flash-build"
  msg "building FAT32 image (label UNRAID, ${FLASH_SIZE_MB} MiB)"
  podman run --rm --security-opt label=disable -v "$B":/b "$FLASHTOOL" sh -euc "
    cd /b
    truncate -s ${FLASH_SIZE_MB}M disk.img
    echo 'start=2048, type=c, bootable' | sfdisk -q disk.img
    truncate -s \$(( (${FLASH_SIZE_MB} - 1) * 1024 * 1024 )) part.img
    mkfs.vfat -F 32 -n UNRAID part.img >/dev/null
    cd root && mcopy -i ../part.img -s -p -Q ./* ::/ && cd ..
    dd if=part.img of=disk.img bs=1M seek=1 conv=notrunc,sparse status=none
    rm part.img"
  local fv; fv=$(vol flash.img)
  vol_exists "$fv" && V vol-delete --pool "$STORAGE_POOL" "$fv" >/dev/null
  V vol-create-as "$STORAGE_POOL" "$fv" "${FLASH_SIZE_MB}M" --format raw >/dev/null
  msg "uploading flash image"
  V vol-upload --sparse --pool "$STORAGE_POOL" "$fv" "$B/disk.img"
  rm -rf "$B"
}

# ------------------------------------------------------------------ real USB stick as flash
# Unraid refuses a licence for QEMU's virtual stick. With a real stick (passed through by
# vendor:product) the VM gets a normal trial and runs Unraid's own emhttpd and shfs.
# .state/flash-usb: "<vid> <pid> <serial>"; without it the virtual flash volume is used.
# The host cannot mount the stick without root (polkit), so its config/ travels through the VM:
# vm.sh stop stops the array and copies config/ to .state/flash-config.tar; vm.sh restore puts a
# saved tar on a small transfer disk (serial STAVEXFER) that the go file unpacks before emhttpd.
usb_mode() { [ -f "$STATE/flash-usb" ]; }
usb_sticks() {   # host USB mass storage: vid pid serial blockdev size manufacturer/product
  local u b
  for u in /sys/bus/usb/devices/*; do
    [ -f "$u/idVendor" ] || continue
    for b in "$u"/*/host*/target*/*/block/*; do
      [ -e "$b" ] || continue
      printf '%s %s %s %s %s %s\n' "$(cat "$u/idVendor")" "$(cat "$u/idProduct")" \
        "$(cat "$u/serial" 2>/dev/null || echo -)" "${b##*/}" "$(( $(cat "$b/size") / 2048 ))M" \
        "$(cat "$u/manufacturer" 2>/dev/null) $(cat "$u/product" 2>/dev/null)"
    done
  done
}
usb_dev() {   # host block device of the configured stick, empty while it belongs to the VM
  local vid pid serial; read -r vid pid serial < "$STATE/flash-usb"
  usb_sticks | awk -v v="$vid" -v p="$pid" -v s="$serial" '$1==v && $2==p && $3==s {print $4; exit}'
}
usb_wait() {   # after the VM lets go of the stick, the host needs a few seconds to see it again
  local i d; for ((i=0; i<30; i++)); do d=$(usb_dev); [ -n "$d" ] && { echo "$d"; return 0; }; sleep 1; done; return 1
}
usb_unmount_host() {   # the desktop may automount the stick; it must not be mounted when the VM takes it
  local p
  for p in $(lsblk -nr -o NAME,MOUNTPOINTS "/dev/$1" | awk 'NF>1 {print $1}'); do
    udisksctl unmount --no-user-interaction -b "/dev/$p" >/dev/null || die "cannot unmount /dev/$p"
  done
}
usb_hostdev_xml() {
  printf "<hostdev mode='subsystem' type='usb' managed='yes'><source><vendor id='0x%s'/><product id='0x%s'/></source></hostdev>\n" "$1" "$2"
}
usb_list() {
  local l; l=$(usb_sticks)
  [ -n "$l" ] || { echo "no USB stick on the host"; return; }
  echo "VID  PID  SERIAL DEV SIZE NAME"; echo "$l"
}
usb_flash() {   # usb-flash [VID:PID] [--yes]: write a fresh Unraid flash onto a real stick, then boot from it
  local sel="" yes="" a line vid pid serial d size prod gd i
  for a in "$@"; do case "$a" in --yes) yes=1 ;; *) sel="$a" ;; esac; done
  [ "$(dom_state)" = running ] || die "the VM must be running: it writes the stick (no root needed on the host)"
  usb_mode && die "the VM boots from a stick already (vm.sh usb-off switches back)"
  line=$(usb_sticks | awk -v s="$sel" 's=="" || ($1 ":" $2)==s')
  [ -n "$line" ] || die "no USB stick${sel:+ $sel} on the host"
  [ "$(wc -l <<<"$line")" -eq 1 ] || { echo "$line"; die "several sticks: vm.sh usb-flash VID:PID"; }
  read -r vid pid serial d size prod <<<"$line"
  [ "$serial" != - ] || die "the stick has no serial number - Unraid cannot license it"
  [ "$(usb_sticks | awk -v v="$vid" -v p="$pid" '$1==v && $2==p' | wc -l)" -eq 1 ] || die "two sticks with $vid:$pid - libvirt passes through by vendor:product"
  echo "Stick: /dev/$d  $vid:$pid  serial $serial  $size  $prod"
  lsblk -o NAME,SIZE,LABEL,FSTYPE,MOUNTPOINTS "/dev/$d"
  if [ -z "$yes" ]; then
    read -r -p "ALL DATA on /dev/$d will be erased. Type the serial to go on: " a
    [ "$a" = "$serial" ] || die "aborted"
  fi
  usb_unmount_host "$d"
  flash_root
  usb_hostdev_xml "$vid" "$pid" > "$STATE/usb-hostdev.xml"
  V attach-device "$VM_NAME" "$STATE/usb-hostdev.xml" --live >/dev/null
  msg "stick handed to the VM, waiting for it"
  gd=""
  for ((i=0; i<30; i++)); do
    gd=$(vssh "lsblk -dn -o NAME,TRAN,SERIAL" | awk -v s="$serial" '$2=="usb" && toupper($3)==toupper(s) {print $1}')
    [ -n "$gd" ] && break; sleep 1
  done
  [ -n "$gd" ] || { V detach-device "$VM_NAME" "$STATE/usb-hostdev.xml" --live >/dev/null || true; die "the VM does not see the stick"; }
  msg "writing the flash in the VM (/dev/$gd: MBR, FAT32 label UNRAID, Unraid $UNRAID_VERSION)"
  vssh "set -e
    for p in /dev/$gd?*; do [ -b \"\$p\" ] && wipefs -a -q \"\$p\"; done
    wipefs -a -q /dev/$gd
    echo 'start=2048, type=c, bootable' | sfdisk -q /dev/$gd
    udevadm settle; blockdev --rereadpt /dev/$gd || true; udevadm settle
    mkfs.vfat -F 32 -n UNRAID /dev/${gd}1 >/dev/null
    mkdir -p /mnt/costrel-flash && mount /dev/${gd}1 /mnt/costrel-flash"
  tar -C "$STATE/flash-build/root" -cf - . \
    | vssh 'tar --no-same-owner --no-same-permissions -C /mnt/costrel-flash -xf - && sync && umount /mnt/costrel-flash && rmdir /mnt/costrel-flash'
  V detach-device "$VM_NAME" "$STATE/usb-hostdev.xml" --live >/dev/null
  rm -rf "$STATE/flash-build" "$STATE/usb-hostdev.xml"
  echo "$vid $pid $serial" > "$STATE/flash-usb"
  msg "stick written; restarting the VM from it"
  stop; define; rm -f "$STATE/known_hosts"; start
  cat <<EOF

Unraid now boots from the stick ($vid:$pid, serial $serial).
Start the trial in the WebUI: http://$(ip_now)/  (root / $ROOT_PASSWORD)
Snapshots (vm.sh save/restore) keep the flash's config/ as a tar; the licence key file stays.
EOF
}
usb_off() {   # back to the virtual flash volume (e.g. when the trial has run out)
  usb_mode || die "the VM uses the virtual flash already"
  need_off; rm -f "$STATE/flash-usb"; define; rm -f "$STATE/known_hosts"
  msg "VM boots from the virtual flash again (array-sim; the stick keeps its content)"
}

# ------------------------------------------------------------------ domain XML (always generated from .state)
disk_xml() {   # disk_xml VOLUME TARGET BUS SERIAL [extra]
  local fmt=qcow2; [[ "$1" == *.img ]] && fmt=raw
  cat <<EOF
    <disk type='volume' device='disk'>
      <driver name='qemu' type='$fmt' cache='none' discard='unmap'/>
      <source pool='$STORAGE_POOL' volume='$1'/>
      <target dev='$2' bus='$3'${5:+ $5}/>
      <serial>$4</serial>
    </disk>
EOF
}
flash_xml() {   # real USB stick (usb-flash) or the virtual one (blacklisted for licences)
  if usb_mode; then
    local vid pid serial; read -r vid pid serial < "$STATE/flash-usb"
    cat <<EOF
    <hostdev mode='subsystem' type='usb' managed='yes'>
      <source><vendor id='0x$vid'/><product id='0x$pid'/></source>
      <boot order='1'/>
    </hostdev>
EOF
  else
    cat <<EOF
    <disk type='volume' device='disk'>
      <driver name='qemu' type='raw'/>
      <source pool='$STORAGE_POOL' volume='$(vol flash.img)'/>
      <target dev='sda' bus='usb' removable='on'/>
      <serial>$(cat "$STATE/flash-serial")</serial>
      <boot order='1'/>
    </disk>
EOF
  fi
}
xfer_xml() {   # transfer disk with a flash config/ tar, only while a restore is pending
  [ -f "$STATE/flash-xfer" ] || return 0
  disk_xml "$(vol flash-xfer.img)" sdz usb STAVEXFER
}
dom_xml() {
  local letters=(b c d e f g) i=0 slot v s
  cat <<EOF
<domain type='kvm'>
  <name>$VM_NAME</name>
$(dom_exists && echo "  <uuid>$(V domuuid "$VM_NAME")</uuid>")
  <description>Costrel test VM (Unraid $UNRAID_VERSION) - generated by dev/vm/vm.sh</description>
  <memory unit='MiB'>$VM_RAM_MB</memory>
  <vcpu>$VM_CPUS</vcpu>
  <os>
    <type arch='x86_64' machine='q35'>hvm</type>
    <loader readonly='yes' type='pflash'>$OVMF_CODE</loader>
    <nvram template='$OVMF_VARS'/>
  </os>
  <features><acpi/><apic/></features>
  <cpu mode='host-passthrough'/>
  <clock offset='utc'/>
  <on_poweroff>destroy</on_poweroff>
  <on_reboot>restart</on_reboot>
  <devices>
    <controller type='usb' model='qemu-xhci' ports='15'/>
    <controller type='scsi' model='virtio-scsi' index='0'/>
    <controller type='sata' index='0'/>
$(flash_xml)
$(xfer_xml)
EOF
  while read -r slot v s; do
    disk_xml "$v" "sd${letters[$i]}" sata "$s"; i=$((i+1))
  done < "$STATE/disks.conf"
  cat <<EOF
    <interface type='network'>
      <source network='$NET'/>
      <mac address='$(cat "$STATE/mac")'/>
      <model type='virtio'/>
    </interface>
    <serial type='pty'><target port='0'/></serial>
    <console type='pty'><target type='serial' port='0'/></console>
    <graphics type='vnc' listen='127.0.0.1' autoport='yes'/>
    <video><model type='vga'/></video>
    <rng model='virtio'><backend model='random'>/dev/urandom</backend></rng>
  </devices>
</domain>
EOF
}
define() { dom_xml > "$STATE/domain.xml"; V define "$STATE/domain.xml" >/dev/null; msg "VM $VM_NAME defined"; }

# ------------------------------------------------------------------ lifecycle
net_up() {   # net-list --name lists active networks only
  [ "$(V net-list --name | grep -cx "$NET")" -gt 0 ] || { msg "starting libvirt network $NET"; V net-start "$NET" >/dev/null; }
}
create() {
  command -v jq >/dev/null || die "jq missing"
  dom_exists && die "VM $VM_NAME exists already (vm.sh destroy first)"
  [ -r "$OVMF_CODE" ] && [ -r "$OVMF_VARS" ] || die "OVMF not found ($OVMF_CODE)"
  init_state
  vol_exists "$(vol flash.img)" || build_flash
  local slot v s
  while read -r slot v s; do
    vol_exists "$v" || { V vol-create-as "$STORAGE_POOL" "$v" "$(slot_size "$slot")" --format qcow2 >/dev/null; msg "volume $v ($(slot_size "$slot"))"; }
  done < "$STATE/disks.conf"
  rm -f "$STATE/known_hosts"
  define
  cat <<EOF

Next:  dev/vm/vm.sh start
Then: dev/vm/vm.sh usb-flash   (real stick, trial in the WebUI; without one: array-sim)
      dev/vm/vm.sh provision
WebUI: http://<vm.sh ip>, root / $ROOT_PASSWORD
EOF
}
start() {
  net_up
  if [ "$(dom_state)" != running ]; then
    if usb_mode; then local d; d=$(usb_wait) || die "flash stick not plugged in"; usb_unmount_host "$d"; fi
    rm -f "$STATE/flash-config.tar"   # it describes the last clean stop only
    V start "$VM_NAME" >/dev/null
  fi
  msg "VM running - IP: $(ip_wait 120 || echo '?')"
  [ -f "$STATE/flash-xfer" ] && xfer_done
  return 0
}
xfer_done() {   # the go file has unpacked the transfer disk: remove it
  local i; for ((i=0; i<120; i++)); do vssh 'test -f /var/log/stave-xfer.done' 2>/dev/null && break; sleep 2; done
  vssh 'test -f /var/log/stave-xfer.done' 2>/dev/null || die "flash config restore did not run (go file of the stick older than vm.sh?)"
  V detach-disk "$VM_NAME" sdz --live --config >/dev/null
  V vol-delete --pool "$STORAGE_POOL" "$(vol flash-xfer.img)" >/dev/null
  rm -f "$STATE/flash-xfer"; msg "flash config/ restored on the stick"
}
stop() {
  [ "$(dom_state)" = running ] || { msg "not running"; return; }
  # the simulated array first (emhttpd, which would stop a real one, is not running then)
  # (array-sim stops emhttpd while it runs; with emhttpd running the array is Unraid's own)
  vssh 'f=/boot/config/stave-dev/array-sim; [ -f "$f" ] && ! pgrep -x emhttpd >/dev/null && bash "$f" stop >/dev/null 2>&1; true' 2>/dev/null || true
  if usb_mode; then   # stop Unraid's array, then keep a copy of the stick's config/ (super.dat is final now)
    vssh 'grep -q "^mdState=\"STARTED\"" /var/local/emhttp/var.ini || exit 0
      emcmd "cmdStop=Stop" || exit 1
      for i in $(seq 1 90); do grep -q "^mdState=\"STOPPED\"" /var/local/emhttp/var.ini && exit 0; sleep 2; done; exit 1' \
      || die "the array did not stop"
    vssh 'tar -C /boot/config -cf - .' > "$STATE/flash-config.tar.part" && mv "$STATE/flash-config.tar.part" "$STATE/flash-config.tar"
  fi
  # Unraid shuts down cleanly on ACPI power button
  V shutdown "$VM_NAME" >/dev/null
  local i; for ((i=0; i<180; i++)); do [ "$(dom_state)" = "shut off" ] && { msg "shut off"; return; }; sleep 1; done
  die "still running after 180 s (vm.sh kill forces it)"
}
ip_now() {
  V net-dhcp-leases "$NET" --mac "$(cat "$STATE/mac")" 2>/dev/null | awk '{for (i=1; i<NF; i++) if ($i=="ipv4") {ip=$(i+1); sub(/\/.*/, "", ip); print ip}}' | tail -1
}
ip_wait() { local i a; for ((i=0; i<$1; i++)); do a=$(ip_now); [ -n "$a" ] && { echo "$a"; return 0; }; sleep 1; done; return 1; }
SSH_OPTS=()
ssh_opts() { SSH_OPTS=(-i "$STATE/id_ed25519" -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new -o UserKnownHostsFile="$STATE/known_hosts" -o ConnectTimeout=5 -o LogLevel=ERROR); }
vssh() { local a; a=$(ip_now); [ -n "$a" ] || die "no IP yet (is the VM running?)"; ssh_opts; ssh "${SSH_OPTS[@]}" "root@$a" "$@"; }
push() {
  msg "copying checkout to /root/costrel"
  tar -C "$REPO" --exclude=.git --exclude=dev/vm/.state --exclude=build -czf - . | vssh 'rm -rf /root/costrel && mkdir -p /root/costrel && tar -C /root/costrel -xzf -'
}
destroy() {
  local a; read -r -p "Delete VM $VM_NAME and all its volumes (cold disks and saves too)? Type the name: " a
  [ "$a" = "$VM_NAME" ] || die "aborted"
  [ "$(dom_state)" = running ] && V destroy "$VM_NAME" >/dev/null
  dom_exists && V undefine "$VM_NAME" --nvram >/dev/null
  local v
  while read -r v; do V vol-delete --pool "$STORAGE_POOL" "$v" >/dev/null && echo "deleted $v"; done \
    < <(V vol-list --pool "$STORAGE_POOL" | awk '{print $1}' | grep "^$VM_NAME-" || true)
  rm -f "$STATE/disks.conf" "$STATE/domain.xml" "$STATE/known_hosts"; rm -rf "$STATE/saves"
  msg "removed (the download cache and the SSH key stay in .state/)"
}

# ------------------------------------------------------------------ array simulator
mergerfs_pkg() {
  local t="$STATE/cache/mergerfs-$MERGERFS_VERSION-static-linux_amd64.tar.gz"
  if [ ! -f "$t" ]; then
    curl -fsSL -o "$t.part" "https://github.com/trapexit/mergerfs/releases/download/$MERGERFS_VERSION/$(basename "$t")"
    echo "$MERGERFS_SHA256  $t.part" | sha256sum -c --quiet || { rm -f "$t.part"; die "mergerfs sha256 mismatch"; }
    mv "$t.part" "$t"
  fi
  echo "$t"
}
sim_cfg() {
  local slots pools
  slots=$(awk '$1 ~ /^disk/ {print $1 "=" $3}' "$STATE/disks.conf" | tr '\n' ' ')
  pools=$(awk -v p="$POOL_NAME" '$1=="pool" {print p "=" $3 ":luks:zfs"} $1=="cache" {print "cache=" $3 ":xfs"}' "$STATE/disks.conf" | tr '\n' ' ')
  printf 'SLOTS="%s"\nPOOLS="%s"\nLUKS_PASS="%s"\n' "${slots% }" "${pools% }" "$ROOT_PASSWORD"
}
sim_install() {   # simulator, its configuration and mergerfs onto the flash of the running VM
  local t; t=$(mergerfs_pkg)
  tar -C "$HERE/guest" -cf - array-sim | vssh 'tar --no-same-owner --no-same-permissions -C /boot/config/stave-dev -xf -'
  tar -C "$(dirname "$t")" -cf - "$(basename "$t")" | vssh 'tar --no-same-owner --no-same-permissions -C /boot/config/stave-dev -xf -'
  sim_cfg | vssh 'cat > /boot/config/stave-dev/array-sim.cfg'
  msg "array simulator installed on the flash (/boot/config/stave-dev)"
}
real_provision() {   # USB-stick mode: Unraid's own emhttpd sets up the array (guest/real-setup.sh)
  local disks pools
  disks=$(awk '$1 ~ /^disk/ {printf "%s%s", (n++ ? " " : ""), "QEMU_HARDDISK_" $3}' "$STATE/disks.conf")
  pools=$(awk -v p="$POOL_NAME" '$1=="pool" {printf "%s=QEMU_HARDDISK_%s:luks:zfs ", p, $3} $1=="cache" {printf "cache=QEMU_HARDDISK_%s:xfs ", $3}' "$STATE/disks.conf")
  vssh "DISKS='$disks' POOLS='${pools% }' LUKS_PASS='$ROOT_PASSWORD' bash -s" < "$HERE/guest/real-setup.sh"
}
provision() {
  if usb_mode; then real_provision; return; fi
  sim_install
  vssh 'set -e
    S=/boot/config/stave-dev/array-sim
    bash $S format
    mkdir -p /boot/config/shares
    [ -f /boot/config/shares/media.cfg ] || cat > /boot/config/shares/media.cfg <<CFG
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
    bash $S start
    mkdir -p /mnt/user/media
    touch /boot/config/stave-dev/autostart
    bash $S status'
}
sim() { vssh "bash /boot/config/stave-dev/array-sim $*"; }
testdata() { vssh "SCALE='${1:-1}' bash -s" < "$HERE/guest/testdata.sh"; }

# ------------------------------------------------------------------ snapshots
vm_vols() { usb_mode || vol flash.img; awk '{print $2}' "$STATE/disks.conf"; }
save() {
  local name="${1:?name}" v; need_off; [[ "$name" =~ ^[a-z0-9-]+$ ]] || die "name: a-z 0-9 -"
  [ -d "$STATE/saves/$name" ] && die "save $name exists (vm.sh unsave $name)"
  if usb_mode && [ ! -f "$STATE/flash-config.tar" ]; then die "no copy of the flash config/ - shut the VM down with vm.sh stop (not kill)"; fi
  mkdir -p "$STATE/saves/$name"
  for v in $(vm_vols); do V vol-clone --pool "$STORAGE_POOL" "$v" "$VM_NAME-save-$name--${v#"$VM_NAME-"}" >/dev/null; echo "  $v"; done
  cp "$STATE/disks.conf" "$STATE/saves/$name/"
  if usb_mode; then
    cp "$STATE/flash-config.tar" "$STATE/saves/$name/" && echo "  flash config/ (stick)"
  fi
  msg "saved as $name"
}
restore() {
  local name="${1:?name}" v; need_off; [ -d "$STATE/saves/$name" ] || die "no save $name"
  for v in $(vm_vols); do vol_exists "$v" && V vol-delete --pool "$STORAGE_POOL" "$v" >/dev/null; done
  cp "$STATE/saves/$name/disks.conf" "$STATE/disks.conf"
  # volumes of the saved state (e.g. a disk kept by fail-disk) are replaced as well
  for v in $(vm_vols); do vol_exists "$v" && V vol-delete --pool "$STORAGE_POOL" "$v" >/dev/null; done
  for v in $(vm_vols); do V vol-clone --pool "$STORAGE_POOL" "$VM_NAME-save-$name--${v#"$VM_NAME-"}" "$v" >/dev/null; echo "  $v"; done
  if usb_mode; then
    if [ -f "$STATE/saves/$name/flash-config.tar" ]; then
      local xv t sz; xv=$(vol flash-xfer.img); t="$STATE/saves/$name/flash-config.tar"
      sz=$(( $(stat -c %s "$t") / 1048576 + 2 ))
      vol_exists "$xv" && V vol-delete --pool "$STORAGE_POOL" "$xv" >/dev/null
      V vol-create-as "$STORAGE_POOL" "$xv" "${sz}M" --format raw >/dev/null
      V vol-upload --pool "$STORAGE_POOL" "$xv" "$t"
      touch "$STATE/flash-xfer"
      echo "  flash config/ (stick): unpacked by the go file at the next vm.sh start"
    else
      echo "  WARNING: $name was saved with the virtual flash - the stick's config/ stays as it is"
    fi
  fi
  define; msg "restored $name"
}
unsave() {
  local name="${1:?name}" v; [ -d "$STATE/saves/$name" ] || die "no save $name"
  for v in $(V vol-list --pool "$STORAGE_POOL" | awk '{print $1}' | grep "^$VM_NAME-save-$name--" || true); do V vol-delete --pool "$STORAGE_POOL" "$v" >/dev/null; done
  rm -rf "$STATE/saves/$name"; msg "deleted save $name"
}

# ------------------------------------------------------------------ cold disks
cold_vol() { [[ "$1" =~ ^[a-z0-9]{1,12}$ ]] || die "cold disk name: 1-12 of a-z 0-9"; vol "cold-$1.qcow2"; }
cold_serial() { if [ -f "$STATE/serial-$1" ]; then cat "$STATE/serial-$1"; else echo "STAVE-${1^^}"; fi; }
plugged_target() {   # target dev of a plugged cold disk, empty if not plugged
  local v; v=$(cold_vol "$1")   # volume disks are listed by volume name
  V domblklist "$VM_NAME" --details 2>/dev/null | awk -v v="$v" '$4==v {print $3}'
}
free_target() {
  local used l; used=$(V domblklist "$VM_NAME" 2>/dev/null | awk '{print $1}')
  for l in h i j k l m n o p q r s t u v w x y z; do grep -qx "sd$l" <<<"$used" || { echo "sd$l"; return; }; done
  die "no free target"
}
cold_create() {
  local v; v=$(cold_vol "$1"); vol_exists "$v" && die "$v exists"
  if [ -n "${3:-}" ]; then [[ "$3" =~ ^[A-Z0-9-]{4,20}$ ]] || die "serial: 4-20 of A-Z 0-9 -"; echo "$3" > "$STATE/serial-$1"; else rm -f "$STATE/serial-$1"; fi
  V vol-create-as "$STORAGE_POOL" "$v" "${2:-4G}" --format qcow2 >/dev/null
  msg "cold disk $1: volume $v (${2:-4G}), serial $(cold_serial "$1")"
}
cold_delete() {
  local v; v=$(cold_vol "$1"); [ -n "$(plugged_target "$1")" ] && die "unplug $1 first"
  V vol-delete --pool "$STORAGE_POOL" "$v" >/dev/null; rm -f "$STATE/serial-$1"; msg "deleted $v"
}
plug() {
  local name="$1" how="${2:-}" v bus extra="" t
  v=$(cold_vol "$name"); vol_exists "$v" || die "no cold disk $name (vm.sh cold-create $name)"
  [ "$(dom_state)" = running ] || die "VM not running"
  [ -n "$(plugged_target "$name")" ] && die "$name is plugged already"
  case "$how" in usb) bus=usb ;; bay) bus=scsi ;; *) die "plug NAME usb|bay" ;; esac
  t=$(free_target)
  disk_xml "$v" "$t" "$bus" "$(cold_serial "$name")" "$extra" > "$STATE/plug-$name.xml"
  V attach-device "$VM_NAME" "$STATE/plug-$name.xml" --live >/dev/null
  msg "$name plugged in ($how, host target $t, serial $(cold_serial "$name"))"
}
unplug() {
  local t; t=$(plugged_target "$1"); [ -n "$t" ] || die "$1 is not plugged"
  V detach-disk "$VM_NAME" "$t" --live >/dev/null; msg "$1 pulled ($t)"
}
cold_list() {
  local v n t
  for v in $(V vol-list --pool "$STORAGE_POOL" | awk '{print $1}' | grep "^$VM_NAME-cold-" || true); do
    n=${v#"$VM_NAME-cold-"}; n=${n%.qcow2}; t=$(plugged_target "$n")
    printf '%-12s %-8s %s\n' "$n" "$(V vol-info --pool "$STORAGE_POOL" "$v" | awk '/^Capacity/ {print $2 $3}')" "${t:+plugged ($t)}"
  done
}

# ------------------------------------------------------------------ failure drill
fail_disk() {
  local n="${1:?disk number}" old new serial k=1; need_off
  old=$(awk -v s="disk$n" '$1==s {print $2}' "$STATE/disks.conf"); [ -n "$old" ] || die "no disk$n"
  while vol_exists "$(vol "disk$n-r$k.qcow2")"; do k=$((k+1)); done
  new=$(vol "disk$n-r$k.qcow2"); serial="STAVEDISK${n}R$k"
  V vol-create-as "$STORAGE_POOL" "$new" "$ARRAY_DISK_SIZE" --format qcow2 >/dev/null
  awk -v s="disk$n" -v v="$new" -v z="$serial" '$1==s {$2=v; $3=z} {print}' "$STATE/disks.conf" > "$STATE/disks.conf.new"
  mv "$STATE/disks.conf.new" "$STATE/disks.conf"
  define
  msg "disk$n replaced: $old (kept) -> $new, serial $serial"
  echo "The old volume stays; vm.sh restore <save> brings the previous state back."
}

# ------------------------------------------------------------------ main
cmd="${1:-help}"; shift || true
case "$cmd" in
  create) create ;;
  fetch) init_state; fetch ;;
  flash) init_state; if dom_exists; then need_off; fi; build_flash ;;
  define) init_state; define ;;
  start) start ;;
  stop) stop ;;
  kill) V destroy "$VM_NAME" >/dev/null; msg "killed" ;;
  status) echo "VM: $(dom_state)   IP: $(ip_now)"; [ -f "$STATE/disks.conf" ] && cat "$STATE/disks.conf"; cold_list ;;
  ip) ip_now ;;
  console) exec virsh console "$VM_NAME" ;;
  ssh) vssh "$@" ;;
  push) push ;;
  provision) provision ;;
  sim-install) sim_install ;;
  sim) sim "$@" ;;
  testdata) testdata "$@" ;;
  destroy) destroy ;;
  save) save "$@" ;;
  restore) restore "$@" ;;
  saves) ls "$STATE/saves" 2>/dev/null ;;
  unsave) unsave "$@" ;;
  cold-create) cold_create "$@" ;;
  cold-delete) cold_delete "$@" ;;
  cold-list) cold_list ;;
  plug) plug "$@" ;;
  unplug) unplug "$@" ;;
  fail-disk) fail_disk "$@" ;;
  usb-list) usb_list ;;
  usb-flash) init_state; usb_flash "$@" ;;
  usb-off) usb_off ;;
  go-update) go_file | vssh 'cat > /boot/config/go'; msg "config/go updated on the flash" ;;
  *) sed -n '2,29p' "$0" | sed 's/^# \{0,1\}//' ;;
esac
