# Preflight auf einem echten Unraid-Server

`costrel-preflight.sh` prüft die Annahmen aus `docs/ANNAHMEN.md` auf einem echten Server und
schreibt einen Bericht. Es ändert keine Unraid-Einstellung und schreibt nie auf eine Cold-Platte.

## Übertragen und starten

```bash
scp preflight/costrel-preflight.sh root@<server>:/tmp/
ssh root@<server>
bash /tmp/costrel-preflight.sh            # passiv + inotify-Test, ca. 30 s
```

Am Ende steht der Pfad des Berichts, z. B. `/tmp/costrel-preflight-20261201-2030.tar.gz`. Den bitte
zurück auf den PC holen (`scp root@<server>:/tmp/costrel-preflight-*.tar.gz .`); daraus lassen sich
auch Test-Fixtures gewinnen.

## Läufe

| Lauf | Wann | Was |
|---|---|---|
| `bash costrel-preflight.sh` | jederzeit | Version, Werkzeuge, Array-Zustand (var.ini/disks.ini), Share-Konfiguration, Pools, Unassigned Devices, Spin-Status, inotify-Test (legt `/mnt/user/media/.costrel-preflight-…` an und löscht ihn wieder) |
| `… --docker --smb` | jederzeit | inotify zusätzlich mit Container- und SMB-Kopie (SMB: Datei per Explorer in den angezeigten Ordner kopieren) |
| `… --mover` | nur wenn `media` einen Cache nutzt | schreibt eine Datei, du startest den Mover, das Skript schaut, ob Ereignisse kommen |
| `… --watch-cost --no-write` | wenn **alle Disks schlafen** | setzt rekursive Watches auf `/mnt/user/media` und prüft, ob dabei Disks anlaufen (A10), zählt die Ordner (A4) |
| `… --spin-watch 30 --no-write` | nebenbei | vergleicht 30 min lang jede Minute disks.ini mit `hdparm -C` (A11) |
| `… --scan --no-write` | jederzeit | Einheiten (Ordner auf Split-Level-Tiefe) pro Array-Disk; meldet Einheiten auf mehreren Disks. Nur laufende Disks, mit `--wake` alle |
| `… --hw --no-write` | mit einer Cold-Platte zur Hand | interaktiv: einstecken (USB-Dock oder Hot-Swap-Schacht), udev-Ereignisse, `ID_SERIAL`, Auto-Mount durch UD, SMART (auto/sat/scsi), `hdparm -y`, nach Rückfrage `echo 1 > /sys/block/sdX/device/delete`, herausziehen, wieder einstecken |

Beim `--hw`-Test eignet sich jede Cold-Platte (z. B. media1): Es wird nur gelesen, schlafen gelegt
und abgemeldet. Array-, Pool- und Flash-Geräte lehnt das Skript ab.

## Ergebnis

`report.txt` (alles, was am Bildschirm stand), `results.tsv` (Annahme, Status, Text) und `raw/`
(var.ini, disks.ini, shares.ini, Share-cfg, udev-Eigenschaften, SMART, inotify-Ereignisse, Syslog
während des Laufs). Status: `OK` · `ABWEICHUNG` (Annahme trifft nicht zu) · `WARN` · `INFO` ·
`OFFEN` (nicht geprüft).
