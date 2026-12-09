# Geprüfte Annahmen

Was Costrel über Unraid annimmt und wie es geprüft wurde. Die Nummern sind die IDs im Bericht des
Preflights (`preflight/costrel-preflight.sh`, `results.tsv`).

Status: ✅ bestätigt · ❌ trifft nicht zu (Costrel richtet sich danach) · ◐ teilweise

Geprüft in der Test-VM (Unraid 7.4.1 als KVM-Gast mit Trial auf einem durchgereichten USB-Stick:
Unraids eigenes emhttpd, md-Treiber und `shfs`, siehe [TESTUMGEBUNG.md](TESTUMGEBUNG.md)) und mit dem
Preflight auf einem echten Server (Unraid 7.4.1, vier Array-Disks ohne Parity, USB-Dock mit UAS).

| Nr. | Annahme | Status | Belegt durch / offen |
|---|---|---|---|
| A1 | Cold-Platten erzeugen udev-Ereignisse beim Ein- und Ausstecken | ✅ | USB-Dock (UAS): `add` für Platte und Partition, nach Abmelden, Ziehen und Einstecken wieder erkannt. Ein Hot-Swap-Schacht ist nicht geprüft |
| A2 | `echo 1 > /sys/block/sdX/device/delete` meldet sauber ab | ✅ | USB-Dock: Gerät weg, zwei `remove`-Ereignisse, kein Syslog-Eintrag von Unraid oder Unassigned Devices |
| A3 | Unassigned Devices hängt eine registrierte Platte nicht automatisch ein | ✅ | UD installiert (`automount_usb="no"`): Platte im Dock nach 20 s nicht eingehängt |
| A4 | `find` über die Array-Disks weckt sie auf | ✅ | Folgt aus A10: schon das Durchlaufen der Ordner für die Watches weckt alle Disks. 2282 Ordner im Share des Servers; das Watch-Limit (524288) reicht weit |
| A5 | Der Array-Zustand ist aus `disks.ini`/`var.ini` ablesbar, auch ohne Parity | ✅ mit Folgen | Disk-Tausch in der VM mit Unraids emhttpd durchgespielt (Fixtures `test/fixtures/unraid-7.4.1/`), md-Logik im Quelltext (`md_unraid.c`, `import_slot()`) nachgelesen, siehe „Disk-Ausfall ohne Parity“ |
| A6 | Ein Plugin kann einen Share `costrel` ohne Export anlegen und gezielt auf `/mnt/diskN/costrel` schreiben | ✅ | VM: Anlegen und Löschen über `emcmd` wie die WebUI (Befehle in ARCHITECTURE.md, Abschnitt 3); Unraid 7.4.1 legt neue Shares ohnehin ohne SMB-/NFS-Export an. Löschen geht nur, wenn der Share leer ist und noch einen Ordner hat. **Achtung:** gleichnamige Dateien auf mehreren Disks zeigt `/mnt/user/costrel` nur einmal, deshalb heißen die Inventarkopien je Disk verschieden und werden nur über `/mnt/diskN` gelesen |
| A7 | Der Split-Level steht in `shares/<share>.cfg` (`shareSplitLevel`) | ✅ | VM und Server. **Eine `.cfg` kann CRLF-Zeilenenden haben**: Parser müssen `\r` entfernen |
| A8 | inotify auf `/mnt/user/<share>` (FUSE) meldet Änderungen über den User-Share, nicht direkt auf `/mnt/diskN` | ◐ | VM und Server (`shfs`): mkdir, Schreiben, Umbenennen, Löschen gemeldet; direktes Schreiben auf `/mnt/diskN` nicht. Offen: Schreiben aus einem Docker-Container und über SMB (Preflight `--docker --smb`) |
| A9 | `inotifywait` ist auf Unraid vorhanden | ✅ | 7.3.6 und 7.4.1: inotify-tools 4.26.0; außerdem perl, php, jq, at, hdparm, smartctl, xfsprogs, sgdisk, parted. Costrel liest inotify trotzdem selbst (Perl), weil `inotifywait` keinen Überlauf meldet (siehe „Weitere Befunde“) |
| A10 | Rekursive Watches beim Array-Start wecken keine schlafende Disk | ❌ | Hängt am Kernel-Cache: Nach einem Neustart weckte `inotifywait -r` alle vier Disks (57 s für 2282 Ordner), nur mit warmem Cache blieb alles still (7 s). Daraus die Startregel, siehe „Watches nur bei laufenden Disks“ |
| A11 | Der Spin-Status in `disks.ini` ist aktuell genug | ✅ | 30 Minuten lang jede Minute gegen `hdparm -C` verglichen: stimmte immer, auch beim Einschlafen und Aufwachen. Manche Pool-Disks melden bei `hdparm -C` oft `unknown`: dort ist `disks.ini` die einzige Quelle |
| A12 | Umbenennungen liefern `MOVED_FROM`/`MOVED_TO` mit gleichem Cookie | ✅ | VM und Server: Paar mit gleichem Cookie für Dateien und Ordner; nach einer Ordner-Umbenennung meldet der rekursive Watch den neuen Pfad (`inotifywait -r` und `costrel-inotify`) |
| A13 | SMART ist im USB-Dock abfragbar | ✅ | Dock mit UAS: `smartctl -d auto` reicht, volle Werte |
| A14 | Unraid läuft als KVM-Gast mit Trial-Lizenz | ❌ / ✅ | Mit QEMUs virtuellem Stick nicht: Unraid sperrt ihn für die Trial. Mit einem echten, durchgereichten Stick ja (`vm.sh usb-flash`). Ohne Stick bleibt `array-sim` |
| A15 | Ein Schnelllauf weckt nur die Array-Disks seiner Einheiten | ◐ | VM: Ein Schnelllauf vergleicht nur die berührten Einheiten, und `costrel-setup list` liest nichts von Array-Disks. Die virtuellen Disks der VM schlafen aber nie. **Offen auf echter Hardware:** mit schlafenden Disks einstecken und `disks.ini`/`hdparm -C` beobachten. Die Pfad-Auflösung über `/mnt/user` kann die oberen Ordner aller Disks lesen, wenn sie nicht im Cache sind (vgl. A10) |

## Disk-Ausfall ohne Parity (A5)

Durchgespielt in der VM mit Unraids emhttpd und im Quelltext `md_unraid.c` nachgelesen:

| Situation | md-Zustand (`var.ini mdState`) | Slot-Status (`disks.ini`) | Array startet? |
|---|---|---|---|
| Normalbetrieb ohne Parity | `STARTED` | Data `DISK_OK`, Parity `DISK_NP_DSBL` | ja; **`mdNumInvalid=2`, `mdNumDisabled=2` sind normal** (die beiden leeren Parity-Slots) |
| Disk liefert Lese-/Schreibfehler im Betrieb | `STARTED` | bleibt **`DISK_OK`**, nur `numErrors` steigt (beim nächsten Start wieder 0) | – |
| Disk fehlt beim Start | `ERROR:TOO_MANY_MISSING_DISKS` | `DISK_NP_MISSING` (`idSb` = alte Kennung) | **nein** (1 fehlend + 2 ungültig > 2) |
| Neue Platte dem Slot zugewiesen | `ERROR:TOO_MANY_MISSING_DISKS` | `DISK_WRONG` (`id` neu, `idSb` alt) | **nein** (emhttpd lehnt `cmdStart` ab) |
| Tools → New Config (Zuordnung behalten) | `NEW_ARRAY` | alle Slots `DISK_NEW`, auch die Pools | – |
| gestartet | `STARTED` | `DISK_OK`, die neue Disk `fsStatus="Unmountable: unsupported or no file system"`, `fsNumUnmountable=1` | ja; **der Share wird schon bedient**, nur ohne die neue Disk |
| nach Format | `STARTED` | `DISK_OK`, die neue Disk leer, `fsNumUnmountable=0` | ja |

Folgen für Costrel:

- Eine ausgefallene Disk wird ohne Parity **nie rot**. Ein Fehlerstatus taugt nicht als Auslöser.
- Fehlt eine Disk, läuft das Array gar nicht; ein Lauf kann dann nichts vom Cold Backup löschen. Die
  Bremse bleibt als zweite Sicherung.
- Schon **vor** dem Formatieren ist das Array gestartet und der Share erreichbar, aber ohne die neue
  Disk. Die Vorprüfung verlangt deshalb jede Disk eingehängt, nicht nur `mdState=STARTED`.
- Gefährlich ist der Zustand **nach** New Config und Format: alles `DISK_OK`, die neue Disk leer.
  Costrel erkennt den Tausch selbst: Die Kennung (`id`) des Slots weicht von der im Array-Inventar
  ab, oder die Disk ist leer, obwohl das Inventar dort Daten verzeichnet. Dann Restore-Modus statt
  Lauf.
- `DISK_NP_MISSING`/`DISK_WRONG` vor der New Config meldet Costrel schon und zeigt bei gestopptem
  Array aus der Flash-Kopie, was auf der Disk lag.
- Steigende `numErrors` ohne Statuswechsel sind das einzige Frühwarnzeichen (zeigt Costrel noch nicht).

## Watches nur bei laufenden Disks (A10)

Ein spätes Setzen der Watches weckt alle Disks des Shares, sobald die Ordnerliste nicht mehr im
Kernel-Cache liegt (nach einem Neustart sicher, sonst je nach Speicherdruck). Daraus folgt:

- `costrel-watch` startet beim Array-Start (Ereignis `disks_mounted`), wenn die Disks ohnehin laufen.
- Ein abgestürzter, neu angelegter oder aktualisierter Dienst startet erst, wenn alle Disks der
  Quellen laufen (Blick in `disks.ini` alle 15 min). Bis dahin gilt das Journal als unvollständig.
  Sofort starten (und wecken) ist ein Knopf, nicht der Standard.
- Ein Plugin-Update ersetzt einen laufenden Dienst nur, wenn sich sein Code geändert hat.
- Das Setzen dauert bei laufenden Disks wenige Sekunden (VM: 1,3 s für 1114 Pfade); Ereignisse in
  diesem Fenster fängt die Inventur beim Array-Start.
- VM: Mit laufendem Dienst stoppte das Array in 5 s (`unmounting_disks` stoppt ihn vorher).

## Weitere Befunde

- **Array-Ereignisse (VM, Unraid 7.4.1):** Beim Stoppen kommen `stopping` (Beginn von cmdStop) →
  `stopping_libvirt` → `stopping_docker` → `stopping_svcs` → `unmounting_disks` → `stopping_array` →
  `stopped`; Costrel hält einen Auftrag bei `stopping` an. `atd` läuft.
- **Cron:** `update_cron` kennt ein Plugin während seiner eigenen Installation noch nicht (wie bei
  Shive); der Eintrag geht deshalb auch über `dynamix/`, eine Minute später reicht die eigene Datei.
- **XFS auf Unraid 7.4.1 (xfsprogs 7.3.0):** `mkfs.xfs` legt standardmäßig `metadir=1`,
  `exchange=1`, `parent=1`, `nrext64=1` an; ältere Kernel können so ein XFS nicht einhängen. „Platte
  einrichten“ formatiert deshalb mit `mkfs.xfs -c options=/usr/share/xfsprogs/mkfs/lts_5.15.conf`,
  lesbar ab Kernel 5.15 (Ubuntu 22.04, gängige Livesysteme).
- **`ID_SERIAL` hängt am Anschluss:** Das UAS-Dock reicht die echte ATA-Kennung durch (`ID_BUS=ata`,
  `ID_SERIAL=<Modell>_<Seriennummer>`, `ID_SERIAL_SHORT=<Seriennummer>`, `ID_WWN`), **ohne** `-0:0`.
  Den Suffix hängen nur einfache USB-Speicher an (QEMU in der VM, ein RDX-Dock). Costrel erkennt eine
  Platte daher an `ID_SERIAL_SHORT` (Rückfall: Seriennummer ohne `-N:N`), nie an `ID_BUS`: USB steht
  nur in `ID_PATH`/`ID_USB_DRIVER`.
- **inotify-tools:** 3.22 (Ubuntu, Testcontainer) und 4.26 (Unraid) geben den Cookie (`%c`)
  hexadezimal aus; er steht nicht in `--help`.
- **`inotifywait` meldet keinen Überlauf** (VM): Es gibt nur Ereignisse seiner Maske aus, und
  `IN_Q_OVERFLOW` gehört nie dazu. Mit `fs.inotify.max_queued_events` = 8 und angehaltenem Leser kamen
  695 von 1500 Ereignissen an, ohne Hinweis. Costrel liest inotify deshalb selbst (`costrel-inotify`,
  Perl mit festen x86_64-Syscall-Nummern; Unraids Perl hat kein `syscall.ph`); ein Überlauf wird
  gemeldet, und das Journal gilt ab da neu. Standard auf Unraid: `max_queued_events` 16384.
- **Dateien in einem neuen Ordner** (VM, `cp -r`): Wird eine Datei geschlossen, bevor der Watch des
  neuen Ordners steht, kommt für sie kein `CLOSE_WRITE`; beim ersten Einlesen des Ordners war sie erst
  halb geschrieben. Costrel liest neue Ordner nach, bis sie 10 s ruhig sind.
- **Umbenennungen per rsync:** rsyncs Temp-Datei → Endname kommt als `MOVED_FROM`/`MOVED_TO`-Paar und
  wird im Journal ein Umzug.
- **Einheiten auf dem Server** (Preflight `--scan`): 438 Einheiten bei Split-Level 2, jede auf genau
  einer Disk; die erste Ebene hatte vier verschiedene Ordner. Die Einheiten-Logik nimmt keine festen
  Namen der ersten Ebene an.
- **Leere Werte:** `disks.ini` kann leere Werte (`""`) enthalten; Parser müssen leere Felder
  vertragen.
- **Read-only-Mount:** Ein `mount -o ro` eines sauberen XFS schreibt trotzdem 5 Bytes des Superblocks
  (LSN, CRC); Datenblöcke bleiben unberührt.
