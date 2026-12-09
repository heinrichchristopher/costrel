# Testumgebung

Zwei Ebenen, wie im Konzept vorgesehen:

| Zweck | Werkzeug | Befehl |
|---|---|---|
| Lint, Unit-Tests, Planer-Tests gegen Beispiel-Inventare | rootless Podman | `dev/ct.sh all` |
| alles mit echtem Unraid-System: Kernel, udev, XFS, Array, Pools, `shfs`, WebUI, Plugin-Installation, Widget | KVM-VM mit Unraid (Trial auf echtem USB-Stick) | `dev/vm/vm.sh …` |

## Podman

`dev/ct.sh` baut beim ersten Aufruf das Image `localhost/costrel-test` (Ubuntu 24.04 mit bash, php-cli,
jq, rsync, shellcheck, inotify-tools, xfsprogs, nodejs, xmllint) und baut es neu, sobald sich
`dev/test-image/Containerfile` ändert. Der Checkout wird read-only eingehängt und im Container nach
`/work` kopiert; Tests laufen dort als root und dürfen überall schreiben.

```bash
dev/ct.sh lint     # test/lint.sh
dev/ct.sh test     # test/run.sh
dev/ct.sh all      # beides
dev/ct.sh shell    # Shell in einer frischen Kopie
```

Grenze: rootless Podman hat keine Loop-Devices und kein udev. Tests mit echten XFS-Platten laufen in
der VM. (Die Ubuntu-Version von inotify-tools ist 3.22, Unraid 7.4.1 hat 4.26; siehe
`docs/ANNAHMEN.md`, „Weitere Befunde“.)

## Unraid-VM

`dev/vm/vm.sh` verwaltet eine VM `stave-unraid` unter `qemu:///system` (Benutzer in der Gruppe
`libvirt`, kein sudo nötig). Volumes liegen im libvirt-Pool `default` (`/var/lib/libvirt/images`),
alles andere unter `dev/vm/.state/` (nicht in git).

| Teil | Umsetzung |
|---|---|
| Unraid | 7.4.1 aus `releases.unraid.net/json` (SHA-256 geprüft); Version in `dev/vm/local.conf` änderbar (`UNRAID_VERSION=…`) |
| Lizenz | **Trial auf einem echten USB-Stick** (SanDisk Cruzer Pop, an die VM durchgereicht, unten). Ohne Stick: Unraid sperrt QEMUs virtuellen Stick, dann **simuliertes Array** mit `array-sim` (unten) |
| Flash | 4 GiB-Image, MBR + FAT32 `UNRAID`, gebaut in einem Alpine-Container; als **USB-Stick** mit eigener 16-stelliger Hex-Seriennummer (`.state/flash-serial`) → Flash-GUID `46F4-0001-…` |
| Boot | UEFI (OVMF ohne Secure Boot), Unraids `EFI/boot/bootx64.efi` |
| Array | 4 × 10 GiB SATA (`ata-QEMU_HARDDISK_STAVEDISK1…4`), ohne Parity |
| Pools | `minikeg` 4 GiB (LUKS + ZFS, Passphrase `password`), `cache` 4 GiB (XFS) |
| Netz | libvirt-Netz `default` (NAT, 192.168.122.0/24), keine Portweiterleitung; WebUI nur vom PC aus |
| Zugang | root / `password` (setzt `config/go` bei jedem Boot) und SSH-Schlüssel `.state/id_ed25519` |

### Einmalig einrichten

```bash
dev/vm/vm.sh create      # lädt Unraid, baut den Flash, legt Disks an, definiert die VM
dev/vm/vm.sh start       # zeigt die IP; WebUI http://<IP>, root / password
dev/vm/vm.sh usb-flash   # optional, mit echtem Stick: Trial danach in der WebUI anfordern
dev/vm/vm.sh provision   # Array, Pools, Share media (Split-Level 2): per emcmd (Stick) oder array-sim
dev/vm/vm.sh testdata    # Filme/<Filmreihe>/<Film>/…, Serien/<Serie>/Season N/…, Sonderzeichen-Namen
dev/vm/vm.sh stop && dev/vm/vm.sh save real-baseline   # ohne Stick: save baseline
```

### Echter USB-Stick als Flash (Trial)

Mit einem echten Stick bekommt die VM eine normale Trial und betreibt Unraids eigenes emhttpd und
shfs. Der Stick wird per Hersteller-/Produkt-ID durchgereicht (`<hostdev>` in der Domain), Unraid
sieht die echte Seriennummer, die Flash-GUID ist die des Sticks.

```bash
dev/vm/vm.sh usb-list               # Sticks am PC
dev/vm/vm.sh usb-flash [VID:PID]    # LÖSCHT den Stick, schreibt frisches Unraid, bootet die VM davon
dev/vm/vm.sh usb-off                # zurück zur virtuellen Flash (array-sim), z. B. nach Ablauf der Trial
```

- `usb-flash` braucht kein Root am PC: Es reicht den Stick an die laufende VM durch, dort werden
  MBR, FAT32 `UNRAID` und die Unraid-Dateien geschrieben (dieselben Anpassungen wie beim Image:
  `go`, SSH-Schlüssel, serielle Konsole). Gespeichert in `.state/flash-usb` (`vid pid serial`).
- Die Trial fordert man einmal in der WebUI an (braucht Internet über das NAT).
- `vm.sh start` hängt den Stick am PC aus, falls der Desktop ihn eingehängt hat (libvirt nimmt ihn
  sonst unter einem eingehängten Dateisystem weg).
- `save`/`restore` klonen die Disk-Volumes wie bisher und sichern zusätzlich `config/` des Sticks
  als `saves/<name>/flash-config.tar` (über udisks eingehängt, ohne Root). `restore` lässt die
  Schlüsseldatei (`*.key`) stehen.
- Trial: 30 Tage, zweimal um 15 Tage verlängerbar. Danach `usb-off` oder eine Lizenz.

### Array ohne Lizenz (`dev/vm/guest/array-sim`)

Ohne Lizenz startet emhttpd das Array nicht. `array-sim` übernimmt das und startet bei jedem Boot
automatisch (Aufruf in `config/go`):

| Teil | echtes Unraid | in der VM |
|---|---|---|
| Array | emhttpd steuert Unraids md-Treiber (`/proc/mdcmd`) | **derselbe md-Treiber** (GPL, Quelltext in `/usr/src/linux-*-Unraid/drivers/md`), von array-sim mit denselben Befehlen gesteuert (`import`, `start`, `stop`). Zustände wie `NEW_ARRAY`, `DISK_NP_MISSING`, `DISK_WRONG`, `ERROR:TOO_MANY_MISSING_DISKS` sind echt. Eigene Superblock-Datei `/boot/config/stave-dev/super.dat` |
| Array-Disks | `/dev/mdNp1` → `/mnt/diskN` (XFS) | genauso |
| Pools | `/mnt/minikeg` (LUKS + ZFS), `/mnt/cache` | genauso, von array-sim geöffnet bzw. importiert |
| User-Shares | `shfs` (FUSE) → `/mnt/user`, `/mnt/user0` | `mergerfs` (FUSE, Policy `epmfs`). `shfs` und emhttpd sind proprietär und an die Lizenz gebunden, die nutze ich nicht |
| Zustandsdateien | emhttpd schreibt `var.ini`, `disks.ini`, `shares.ini` | array-sim schreibt sie im selben Format, die md-Werte direkt aus `/proc/mdstat`; emhttpd ist währenddessen gestoppt (WebUI läuft weiter) |
| Events | `starting`, `array_started`, `disks_mounted`, `svcs_restarted`, `started` / `stopping…`, `stopped` | dieselben, über `emhttp_event` |

```bash
dev/vm/vm.sh sim status
dev/vm/vm.sh sim stop | start
dev/vm/vm.sh sim errors 2 write   # md simuliert Schreibfehler auf disk2
dev/vm/vm.sh sim spin 2 down      # Spin-Status in disks.ini (+ hdparm -y)
dev/vm/vm.sh sim assign 3 SERIAL  # Slot-Zuweisung wie das Dropdown auf „Main“ (Array gestoppt)
dev/vm/vm.sh sim newconfig        # Tools → New Config (Zuweisungen bleiben)
dev/vm/vm.sh sim format           # „Format“-Knopf für Unmountable-Disks
```

Grenzen: kein echtes `shfs` (Split-Level und Allocation nur angenähert: `Filme/` und `Serien/`
liegen auf jeder Disk, neue Einheiten landen auf der Disk mit dem meisten Platz), keine Docker- und
Samba-Dienste, kein SMART bei virtuellen Disks. inotify auf `shfs`, SMART und echte Hardware prüft
der Preflight auf einem echten Server.

### Preflight in der VM

```bash
dev/vm/preflight-vm.sh [media1] [weitere Optionen]
```

Fährt `preflight/costrel-preflight.sh --hw` in der VM. Die Rückfragen beantwortet das Skript über eine
FIFO (`COSTREL_PF_TTY`), die Cold-Platte steckt es per `plug`/`unplug` ein und aus, erst als USB-Dock,
dann als Hot-Swap-Schacht (den Costrel nicht als Ziel hat). Bericht: `dev/vm/.state/preflight-<Zeit>.tar.gz`.

### Alltag

```bash
dev/vm/vm.sh start | stop | status | ip | console
dev/vm/vm.sh ssh [Befehl]        # root-Shell in der VM
dev/vm/vm.sh push                # Checkout nach /root/costrel in der VM
dev/vm/vm.sh restore real-baseline   # zurück zum gesicherten Stand (VM aus; ohne Stick: baseline)
```

- Nach `restore` kann der erste `vm.sh start` an der Übergabe-Disk hängen bleiben (Zeitüberschreitung);
  `vm.sh status` zeigt, ob die VM trotzdem läuft, sonst `start` noch einmal.
- Nach `restore` ist evtl. das Plugin des vorigen Stands noch im RAM installiert: vor dem Test
  entfernen (`docs/ARCHITECTURE.md`, „Build“, dort auch der Weg, wenn `plugin remove` scheitert).
- `plug NAME` geht erst wieder nach `unplug NAME`: Costrels Abmelden löst die Platte nur in Linux,
  nicht in libvirt.

### Die WebUI-API wie der Browser (HTTP, php-fpm)

`test/apitest.php` treibt `api.php` per PHP-CLI. Was nur php-fpm zeigt (Rechte, Temp-Dateien,
Laufzeit), prüft ein Aufruf über HTTP in der VM: einmal anmelden, dann mit dem CSRF-Token im Feld
**und** im Header `X-Costrel-Csrf` (Unraids `local_prepend.php` entfernt das Feld aus `$_POST`):

```bash
curl -s -c /tmp/cj -d 'username=root&password=password' http://localhost/login
tok=$(sed -n 's/^csrf_token="\(.*\)"$/\1/p' /var/local/emhttp/var.ini)
curl -s -b /tmp/cj 'http://localhost/plugins/costrel/include/api.php?op=status'            # lesen
curl -s -b /tmp/cj -H "X-Costrel-Csrf: $tok" --data 'op=source_add&share=media&depth=2' \
     --data-urlencode "csrf_token=$tok" http://localhost/plugins/costrel/include/api.php    # ändern
```

### Cold-Platten simulieren

```bash
dev/vm/vm.sh cold-create media1 2G   # leeres Volume, Seriennummer STAVE-MEDIA1
dev/vm/vm.sh plug media1 usb         # „ins USB-Dock stecken“  (USB-Hotplug)
dev/vm/vm.sh plug media1 bay         # „in den Hot-Swap-Schacht“ (virtio-scsi-Hotplug)
dev/vm/vm.sh unplug media1           # „herausziehen“
dev/vm/vm.sh cold-list
```

Beides erzeugt echte udev-Ereignisse im Gast. libvirt kann SATA-Disks nicht im laufenden Betrieb
anstecken, deshalb steht virtio-scsi für den Hot-Swap-Schacht. `udevadm monitor` in der VM zeigt die
Ereignisse; `ID_SERIAL` lautet je nach Bus `QEMU_QEMU_HARDDISK_STAVE-MEDIA1-0:0` (USB) bzw.
`0QEMU_QEMU_HARDDISK_STAVE-MEDIA1` (SCSI).

### Ausfall simulieren

Mit dem Stick (echtes emhttpd), die WebUI-Schritte per `emcmd` oder in der WebUI:

```bash
dev/vm/vm.sh stop
dev/vm/vm.sh fail-disk 3              # disk3 wird durch ein leeres Volume mit neuer Seriennummer ersetzt
dev/vm/vm.sh start                    # ERROR:TOO_MANY_MISSING_DISKS – das Array startet nicht
dev/vm/vm.sh ssh 'emcmd "changeDevice=apply&slotId.3=QEMU_HARDDISK_STAVEDISK3R1"'   # DISK_WRONG
dev/vm/vm.sh ssh 'emcmd "cmdInit=Apply&preserveArray=yes&preserveCache=yes"'        # New Config → NEW_ARRAY
dev/vm/vm.sh ssh 'emcmd "cmdStart=Start&startState=NEW_ARRAY&luksKey=$(printf password|base64)"'  # disk3 „Unmountable“
dev/vm/vm.sh ssh 'emcmd "cmdFormat=Format&unmountable_mask=3&confirmFormat=ON"'      # disk3 leer → Restore-Modus
dev/vm/vm.sh stop && dev/vm/vm.sh restore real-baseline   # Übung wiederholen
```

Ohne Stick (`array-sim`): `sim assign 3 STAVEDISK3R1`, `sim start`, `sim newconfig`, `sim start`,
`sim format`, danach `restore baseline`.

Das alte Volume bleibt erhalten (`stave-unraid-disk3.qcow2`), die Ersatzplatte heißt `…-disk3-r1.qcow2`.

### Was die VM nicht zeigt

Ein echtes USB-Dock (Spin-down, sysfs-Abmeldung, SMART, echter Spin-Status) und schlafende Disks:
das prüft `preflight/costrel-preflight.sh --hw` auf einem echten Server.

### Wegräumen

`dev/vm/vm.sh destroy` (fragt nach dem Namen) löscht VM, Volumes und Sicherungen; Download-Cache und
SSH-Schlüssel bleiben in `dev/vm/.state/`.

## Bildschirmfotos für die README

Die Bilder in `docs/images/` (eine Fassung für `README.md` und `README.de.md`, englische Oberfläche,
helles Theme, 1400 px breit: Ausschnitt von der Tab-Leiste bis zum Ende des Tabs, die Kachel allein)
stammen aus der VM mit Demodaten:

```bash
dev/vm/vm.sh cold-create demo1 4G ZL2K4M7Q     # eigene Seriennummer statt STAVE-…, damit der
dev/vm/vm.sh cold-create demo2 4G ZL2K4N1D     # Arbeitstitel nicht in den Bildern steht
# Plugin installieren, locale="" in /boot/config/plugins/dynamix/dynamix.cfg (Englisch)
cat dev/vm/guest/demodata.sh | dev/vm/vm.sh ssh 'cat > /root/demodata.sh && bash /root/demodata.sh'
```

Danach: Quelle `media`, Inventur (`--all`), Überwachung `start --now`, Satz `media-1`…`media-3` je
4 GB planen; `demo1` einstecken, als `media-1` einrichten, Lauf und Prüflauf, ziehen;
`demodata.sh later` (eine Änderung für `media-1`, über `/mnt/user`, damit die Überwachung sie sieht;
`WATCH_QUIET_MIN` dafür kurz auf 1); `demo2` einstecken, als `media-2` einrichten, mit
`virsh blkdeviotune stave-unraid <target> --write-bytes-sec 2500000 --live` drosseln und den Lauf im
Hintergrund starten – währenddessen Übersicht (Ausstehendes aufgeklappt) und Kachel aufnehmen; Drossel
aufheben, nach dem Lauf Quellen & Zuordnung, Wiederherstellung (Probe `disk1`) und Verlauf. Aufnahme
per Headless-Firefox über Marionette (Skripte nur im Scratchpad). Danach `vm.sh stop`,
`vm.sh restore real-baseline`, `vm.sh cold-delete demo1` / `demo2`.
