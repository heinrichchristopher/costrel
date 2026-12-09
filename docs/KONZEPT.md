# Costrel – Konzept (Cold Backup eines Unraid-Arrays auf USB-Platten)

Dieses Dokument legt fest, wie Costrel sich verhält, und beschreibt den gebauten Stand. Was noch
fehlt, steht unter „Offene Punkte“. Wie der Code das umsetzt, steht in
[ARCHITECTURE.md](ARCHITECTURE.md) (Englisch). Welche Annahmen über Unraid geprüft sind, steht in
[ANNAHMEN.md](ANNAHMEN.md).

## Ziel

Costrel ist für genau **ein** Szenario gebaut: Eine Array-Disk ohne Parity fällt aus und wird
getauscht. Danach beantwortet Costrel:

1. Was lag auf der ausgefallenen Disk?
2. Was davon liegt auf welcher Cold-Platte?
3. Was war nie im Cold Backup (seit dem letzten Lauf neu)?

Anschließend führt Costrel durch den Restore, eine Cold-Platte nach der anderen.

**Nicht-Ziele:** Verschlüsselung, Versionierung, Schutz vor Diebstahl, ZFS. Dafür gibt es Shive und
Shive RDX. Costrel ist bewusst simpel: XFS, Klartext, an jedem Linux lesbar.

Optik und Bedienung lehnen sich an Shive an, vor allem an das RDX-Modul: Statusleiste,
Karten-Kacheln, Dashboard-Kachel, Verlauf & Logs. Wie bei Shive gilt: **Im Code ist nichts fest
eingebaut**, also keine Share-Namen, Disk-Namen oder Pfade. Die Beispiele (Share `media` mit Tiefe 2,
Cold-Platten media1–3, Pool `minikeg`) stammen von einem echten Server.

## Entscheidungen

| Thema | Entscheidung |
|---|---|
| Plugin | eigenständig, nicht Teil von Shive (Shive ist ZFS-zentriert, Costrel arbeitet mit dem XFS-Array); CSS, i18n und Kachel-Code stammen aus Shive |
| Unraid-Version | ab 7.4 (getestet mit 7.4.1); lockern erst, wenn ältere Versionen getestet sind |
| Dateisystem der Cold-Platten | GPT, eine Partition, XFS mit Kompatibilitätsprofil `lts_5.15` (lesbar ab Kernel 5.15; Unraids Standard nutzt Funktionen, die ältere Kernel nicht einhängen), keine Verschlüsselung |
| Engine | rsync `-aAXH`, angefangene Dateien in `.costrel-partial` auf der Cold-Platte; SELinux-Labels (`security.selinux`) werden nicht übertragen |
| Start beim Einstecken | wie bei Shive RDX: automatisch, in der WebUI abschaltbar |
| Quellen | frei wählbar (ein oder mehrere Shares), jede mit eigener Tiefe, eigenem Set und eigenen Ausschlüssen; eine Cold-Platte gehört zu genau einer Quelle |
| Layout auf der Cold-Platte | volle Pfade ab Share-Wurzel: `/<share>/<Kategorie>/<Titel>` |
| Zuordnung | Ordner auf einstellbarer Tiefe → genau eine Cold-Platte; Vorschlag = Split-Level des Shares |
| Array-Inventar | eine vollständige Kopie auf **jeder** Array-Disk (eigener Share `costrel`, ohne Export) plus auf dem Flash. Kein Pool nötig: Vor einer New Config sind Pools ohnehin nicht eingehängt, der Flash schon |
| Cold-Inventar | auf der Cold-Platte selbst plus auf dem Flash |
| Überwachung | inotify auf dem User-Share, Journal im RAM mit Sicherung auf dem Flash, „ausstehend“ pro Cold-Platte. **Für keine Prüfung läuft eine Platte an** |
| Restore-Ziel | direkt die ersetzte Disk (`/mnt/diskN/<share>`), wahlweise `/mnt/user` |
| Hosting | öffentlich auf GitHub (`heinrichchristopher/costrel`), Lizenz MIT; Releases baut der Release-Workflow wie bei Shive |

## Begriffe

| Begriff | Bedeutung |
|---|---|
| **Quelle** | ein Unraid-Share auf dem Array, z. B. `media` |
| **Cold-Platte** | eine registrierte externe Platte im USB-Dock (deutsche Oberfläche: „Sicherung“) |
| **Set** | alle Cold-Platten einer Quelle, z. B. media1–3 für `media` |
| **Einheit** | ein Ordner auf der Zuordnungstiefe, z. B. `Filme/Alien Filmreihe` |
| **Array-Inventar** | Dateiliste aller Array-Disks, eine Generation je Änderung |
| **Cold-Inventar** | Dateiliste einer Cold-Platte, nach jedem Lauf erzeugt |
| **Journal** | was die Überwachung seit den Inventuren gesehen hat |

## Cold-Platten

### Identität

- **Seriennummer** (`ID_SERIAL_SHORT`, Rückfall: `ID_SERIAL` ohne Suffix `-N:N`). Damit erkennt
  Costrel die Platte, egal an welchem Port oder Dock. `ID_BUS` wird nicht ausgewertet: Ein UAS-Dock
  meldet `ata`, nicht `usb` (ANNAHMEN A1, „Weitere Befunde“).
- **XFS-UUID** zur Gegenprobe.
- **Markerdatei** `/.costrel/disk.json` (Costrel-ID, Label, Quelle). Costrel-ID: 6-stellig hex, nie
  wiederverwendet, wie bei Shive.

Eine Platte gilt nur als „diese Cold-Platte“, wenn alle drei übereinstimmen.

### Anschluss

Angeschlossen wird über ein USB-Dock. Die udev-Regel ist allgemein (jede neue Block-Disk); ob es
eine Cold-Platte ist, entscheidet Costrel an der Seriennummer, also braucht eine neue Platte keine
neue Regel. Weil die Platte registriert wird und nicht das Dock, ginge ein SATA-Hot-Swap-Schacht
technisch genauso; das ist aber ungetestet und kein Ziel.

### Schutzregeln für „Platte einrichten“

- Angeboten werden nur **USB-Platten**. Nie angeboten werden Disks, die emhttpd kennt (Array, Pools,
  Flash; Abgleich mit `disks.ini`), die Boot-Disk, eingehängte oder anderweitig belegte Platten
  (LUKS, md, dm, Swap), Platten ohne brauchbare Seriennummer oder unter 1 GB und aktive Cold-Platten.
- **Ein in Shive registriertes RDX-Dock wird nie angeboten** (`DOCK_SERIAL`/`DOCK_BYID` aus Shives
  `rdx.cfg`), auch wenn RDX in Shive ausgeschaltet ist: Ein leeres Medium darin gehört Shive.
- Formatiert wird nur eine leere Platte (keine Partitionstabelle, keine Signaturen) oder eine
  eigene, ausgemusterte Cold-Platte (gleiche Seriennummer). Bestätigt wird immer durch Eintippen
  des Labels.
- Unassigned Devices darf die Platten nicht automatisch einhängen. Ein Auftrag auf eine
  eingehängte Platte wird abgewiesen.

### Mount

Unter `/mnt/addons/costrel/<label>`: beschreibbar für den Lauf, read-only für Prüflauf und Restore.

### Inhalt der Platte

```
/
├─ COSTREL-INHALT.txt         Einheiten mit Größe, Datum des letzten Laufs – für Menschen
├─ LIESMICH.txt               Was ist das, wie liest man es ohne Unraid
├─ .costrel/
│   ├─ disk.json              Identität
│   └─ manifest.tsv.gz        Datei-Manifest (Cold-Inventar): Pfad, Größe, mtime
└─ media/
    ├─ Filme/Alien Filmreihe/…
    └─ Serien/…
```

## Zuordnung

- **Einheit = Ordner auf Tiefe N** pro Quelle. Lose Dateien oberhalb von N bilden pro Ordner eine
  eigene Einheit `<Ordner>/(Dateien)` und werden wie jede Einheit zugeordnet.
- **Tiefe = Split-Level:** Costrel liest den Split-Level des Shares (`/boot/config/shares/<share>.cfg`)
  und schlägt ihn als Tiefe vor. Mit Split-Level 2:
  ```
  /media/Filme/<Filmreihe>/<Film>/<Film>.mkv      → Einheit: Filme/<Filmreihe>
  /media/Serien/<Serie>/Season 1/Folge 1.mkv      → Einheit: Serien/<Serie>
  ```
  Folge: **Jede Einheit liegt komplett auf genau einer Array-Disk und auf genau einer Cold-Platte.**
  Der Restore-Plan zeigt Filmreihen und Serien statt Einzeldateien. Liegt eine Einheit trotzdem auf
  mehreren Array-Disks, ordnet der Lauf sie hinter die Einheiten einzelner Disks (Abschnitt
  „Backup-Lauf“).
- **Erstzuordnung und neue Einheiten:** First-Fit in Set-Reihenfolge. Die Einheiten werden nach Pfad
  sortiert, ohne Groß-/Kleinschreibung und mit Zahlen in natürlicher Reihenfolge. Gerechnet wird mit
  der belegten Größe (wie `du`) gegen den freien Platz des frisch formatierten XFS; der Puffer
  bezieht sich auf die Größe des Dateisystems. Bestehende Zuordnungen bleiben stabil, alphabetische
  Bereiche („media1: Filme A–I“) bleiben dadurch weitgehend erhalten. Zugeordnet wird, sobald die
  Überwachung eine neue Einheit meldet (spätestens bei der nächsten Inventur), **nicht erst beim
  Einstecken**. Sonst hinge die Verteilung davon ab, welche Platte zufällig zuerst steckt.
- **Puffer (Standard 7,5 %) ist für Wachstum reserviert:** Neue Einheiten werden nur bis zur
  Puffergrenze verteilt. Eine wachsende Einheit (neuer Film, neue Staffel) darf den Puffer ihrer
  Platte nutzen.
- **Harte Grenze 98 %:** Wächst die Belegung einer Platte darüber, ziehen Einheiten um, die am
  stärksten gewachsenen zuerst, auf die erste Platte mit Platz unter ihrer Puffergrenze. Wie bei
  Shive RDX bleibt die alte Kopie, bis die neue geschrieben ist. Über 98 % schreibt Costrel nie.
- **Set voll:** Passt eine neue Einheit auf keine Platte unter die Puffergrenze, oder findet ein
  Umzug kein Ziel, gilt die Einheit als **ungeschützt**: rote Ampel, und die Zuordnung sagt, dass das
  Set eine weitere Platte braucht. Eine neue Platte kommt ans Ende des Sets (erst geplant, dann über
  „Platte einrichten“) und nimmt die wartenden Einheiten und Umzüge auf.
- **Geplante Platten:** Ein Set lässt sich vorab mit Platzhaltern planen (Label und Größe, z. B.
  „media1, 8 TB“). Die Zuordnung rechnet damit wie mit echten Platten (mit dem freien Platz, den
  XFS auf dieser Größe lassen wird). „Platte einrichten“ macht aus dem Platzhalter die echte Platte;
  maßgeblich ist dann ihr tatsächlicher freier Platz. Planen und Einrichten gehen erst, wenn das
  Array-Inventar jede eingehängte Array-Disk kennt, sonst verteilte die Zuordnung schief.
- Die Tabelle lässt sich in der WebUI ansehen, filtern und von Hand ändern: Einheit verschieben,
  eine Ebene tiefer teilen, wieder zusammenführen.

## Überwachung (ausstehende Änderungen)

Costrel merkt sich laufend, was in der Quelle dazukommt, sich ändert oder verschwindet, und zeigt es
pro Cold-Platte als **ausstehend** an. **Für keine Prüfung muss eine Platte anlaufen**, weder eine
Array-Disk noch eine Cold-Platte.

### So funktioniert es

- **Ereignisse statt Scannen:** Ein Dienst (`costrel-watch`) beobachtet `/mnt/user/<share>` per
  inotify, rekursiv. Er liest inotify selbst (`costrel-inotify`), weil `inotifywait` einen
  Ereignis-Überlauf stillschweigend verschluckt. Der Kernel meldet neue Dateien, Verschiebungen und
  Löschungen, wenn sie passieren; dafür wird nichts von einer Platte gelesen.
- **Startregel:** Die Watches werden beim Array-Start gesetzt, wenn die Disks ohnehin laufen. Später
  gesetzte Watches wecken alle Disks des Shares, sobald die Ordnerliste nicht mehr im Kernel-Cache
  liegt (ANNAHMEN A10). Ein abgestürzter, neu angelegter oder aktualisierter Dienst startet deshalb
  erst, wenn alle Disks der Quelle laufen (Blick in `disks.ini` alle 15 min); bis dahin ist das
  Journal „unvollständig“. Ein Plugin-Update ersetzt einen laufenden Dienst nur, wenn sich sein Code
  geändert hat.
- **Erfasst werden** `CLOSE_WRITE`, `MOVED_FROM`/`MOVED_TO`, `CREATE` (Ordner) und `DELETE`. Die Größe
  kommt per `stat` direkt nach dem Schreiben, solange die Datei im Page-Cache liegt. Einen neuen
  Ordner liest Costrel ein und wiederholt das, bis er 10 s lang unverändert ist: Dateien, die fertig
  sind, bevor der Watch des neuen Ordners steht, melden sich sonst nie.
- **Start und Stopp mit dem Array:** Das Ereignis `disks_mounted` startet den Dienst,
  `unmounting_disks` stoppt ihn vor dem Aushängen (Journal auf den Flash). Ohne Ereignis merkt der
  Dienst den Array-Stopp selbst und endet.
- **Verdichtung pro Einheit:** Eine Einheit zählt erst als ausstehend, wenn sie eine Weile ruhig war
  (Standard 10 min). So tauchen halbfertige Kopien nicht als „neu, 2 GB“ auf.
- **Sofort zugeordnet:** Eine neue Einheit bekommt per First-Fit direkt ihre Cold-Platte.
- **Journal:** im RAM (`/var/local/costrel/`), auf den Flash nur bei Änderung, höchstens stündlich,
  und beim Stoppen. Nach einem unsauberen Neustart fehlt höchstens eine Stunde; das Journal gilt dann
  als unvollständig, und die nächste Inventur gleicht ab. Ein Überlauf oder mehr als 100 000 Pfade
  machen es ebenso unvollständig.
- **Abhaken:** Nach einem vollständigen Lauf einer Cold-Platte verschwinden ihre ausstehenden Einträge.
- **Vor der ersten Sicherung:** Das Journal zählt erst ab dem ersten vollständigen Lauf einer
  Cold-Platte (eine Platte ohne ihn kopiert ohnehin alles). Davor zeigt die WebUI die Überwachung
  grau („bereit“ oder „wartet“, mit Grund), nicht als Warnung.

### Lücken und wie Costrel sie schließt

| Lücke | Abhilfe |
|---|---|
| Schreibzugriffe am User-Share vorbei (Container mit `/mnt/diskN/…` oder Pool-Pfad) | die nächste Inventur der Disk; der nächste volle Lauf bzw. der Prüflauf |
| Ereignis-Überlauf, Dienst war aus (Neustart, Array gestoppt) | Journal gilt als „unvollständig“ (gelb), der nächste Lauf vergleicht alle Einheiten, die nächste Inventur gleicht ab |
| Watch-Limit | Costrel hebt `fs.inotify.max_user_watches` passend zur Ordnerzahl an |

Der Mover braucht keine Sonderbehandlung: Er verschiebt nur zwischen Cache und Array, die Datei war
beim Schreiben über den User-Share schon gemeldet.

### Inventur ohne Aufwecken

Die Inventur (Array-Inventar, siehe „Inventare“) läuft **opportunistisch pro Disk**: Alle 15 Minuten
liest Costrel den Spin-Status aus `disks.ini` und inventarisiert eine Disk nur, wenn sie ohnehin
läuft und ihr Scan älter als 24 h ist. Dazu kommen der Array-Start und der Knopf. Ist der Scan einer
Disk älter als 14 Tage, gibt es eine Warnung. Schlafende Disks zu wecken ist eine Option, nie der
Standard.

**Erstinventur:** Beim Anlegen einer Quelle liest Costrel nur die Disks, die laufen. Fehlt danach
eine Disk (sie schlief), ist das Inventar **unvollständig**: Die WebUI nennt die Disks, ein Dialog
bietet an, alle Array-Disks einmal zu lesen, und der Chip „Inventar“ der Übersicht tut dasselbe
jederzeit („Laufende Disks“ oder „Alle Disks“). Der Knopf startet erst die Überwachung, dann das
Inventar, damit das Journal die Scans abdeckt, und meldet am Ende, was gelesen wurde.

### Schnelllauf

Ist das Journal vollständig, vergleicht der Lauf nur die Einheiten, in denen das Journal seit dem
letzten vollständigen Lauf der Platte etwas gesehen hat, dazu die Einheiten, die neu auf die Platte
kommen oder umbenannt werden. Es laufen also nur die Array-Disks an, auf denen diese Einheiten
liegen. Ein voller Vergleich aller Einheiten läuft, wenn das Journal unvollständig ist, auf
Knopfdruck und regelmäßig (Standard: jeder 5. Lauf).

Einheiten, die neu auf die Platte kommen (der erste Lauf, eine neu zugeordnete Einheit, ein Umzug),
vergleicht der Lauf nicht vorab, sondern direkt vor ihrer Kopie: Die Bremse zählt sie ohnehin nicht.
So wacht beim ersten Lauf jede Array-Disk erst auf, wenn ihre Einheiten an der Reihe sind.

### Nutzen für den Restore

Das Journal weiß auch, was **nach** der letzten Inventur dazukam, umbenannt oder gelöscht wurde.
Fehlt eine solche Datei nach einem Ausfall, steht sie im Restore-Plan („nach der Inventur
hinzugekommen“) und bleibt nicht unsichtbar.

## Backup-Lauf

```
Einstecken ─► udev ─► at ─► costrel-run
  Vorprüfung: bekannte Platte (Seriennummer, UUID, Markerdatei)? Array gestartet? ALLE Array-Disks
              eingehängt und gesund? Kennung jeder Disk wie im Array-Inventar? keine Disk leer,
              wo das Inventar Daten kennt? Quelle nicht leer? kein Restore-Modus?
  frische Inventur der laufenden Disks ─► Zuordnung ─► mount
  Umbenennungen per mv ─► Probeläufe ─► Bremse ─► Löschungen ─► je Einheit Platzprognose + rsync
  Cold-Inventar + COSTREL-INHALT.txt schreiben ─► umount ─► schlafen legen ─► abmelden ─► „kann raus“
```

**Reihenfolge der Einheiten:** Der Lauf kopiert Array-Disk für Array-Disk (laut neuestem
Array-Inventar, disk1 vor disk2 … disk10), innerhalb einer Disk nach Namen; Einheiten auf mehreren
Disks und solche, die das Inventar nicht kennt, kommen danach. So läuft jede Disk für ihren Block
einmal an, statt in einem langen Lauf (der erste einer Platte: Terabytes über USB) zwischen ihren
Einheiten einzuschlafen und wieder anzulaufen. Der Prüflauf geht in derselben Reihenfolge. Was auf
welche Cold-Platte kommt, ändert das nicht.

### Kritischer Punkt: kein Lauf bei fehlender Array-Disk

Ohne Parity fehlen nach einem Ausfall die Dateien der toten Disk einfach in `/mnt/user/<share>`. Ein
Lauf mit `--delete` würde sie dann **auch vom Cold Backup löschen**. Deshalb gilt:

1. Ist eine Array-Disk fehlend, nicht eingehängt, durch eine andere ersetzt oder leer, obwohl das
   Inventar dort Daten kennt, **startet kein Lauf** (und keine Inventur). Stattdessen meldet Costrel
   den Zustand und bietet den Restore an. Ohne Parity wird eine ausgefallene Disk nie rot: Costrel
   erkennt den Tausch an Unraids Zuständen und an der Kennung je Slot (ANNAHMEN A5).
2. Unabhängig davon greift die **Bremse**: Würde ein Lauf mehr als 2 % der Dateien oder 5 % der
   Datenmenge einer Platte löschen oder überschreiben, wird diese Platte nicht beschrieben.
   Überschreiben zählt mit, weil die alte Fassung danach im Cold Backup genauso verloren ist (z. B.
   wenn Dateien verschlüsselt werden). „Einmalig freigeben“ geht in der WebUI. Eine leere Platte und
   Einheiten, die neu auf die Platte kommen, werden nie gebremst.

### Löschregeln

Was ein Lauf auf der Cold-Platte löscht:

| Fall | Beispiel | Regel |
|---|---|---|
| Datei in einer Einheit gelöscht | Film durch eine bessere Fassung ersetzt | wird im nächsten Lauf mitgelöscht, zählt für die Bremse |
| **Ganze Einheit gelöscht** | Filmreihe oder Serie aus dem Share entfernt | **Frist 30 Tage** (einstellbar, 0 = sofort spiegeln): bleibt auf der Cold-Platte und zählt für die Belegung; nach Ablauf löscht der nächste Lauf. Schützt vor versehentlichem Löschen (Sonarr/Radarr, Verklicken), das unter der Bremse bliebe. Keine Versionierung: Es gibt immer nur eine Fassung |
| Umbenannt | „Alien Filmreihe“ → „Alien Collection“ | `mv` auf der Cold-Platte, kein Löschen (siehe „Randfälle“) |
| Umzug | Serie wandert von media1 auf media3 | alte Kopie bleibt, bis die neue vollständig geschrieben ist; danach löscht der nächste Lauf der alten Platte sie |
| Datei wandert in eine Einheit einer anderen Platte | Film in eine andere Filmreihe verschoben | die Kopie hier bleibt, bis die andere Platte den Film hat |
| Ausgeschlossen | neues Ausschlussmuster | zählt wie gelöscht (Bremse, bei ganzen Einheiten die Frist) |
| Unbekannte Dateien | Ordner auf der Cold-Platte, den keine Einheit dieser Platte erklärt | nur melden, nie löschen |

Erkannte Umbenennungen und Umzüge zählen nicht für die Bremse. Bei der Wiederherstellung wird nie
gelöscht.

### Unterbrechen und fortsetzen

- Ein Lauf arbeitet Einheit für Einheit. Wird er unterbrochen (Anhalten, Array gestoppt, Neustart),
  macht der nächste Lauf dort weiter; rsync setzt angefangene Dateien aus `.costrel-partial` fort.
- **Anhalten** in der WebUI beendet die laufende Kopie sofort und sauber (die angefangene Datei
  bleibt erhalten), hängt aus, legt die Platte schlafen und meldet sie ab. Ein Array-Stopp hält einen
  Lauf, Prüflauf oder Restore genauso an.
- **Eine Platte, ein Array:** Stecken zwei Platten gleichzeitig, laufen ihre Aufträge nacheinander
  über eine Warteschlange. Aus demselben Grund gehört das Array während eines Laufs, Prüflaufs oder
  Restores diesem Auftrag allein: Eine laufende Inventur wird erst abgewartet, und bis zum Ende
  startet keine (auch nicht ihre Kopien in den Share `costrel`); die nächste Cron-Runde holt sie nach.

### Nach dem Lauf

- `sync`, `umount`, `hdparm -y`, danach `echo 1 > /sys/block/sdX/device/delete`. Im USB-Dock geprüft:
  sauber, ohne Meldung von Unraid oder Unassigned Devices.
- Unraid-Benachrichtigung „media2 fertig, kann entnommen werden“.
- Bei Bremse, Platzmangel oder Fehler wird die Platte ausgehängt, bleibt aber angemeldet, und es
  kommt ein Alert. Gleiche Philosophie wie bei RDX.
- **Auswerfen:** Steckt eine Platte ohne Auftrag im Dock (Start beim Einstecken aus, nach einem
  Fehler, nur nachgesehen), legt der Knopf „Auswerfen“ sie schlafen und meldet sie ab wie am Ende
  eines Laufs. Nie automatisch nach einer Wartezeit: Costrel nimmt keine Platte weg, während man
  noch überlegt oder nach einem Fehler nachsieht.

## Prüflauf (Verifikation)

- `rsync -n --checksum` pro Einheit, fortsetzbar (Zustand pro Einheit), Array-Disk für Array-Disk
  wie der Lauf; die Cold-Platte ist read-only eingehängt.
- **Auslösen:** per Knopf, oder automatisch nach dem Lauf beim Einstecken, wenn der letzte
  vollständige Prüflauf älter als X Tage ist (Standard: aus). Dauer bei 8 TB grob ein halber Tag.
- Was nur noch nicht gesichert ist (auf dem Array neu, mit anderer Größe oder mtime geändert, dort
  gelöscht), ist keine Abweichung, sondern „ausstehend“. Eine **Abweichung** ist eine Datei mit
  gleicher Größe und mtime auf beiden Seiten, aber anderem Inhalt. Welche Seite recht hat, ist offen:
  XFS hat keine Datenprüfsummen, Bitfäule kann auf beiden Seiten sitzen. Costrel überschreibt deshalb
  nie, sondern listet die Dateien mit Größe und mtime beider Seiten. Ein normaler Lauf trägt stille
  Bitfäule vom Array nicht weiter, weil rsync nur bei geänderter Größe oder mtime kopiert.
- Ergebnis pro Platte: „zuletzt geprüft am …“, Zahl der Abweichungen (rote Ampel);
  `costrel-verify show` listet sie.
- **Verwerfen:** Ein angehaltener oder laufender Prüflauf lässt sich verwerfen. Der Fortschritt geht,
  der nächste Prüflauf beginnt von vorn; der letzte vollständige Prüflauf und gefundene Abweichungen
  bleiben.

## Inventare

### Array-Inventar

- **Inhalt:** je Slot die Kennung der Disk (Seriennummer), Scan-Zeit, Dateizahl, Belegung; je Datei
  Slot, Share, Pfad, Größe, mtime, belegte Bytes. Eine neue Generation entsteht nur, wenn sich etwas
  geändert hat.
- **Wann:** opportunistisch pro Disk (siehe „Inventur ohne Aufwecken“). Zwischen zwei Inventuren hält
  das Journal den Stand aktuell.
- **Wo:**
  - **auf jeder Array-Disk** eine vollständige Kopie (Inventar *aller* Disks) unter
    `/mnt/diskN/costrel/inventory/`, aufbewahrt 7 tägliche und 4 wöchentliche Generationen. Egal
    welche Disk stirbt, die übrigen haben die Liste noch. Dafür legt Costrel mit der ersten Quelle
    einen eigenen Share `costrel` an (nur Array-Disks, ohne SMB und NFS): Unraid macht aus jedem
    Ordner der obersten Ebene einen Share, deshalb ein sauber konfigurierter Share statt eines losen
    Ordners. Geschrieben wird eine Disk-Kopie nur, wenn die Disk ohnehin läuft. Gelesen und
    geschrieben wird immer über `/mnt/diskN/costrel`, nie über `/mnt/user/costrel`: Dort zeigt
    Unraid gleichnamige Dateien mehrerer Disks nur einmal (ANNAHMEN A6). Mit der **letzten Quelle**
    verschwindet der Share wieder; fremde Dateien darin löscht Costrel nicht, der Share bleibt dann.
  - **auf dem Flash** die neuesten drei Generationen (gepackt, wenige MB). Nur der Flash ist auch bei
    gestopptem Array lesbar, also schon vor der New Config nach einem Ausfall.
- **Welche Kopie zählt:** die neueste vollständig lesbare Generation unter Flash und eingehängten
  Array-Disks (im Normalbetrieb nur Flash und laufende Disks, um keine zu wecken).
- **Nie ein Inventar einer zweifelhaften Disk:** Inventur und Lauf weigern sich, solange die
  Array-Prüfung nicht in Ordnung ist. Sonst schriebe ein Scan der leeren Ersatzdisk „dort liegt
  nichts“ und verdrängte, was das Inventar über die ausgefallene Disk weiß.
- **Was fehlt nach einem Ausfall:** Verlust = alles, was Costrel kennt (neuestes Inventar plus
  Journal: Zugänge, Umbenennungen, Löschungen), minus dem, was heute in `/mnt/user/<share>` liegt
  (Pools eingeschlossen). Die Disk, auf der es zuletzt lag, zeigt der Plan zur Orientierung; fehlt
  etwas von einer Disk, die nicht ausgefallen ist, heißt es „unklar“ (wohl absichtlich gelöscht)
  und wird nicht zurückgeholt. So fehlt auch eine Einheit nicht, die nach der letzten Inventur auf
  die tote Disk verschoben wurde (z. B. mit unBALANCE), und eine absichtlich geleerte Disk löst
  keinen Alarm aus.

### Cold-Inventar

Wird nach jedem Lauf aus der Platte selbst erzeugt (Scan vor und nach dem Kopieren). Es liegt auf der
Platte (`/.costrel/manifest.tsv.gz` + `COSTREL-INHALT.txt`) und als Kopie auf dem Flash.

### Was passiert, wenn Inventare verloren gehen?

**Daten gehen nie verloren, nur Genauigkeit und Bequemlichkeit.** Die Inventare sind Wegweiser.

| Verloren | Folge |
|---|---|
| Cold-Inventar auf dem Flash oder auf der Platte | keine: Der nächste Lauf scannt die Platte und schreibt beide neu |
| Array-Inventar auf einzelnen Disks oder dem Flash | keine: Es zählt die neueste lesbare Kopie |
| **Array-Inventar überall** (Flash und alle überlebenden Array-Disks) | Costrel weiß nicht mehr exakt, was auf der toten Disk lag; ein Abgleich Cold-Inventar gegen `/mnt/user` fehlt noch („Offene Punkte“) |

Eine einzelne Kopie auf dem Array wäre wertlos, denn sie könnte ausgerechnet auf der Disk liegen, die
gerade gestorben ist. Darum liegt das Array-Inventar auf **jeder** Array-Disk und auf dem Flash.

## Restore-Assistent

1. **Auslöser:** Costrel erkennt den Ausfall an Unraids Zuständen: `DISK_NP_MISSING` (Disk fehlt,
   Array startet nicht), `DISK_WRONG` (neue Disk zugewiesen), `NEW_ARRAY` (nach New Config), an einer
   Kennung, die nicht zum Inventar passt, oder an einer leeren Disk, wo das Inventar Daten kennt.
   Alternativ wählt man von Hand „diese Disk wurde ersetzt“ (z. B. nach einem `xfs_repair` mit
   Verlusten). Ab dann ist der **Restore-Modus** aktiv: keine Läufe und Inventuren, eingesteckte
   Cold-Platten werden nur read-only eingehängt. Der Restore-Modus bleibt ab dem ersten
   zurückgeholten Stück bis zum Abschluss bestehen, auch wenn die Disk danach normal aussieht.
2. **Unraids Teil:** Ohne Parity muss man in Unraid selbst die neue Disk zuweisen, Tools → New Config
   (Zuordnung behalten) ausführen, das Array starten und die neue Disk formatieren. Costrel zeigt
   diese Schritte passend zum aktuellen Zustand und schon bei gestopptem Array (aus der Flash-Kopie),
   was auf der Disk lag. Costrel klickt dabei nichts in Unraid.
3. **Plan:**
   ```
   Verlust = alles, was Costrel kennt (Inventar + Journal) minus was heute in /mnt/user liegt
   aufgeteilt nach Cold-Platte (angezeigt als Einheiten, also Filmreihen/Serien):
     media1:  38 Einheiten (412 Dateien), 1,9 TB
     media3:   9 Einheiten (87 Dateien), 0,6 TB
     nie gesichert: 23 Dateien, 140 GB       → Liste zum Neubeschaffen (TXT)
     im Cold Backup, aber geändert (Größe/mtime anders): 2 Dateien → Hinweis
     außerdem: unklar, bewusst nicht gesichert (Ausschlüsse), vor dem Ausfall gelöscht,
               nach der Inventur hinzugekommen
   ```
   Im Normalbetrieb zeigt der Tab eine **Probe** („Was wäre, wenn disk2 ausfällt?“), ohne eine
   Platte zu wecken.
4. **Ausführen:** Die Karte zeigt „Bitte media1 einstecken“. Dann `rsync --files-from=<Teilliste>`
   nach `/mnt/disk3/<share>/`, ohne `--delete` und ohne neuere Dateien zu überschreiben (`--update`).
   Vorher prüft Costrel den Platz: Reicht er für die Dateien dieser Cold-Platte nicht (plus 1 GiB
   bzw. 1 % Reserve), startet nichts; mit „über /mnt/user“ verteilt Unraid sie nach den Regeln des
   Shares. Dasselbe gilt für Dateien eines Slots, der das Array verlassen hat. Fortsetzbar: Was da
   ist, steht im nächsten Plan nicht mehr. Danach „Bitte media3 einstecken“.
5. **Prüfen:** Jede zurückgeholte Einheit wird per Checksumme gegen die Cold-Platte geprüft, von
   beiden Platten gelesen, nicht aus dem Zwischenspeicher. Eine Abweichung wird gelistet, nicht
   gelöscht; man löscht die Datei und holt sie erneut.
6. **Abschluss:** wird abgelehnt, solange eine Cold-Platte noch Dateien zum Zurückholen hat oder
   Geholtes ungeprüft ist oder abweicht. Erzwingt man ihn, kommen die nicht zurückgeholten Dateien
   auf die Liste zum Neubeschaffen: Costrel vergisst sie danach, und der nächste Lauf entfernt sie von
   der Cold-Platte. Dann: Bericht und Liste auf den Flash, Costrel übernimmt die Kennung der neuen
   Disk, frisches Array-Inventar, Restore-Modus aus. Läufe sind wieder erlaubt.

## Randfälle und Regeln

### Ordner werden umbenannt oder verschoben

Radarr, Sonarr oder Handarbeit benennen Ordner um („Alien Filmreihe“ → „Alien Collection“). Ohne
Sonderregel wäre das „Einheit gelöscht + neue Einheit“: komplette Neukopie, womöglich auf eine andere
Platte, dazu eine verwaiste Kopie und eine auslösende Bremse.

- inotify liefert `MOVED_FROM`/`MOVED_TO` mit gleichem Cookie. Costrel erkennt daran die Umbenennung,
  die Zuordnung wandert mit, die Einheit behält ihre Platte.
- Beim nächsten Lauf benennt Costrel auf der Cold-Platte per `mv` um, statt neu zu kopieren. Ohne
  Journal-Paar (Lücke im Journal) erkennt die Zuordnung eine umbenannte Ordner-Einheit an identischen
  Dateien (Pfad, Größe, mtime), sobald die Inventur den neuen Namen kennt; einzelne umbenannte Dateien
  werden dann neu kopiert und die alte Kopie gelöscht.
- Wandert eine Datei in eine Einheit auf einer anderen Cold-Platte, wird dort kopiert und hier
  gelöscht. Die Kopie hier bleibt, bis die andere Platte die Datei hat (wie beim Umzug einer Einheit).
  Als erkannte Verschiebung zählt das nicht für die Bremse.

### Einheit größer als eine Platte

Bei langen Serien möglich. Costrel zeigt es in der Zuordnung an, und die Einheit lässt sich eine Ebene
tiefer teilen (z. B. `Serien/<Serie>/Season N` einzeln zuordnen), wie der Split bei Shive RDX.

### Ausschlüsse

Pro Quelle gibt es Ausschlussmuster, z. B. `Musik/Sortieren/`, `*.partial`, `.Trash*`, `.DS_Store`,
`@eaDir`: ein Name ohne `/` gilt in jeder Tiefe, ein Pfad ab der Share-Wurzel, ein `/` am Ende nur für
Ordner; `*`, `?`, `[abc]`, `[a-z]`, `[!abc]`. Costrel versteht die Muster genau wie rsync (ein Test
vergleicht beide). Ausgeschlossenes zählt nicht als ausstehend und steht im Restore-Plan als „bewusst
nicht gesichert“, nicht als Verlust. Nach einer Änderung vergleicht der nächste Lauf jeder Platte der
Quelle alle Einheiten.

### Array wächst oder schrumpft

Neue Array-Disks (z. B. disk5) erkennt die Inventur von selbst. Ein Slot, der beim Abschluss eines
Restores das Array verlassen hat, wird als „ausgemustert“ vermerkt und löst keinen Restore-Modus mehr
aus.

### Namen

Titel enthalten Apostrophe, typografische Anführungszeichen, Klammern wie `[REC]`, Umlaute und `·`.
Dateilisten sind deshalb null-getrennt (`--files-from` mit `--from0`), rsync-Filter werden escaped.
Solche Namen sind Pflicht-Testfälle der Testsuite. Eine Einheit, deren Name kein gültiges UTF-8 ist,
wird nicht gesichert und gemeldet („umbenennen“); Dateien mit solchen Namen *in* einer Einheit sind
kein Problem.

## WebUI

Tabs wie bei Shive, gleiche CSS-Bausteine (Statusleiste, Kacheln, Abschnitte mit Kopf und Knopf):

| Tab (deutsch / englisch) | Inhalt |
|---|---|
| **Übersicht** / Overview | Statuskästchen (Start beim Einstecken, Überwachung, Inventar, nicht gesichert, laufender Auftrag), „Erste Schritte“, eine Karte pro Cold-Platte, „Sicherung einrichten“ |
| **Quellen & Zuordnung** / Sources & Assignment | Quellen mit Tiefe und Ausschlüssen, Set je Quelle mit Füllstand, Einheiten → Platte, Umzüge, geplante Platten |
| **Wiederherstellung** / Restore | Assistent wie oben, im Normalbetrieb die Probe und der Restore-Modus von Hand |
| **Verlauf & Logs** / History & Logs | Einstecken, Läufe, Prüfläufe, Restores, Einrichtungen je Platte; die Logs |
| **Optionen** / Options | Start beim Einstecken, Prüfintervall, voller Vergleich alle N Läufe, Erinnerungen, Puffer und harte Grenze, Bremse, Frist, Ruhezeit, Inventur und Aufbewahrung der Inventare |

**Karte pro Cold-Platte:** Label, Seriennummer, Kapazität/Füllstand, Einheiten, **zuletzt
eingesteckt**, **ausstehend** (Einheiten und GB, aufklappbare Liste), letzter vollständiger Lauf,
zuletzt geprüft, Ampel. Während eines Auftrags: Phase, Einheit *n von m*, Prozent, Tempo, Restzeit,
„Anhalten“.

**Dashboard-Kachel:** dieselben Statuskästchen wie die Übersicht (die beiden klickbaren führen in die
Übersicht), je Quelle eine Zeile pro Cold-Platte mit Ampel, Stand und Fortschrittsbalken bei einem
Auftrag, „Auswerfen“ für eine Platte ohne Auftrag.

**Ampel:** rot bei Bremse, Platzmangel oder Fehler im letzten Lauf, Abweichungen im Prüflauf,
überfälliger Platte, ungeschützten Einheiten (Set voll), Restore-Modus oder fehlschlagender
Array-Prüfung; gelb bei nie gesicherter Platte, angehaltenem oder unterbrochenem Lauf, lange nicht
eingesteckter Platte, unvollständigem Journal oder ausgeschalteter Überwachung (erst nach dem ersten
vollständigen Lauf), veraltetem oder unvollständigem Inventar.

**Erinnerung:** richtet sich nach dem Ausstehenden, nicht nur nach dem Kalender: Hinweis, wenn die
älteste ausstehende Änderung einer Platte älter als 14 Tage ist. Eine Platte ohne Ausstehendes muss
nicht eingesteckt werden. Zusätzlich ein sanfter Hinweis nach 90 Tagen ohne Einstecken, damit ein
Prüflauf ein Lebenszeichen liefern kann. Jede Erinnerung höchstens wöchentlich.

**Sprache:** Erzeugt und gespeichert wird Englisch; ist Unraids deutsches Sprachpaket aktiv, werden
Oberfläche und Benachrichtigungen übersetzt (Shives Modell). Die deutsche Oberfläche sagt
„Sicherung“ für eine Cold-Platte, „Sicherungslauf“ für einen Lauf, „nicht gesichert“ für das, was
keine Cold-Platte hat; „Platte“ bleibt für die physische USB-Platte, „Disk“ für eine Array-Disk.

## Dateien

| Ort | Inhalt |
|---|---|
| `/boot/config/plugins/costrel/costrel.cfg` | Einstellungen |
| `/boot/config/plugins/costrel/disks.json` | Quellen, Cold-Platten, Sets, ausgemusterte Slots |
| `/boot/config/plugins/costrel/assign.json` | Zuordnungstabelle |
| `/boot/config/plugins/costrel/inventory/array/` | Array-Inventar, die neuesten drei Generationen (gz) |
| `/boot/config/plugins/costrel/inventory/cold/` | Cold-Inventare (gz) |
| `/boot/config/plugins/costrel/journal.gz` | Sicherung des Journals |
| `/boot/config/plugins/costrel/history.jsonl` | Verlauf (Einstecken, Aufträge, Einrichtungen) |
| `/boot/config/plugins/costrel/verify/`, `restore/` | Stand der Prüfläufe; offener Restore, Berichte und Listen zum Neubeschaffen |
| `/mnt/diskN/costrel/inventory/` | Kopie des Array-Inventars auf jeder Array-Disk (Share `costrel`, ohne Export) |
| `/var/local/costrel/` | Laufzustand, Locks, Journal, Restore-Plan (RAM) |
| `/var/log/costrel/` | Logs |

## Offene Punkte

Nicht gebaut:

- **„Platte ersetzen“** für eine defekte oder verlorene Cold-Platte: eine neue Platte übernimmt alle
  Einheiten der alten, der erste Lauf kopiert alles vom Array; bis dahin sind diese Einheiten
  ungeschützt. Ebenso fehlt **„Platte ausmustern“** (den Zustand gibt es im Modell, und „Platte
  einrichten“ erkennt ausgemusterte Platten schon).
- **SMART-Schnappschuss beim Einstecken** (wieder zugewiesene und schwebende Sektoren, CRC-Fehler,
  Betriebsstunden; gelbe oder rote Karte bei Verschlechterung). Alte Cold-Platten sind das eigentliche
  Restrisiko: Eine Platte, die beim Restore nicht anläuft, hilft nichts.
- **„Jetzt entfernen“** für eine verschwundene Einheit vor Ablauf der Frist, und **unbekannte Ordner**
  auf einer Cold-Platte nach Bestätigung löschen.
- **Aktionen je Abweichung** des Prüflaufs („vom Array neu sichern“ / „aus dem Cold Backup
  zurückholen“) und die Liste der Abweichungen in der WebUI (heute: `costrel-verify show`).
- **Set-Prognose** („reicht beim aktuellen Zuwachs noch etwa N Monate“, Hinweis unter 3 Monaten);
  der Zuwachs käme aus den Inventur-Generationen.
- **Abgleich ohne Array-Inventar** (Cold-Inventar gegen `/mnt/user`, wenn alle Kopien des Inventars
  verloren sind; dann erscheint absichtlich Gelöschtes als „unklar“, und Neues auf der toten Disk
  bleibt unsichtbar) und **Wiederaufbau nach Verlust des Flash** (`disks.json`, `assign.json` und die
  Cold-Inventare liegen nur dort; die Cold-Platten haben ihre Markerdatei und ihr Manifest, die
  Array-Disks das Inventar).
- **Vorhandene XFS-Platte übernehmen**, ohne sie zu formatieren.
- **Hinweis, wenn Unassigned Devices eine Cold-Platte einhängt** (der Auftrag wird schon abgewiesen).
- **Pool-Pfade beobachten** (Schreiben am User-Share vorbei fängt heute die Inventur).
- **Die Tiefe einer Quelle ändern** (alle Einheiten würden neu geschnitten; Quelle entfernen und neu
  anlegen geht nur ohne Platten).

Zu beobachten:

- Ob ein Schnelllauf auf echter Hardware keine schlafende Array-Disk weckt (ANNAHMEN A15): Die
  VM-Disks schlafen nie, und der Weg über `/mnt/user` kann die oberen Ordner aller Disks lesen, wenn
  sie nicht im Cache sind.
- **Array-Disks während des Laufs wach halten** (zurückgestellt): Nach der Reihenfolge nach
  Array-Disk bleibt höchstens ein zweites Anlaufen je Disk und Lauf. Eine Option dafür müsste gegen
  Unraids eigenes Schlafenlegen arbeiten (eine umgestellte Einstellung bliebe nach einem Absturz
  stehen) und lässt sich in der VM nicht prüfen; nur bei Bedarf bauen.
