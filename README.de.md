<img src="icons/costrel-color.png" width="96" align="right" alt="Costrel">

# Costrel

**Cold Backup eines Unraid-Arrays auf USB-Platten, mit geführter Wiederherstellung**

[![CI](https://github.com/heinrichchristopher/costrel/actions/workflows/ci.yml/badge.svg)](https://github.com/heinrichchristopher/costrel/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

**Installation** (Unraid → Plugins → Install Plugin):

```
https://raw.githubusercontent.com/heinrichchristopher/costrel/main/costrel.plg
```

Costrel ist für genau einen Fall gebaut: Ein Array ohne Parity, eine Datendisk stirbt und wird
getauscht. Costrel weiß dann, was auf ihr lag, welche Sicherungsplatte welchen Teil davon hat und
was nie gesichert wurde, und führt durch die Wiederherstellung, eine Sicherungsplatte nach der
anderen.

Die Sicherungsplatten sind gewöhnliche Festplatten in einem USB-Dock, formatiert mit schlichtem
XFS, das jedes Linux lesen kann. Jeder gesicherte Share (eine *Quelle*) wird in *Einheiten*
geteilt, je ein Ordner auf fester Tiefe (eine Filmreihe, eine Serie), und jede Einheit liegt auf
genau einer Platte ihres *Satzes*. Platte einstecken, Costrel sichert, was sich für sie geändert
hat, legt sie schlafen und meldet, dass sie zurück in den Schrank kann. Dazwischen merkt sich eine
Überwachung, was für jede Platte aussteht, ohne dafür je eine Platte zu wecken.

**Entwicklung.** Entstanden in enger Zusammenarbeit mit Claude (Anthropic). Konzept,
Architekturentscheidungen, sämtliche Tests auf echter Hardware (eine Unraid-Box mit USB-Dock und den
Sicherungsplatten, die vorher alte Skripte befüllten) und jede Design- und Sicherheitsentscheidung
lagen bei mir; Claude hat den Code unter dieser Anleitung geschrieben, eine Regressionssuite im
Container und jeden Schritt in einer Unraid-7.4.1-Test-VM mit echtem emhttpd, Array, udev und
eingesteckten Platten laufen lassen und eine QC-Runde gegen die alten Skripte sowie ein Code-Review
durchgeführt.

---

## Inhalt

- [Warum Costrel](#warum-costrel)
- [Bildschirmfotos](#bildschirmfotos)
- [Installation](#installation)
- [Begriffe](#begriffe)
- [Funktionen](#funktionen)
  - [Sicherungsplatte einrichten](#sicherungsplatte-einrichten)
  - [Zuordnung](#zuordnung)
  - [Überwachung und Ausstehendes](#überwachung-und-ausstehendes)
  - [Sicherungslauf](#sicherungslauf)
  - [Prüflauf](#prüflauf)
  - [Wiederherstellung](#wiederherstellung)
  - [Ausschlüsse](#ausschlüsse)
  - [Dashboard-Kachel, Benachrichtigungen und Erinnerungen](#dashboard-kachel-benachrichtigungen-und-erinnerungen)
  - [Verlauf & Logs](#verlauf--logs)
  - [Sprache](#sprache)
- [Was auf einer Sicherungsplatte liegt](#was-auf-einer-sicherungsplatte-liegt)
- [Sicherheitsnetze](#sicherheitsnetze)
- [Optionen](#optionen)
- [Kommandozeile](#kommandozeile)
- [Dateien und Orte](#dateien-und-orte)
- [Erste Einrichtung – empfohlener Weg](#erste-einrichtung--empfohlener-weg)
- [Bekannte Grenzen](#bekannte-grenzen)
- [Voraussetzungen](#voraussetzungen)
- [Aufbau des Repositorys](#aufbau-des-repositorys)
- [Release](#release)
- [Mitmachen / Tests ausführen](#mitmachen--tests-ausführen)
- [Lizenz](#lizenz)

---

## Warum Costrel

Ohne Parity nimmt eine tote Array-Disk ihre Dateien einfach mit: Sie verschwinden aus
`/mnt/user/<share>`, und nichts in Unraid sagt, was das war. Ein schlichter Spiegel auf eine externe
Platte hilft auch nicht: Sein nächster Lauf sähe die Dateien fehlen und löschte sie auch aus der
Sicherung. Um diesen Moment herum ist Costrel gebaut:

- **Kein Sicherungslauf bei unvollständigem Array.** Eine fehlende, nicht eingehängte, getauschte
  oder unerwartet leere Array-Disk hält jeden Lauf an, bevor er schreibt, und eine Bremse stoppt
  jeden Lauf, der mehr als einen kleinen Teil einer Sicherungsplatte löschen oder überschreiben
  würde.
- **Costrel weiß immer, was wo lag.** Ein Inventar jeder Array-Disk liegt auf dem Flash und auf
  jeder Array-Disk, die Liste des Verlorenen gibt es also auch nach einem Ausfall noch.
- **Nichts wacht umsonst auf.** Die Überwachung arbeitet mit Ereignissen des Kernels, die Inventur
  liest nur Disks, die ohnehin laufen, und ein Sicherungslauf berührt nur die Array-Disks, auf denen
  seine Änderungen liegen.
- **Lesbar ohne Costrel.** GPT, eine Partition, XFS mit einem Profil, das jedes Linux ab Kernel 5.15
  einhängt, die Dateien in ihren normalen Ordnern.

---

## Bildschirmfotos

Aufgenommen in der Unraid-7.4.1-Test-VM mit Demodaten, Sprache Englisch; mit Unraids deutschem
Sprachpaket ist alles deutsch.

**Übersicht** – eine Karte je Sicherungsplatte: was aussteht (aufgeklappt mit den Einheiten), wann
sie zuletzt eingesteckt, gesichert und geprüft wurde, wie voll sie ist. Hier wird `media-2` zum
ersten Mal gesichert, `media-3` ist nur geplant.

![Übersicht](docs/images/overview.png)

**Dashboard-Kachel** – dieselben Statuskästchen, eine Zeile je Sicherungsplatte mit dem
Ausstehenden, der Fortschritt des laufenden Auftrags und welche Platte als Nächstes dran ist.

![Dashboard-Kachel](docs/images/tile.png)

**Quellen & Zuordnung** – eine Quelle, ihr Satz Sicherungsplatten mit Belegung und jede Einheit mit
der Platte, zu der sie gehört.

![Quellen & Zuordnung](docs/images/assign.png)

**Wiederherstellung** – im Normalbetrieb eine Probe: was verloren wäre, wenn `disk1` jetzt
ausfiele, welche Sicherungsplatte was zurückbrächte und was nie gesichert wurde.

![Wiederherstellung, Probe-Plan](docs/images/restore.png)

**Verlauf & Logs** – je Sicherungsplatte, wann sie zuletzt eingesteckt, gesichert und geprüft
wurde; jedes Ereignis mit Ergebnis und die Logdateien.

![Verlauf & Logs](docs/images/history.png)

---

## Installation

Über die Plugin-Seite von Unraid mit der URL oben. Costrel liegt danach unter
**Einstellungen → Costrel**.

Für einen Test ohne GitHub-Release das Paket bauen (siehe [Release](#release), „Lokaler
Test-Build“) und auf dem Server installieren:

```bash
mkdir -p /boot/config/plugins/costrel
cp build/costrel-*.txz /boot/config/plugins/costrel/
cp build/local/costrel.plg /boot/config/plugins/
plugin install /boot/config/plugins/costrel.plg
```

Die lokale `.plg` muss `costrel.plg` heißen: Unraids `update_cron` schaut nur in den Ordner, der
nach dem installierten Plugin benannt ist.

Mit der ersten Quelle legt Costrel einen eigenen Share `costrel` an (nur Array-Disks, ohne SMB und
NFS) für die Inventarkopien auf jeder Array-Disk; mit der letzten Quelle verschwindet er wieder. Beim
Deinstallieren bleiben Einstellungen, Modell und Inventare unter `/boot/config/plugins/costrel/`
sowie der Share absichtlich liegen.

---

## Begriffe

| Begriff | Bedeutung |
|---|---|
| **Quelle** | ein Share auf dem Array, der gesichert wird, z. B. `media`. Mehrere Quellen sind möglich, jede mit eigener Tiefe, eigenem Satz und eigenen Ausschlüssen. |
| **Einheit** | ein Ordner auf der Tiefe der Quelle, z. B. `Movies/Alien Collection` bei Tiefe 2. Die Tiefe ist vorgeschlagen als Split-Level des Shares, damit eine Einheit auf einer Array-Disk liegt und als Ganzes auf eine Sicherungsplatte kommt. Lose Dateien oberhalb dieser Tiefe bilden eine Einheit `<Ordner>/(Dateien)`. |
| **Sicherung** (Sicherungsplatte, Cold-Platte) | eine registrierte externe Platte, erkannt an Seriennummer, UUID ihres Dateisystems und einer Markerdatei – alle drei müssen stimmen. In der Oberfläche heißt sie „Sicherung“. |
| **Satz** | die Sicherungsplatten einer Quelle, in Reihenfolge (`media-1`, `media-2`, …). Eine Platte gehört zu genau einer Quelle. |
| **Array-Inventar** | die Liste der Quelldateien je Array-Disk: auf dem Flash und als Kopie auf jeder Array-Disk. |
| **Cold-Inventar** | die Dateiliste einer Sicherungsplatte, nach jedem Lauf geschrieben: auf der Platte selbst und auf dem Flash. |

---

## Funktionen

### Sicherungsplatte einrichten

**Übersicht → Sicherung einrichten** zeigt jede angeschlossene Platte mit Urteil. Wählbar sind nur
USB-Platten ab 1 GB, die leer sind oder eine ausgemusterte Sicherung von Costrel; Array- und
Pool-Disks, das Boot-Gerät, eingehängte Platten und ein in
[Shive](https://github.com/heinrichchristopher/shive) registriertes RDX-Dock werden nie angeboten,
egal wie sie angeschlossen sind. Einrichten löscht die Platte (bestätigt durch Eintippen ihres
Labels): GPT, eine Partition, XFS mit dem Profil `lts_5.15` (die Standardwerte von `mkfs.xfs` im
aktuellen Unraid nutzen Funktionen, die ältere Kernel nicht einhängen), Costrels Marker- und
Lies-mich-Dateien, dann wird sie registriert. Jeder Schritt wird bei einem Fehler zurückgenommen;
nichts wird halb registriert.

Ein Satz lässt sich **planen**, bevor die Platten da sind: Label und Größe (z. B. `media-3`, 8 TB).
Die Zuordnung rechnet mit geplanten Platten wie mit echten; eine geplante Platte behält beim
Einrichten ihren Platz im Satz, ab dann zählt die echte Größe ihres Dateisystems.

### Zuordnung

Neue Einheiten kommen auf die erste Platte des Satzes, die unter ihrer Linie noch Platz hat (First
Fit, nach Pfad, Zahlen in natürlicher Reihenfolge). Der **Platz für Zuwachs** (Standard 7,5 % jeder
Platte) bleibt für die Einheiten frei, die schon dort liegen: Eine Serie mit neuer Staffel darf ihn
nutzen, nicht jede Staffel bedeutet also einen Umzug. Zuordnungen sind stabil; nichts wandert, weil
zufällig eine andere Platte zuerst eingesteckt wurde.

- **Eine Einheit wächst über ihre Platte hinaus:** Sie zieht auf eine andere Platte des Satzes um.
  Die alte Kopie bleibt, bis die neue geschrieben ist; der nächste Lauf der alten Platte löscht sie.
- **Der Satz ist voll:** Eine Einheit, die nirgends passt, steht als *ungeschützt* da, mit einem
  Alarm, dass der Satz eine weitere Platte braucht. Eine neue (geplante) Platte am Ende des Satzes
  nimmt die wartenden Einheiten auf.
- **Eine Einheit größer als eine Platte:** Im Tab „Quellen & Zuordnung“ eine Ebene tiefer teilen
  (ihre Ordner werden einzeln zugeordnet); zusammenführen geht genauso.
- **Umbenannte Ordner behalten ihre Platte:** Die Überwachung sieht die Umbenennung (oder die
  Inventur findet dieselben Dateien unter dem neuen Namen), und der nächste Lauf benennt auf der
  Sicherungsplatte per `mv` um, statt alles neu zu kopieren.
- Eine Einheit lässt sich von Hand auf eine andere Platte legen. Keine Platte wird je über 98 %
  gefüllt (einstellbar).

Die Zuordnung wird nach jeder neuen Inventur und vor jedem Lauf neu berechnet, und eine neue
Einheit wird zugeordnet, sobald die Überwachung sie meldet – nicht erst, wenn zufällig eine Platte
steckt.

### Überwachung und Ausstehendes

`costrel-watch` verfolgt `/mnt/user/<share>` jeder Quelle per inotify (mit einem eigenen kleinen
Leser, weil `inotifywait` eine volle Ereigniswarteschlange stillschweigend verschluckt). Schreiben,
Umbenennen und Löschen landen in einem Journal im RAM, gesichert auf den Flash höchstens stündlich
und beim Stoppen des Arrays. Daraus zeigt Costrel je Sicherungsplatte, was **aussteht**: neue und
geänderte Einheiten, ihre Größe, seit wann. Eine Einheit zählt erst, wenn sie eine Weile ruhig war
(Standard 10 Minuten), damit eine laufende Kopie nicht als „neu, 2 GB“ auftaucht.

Dafür wird keine Platte gelesen. inotify-Watches auf einem kalten Verzeichnis-Cache zu setzen
würde jede Disk des Shares wecken, deshalb startet die Überwachung mit dem Array (wenn die Disks
ohnehin laufen) oder sobald jede Array-Disk mit Quelldateien läuft. Eine Lücke (Überlauf, Absturz,
Neustart) markiert das Journal als *unvollständig*; der nächste Lauf einer Sicherungsplatte
vergleicht dann einmal alle ihre Einheiten.

Das **Array-Inventar** läuft bei Gelegenheit: Alle 15 Minuten liest Costrel den Spin-Status jeder
Disk und inventarisiert eine Disk nur, wenn sie ohnehin läuft und ihr Inventar älter als 24 Stunden
ist, dazu beim Array-Start und auf Wunsch (das Kästchen *Inventar*). Es warnt, wenn eine Disk 14
Tage lang nie lief. Schlafende Disks zu wecken ist eine Option, nie der Standard.

### Sicherungslauf

```
einstecken ─► udev ─► at ─► costrel-auto ─► costrel-run
  Vorprüfung: bekannte Platte (Seriennummer + XFS-UUID + Marker)? Array gestartet und jede
              Array-Disk da, gesund, eingehängt, die, die das Inventar kennt, nicht leer, wo das
              Inventar Daten kennt? Quelle nicht leer? keine Wiederherstellung offen?
  einhängen ─► Umbenennungen (mv) ─► Probelauf je Einheit ─► Bremse ─► Löschungen ─► rsync je Einheit
  Cold-Inventar, COSTREL-INHALT.txt ─► aushängen ─► schlafen ─► abmelden ─► „kann raus“
```

- **Schnelllauf.** Bei vollständigem Journal vergleicht ein Lauf nur die Einheiten, in denen sich
  etwas getan hat; Array-Disks ohne Ausstehendes schlafen weiter. Jeder fünfte Lauf (einstellbar),
  der erste und jeder Lauf nach einer Lücke im Journal vergleicht alle Einheiten.
- **Eine Array-Disk nach der anderen.** Die Einheiten werden in der Reihenfolge der Array-Disk
  kopiert, auf der sie liegen. So läuft in einem langen ersten Lauf jede Disk einmal für ihren Block
  an, statt zwischen ihren Einheiten einzuschlafen. Einheiten, die neu auf die Platte kommen, werden
  erst direkt vor ihrer Kopie verglichen, nicht alle zu Beginn.
- **Die Bremse.** Würde ein Lauf mehr als 2 % der Dateien oder 5 % der Daten einer Sicherungsplatte
  löschen oder überschreiben (einstellbar), wird nichts geschrieben und es kommt ein Alarm;
  **Einmal freigeben und sichern** lässt ihn durch. Überschriebene Dateien zählen wie gelöschte: Nach
  einem Verschlüsselungstrojaner wären die alten Fassungen in der Sicherung genauso weg. Erkannte
  Umbenennungen und Umzüge zählen nicht.
- **Löschregeln.** Eine in einer Einheit gelöschte Datei löscht der nächste Lauf mit (sie zählt für
  die Bremse). Eine ganze Einheit, die das Array verlassen hat, bleibt 30 Tage auf der
  Sicherungsplatte (einstellbar, 0 = sofort spiegeln) – ein Puffer gegen versehentliches Löschen
  durch Sonarr, Radarr oder einen Fehlklick. Ordner auf einer Sicherungsplatte, die keine Einheit
  erklärt, werden gemeldet, nie gelöscht.
- **Anhalten und fortsetzen.** **Anhalten** beendet die Kopie sofort (die angefangene Datei bleibt),
  hängt aus, legt die Platte schlafen und meldet sie ab. Der nächste Lauf macht dort weiter. Eine
  gezogene Platte oder ein gestopptes Array wird genauso behandelt.
- **Ein Auftrag zur Zeit.** Zwei Docks: Die zweite Platte wartet in einer Warteschlange. Solange ein
  Lauf, Prüflauf oder eine Wiederherstellung arbeitet, startet keine Inventur auf dem Array.
- **Auswerfen.** Eine Platte, die ohne Auftrag steckt (Start beim Einstecken aus, nach einem Fehler),
  wird mit einem Klick schlafen gelegt und abgemeldet.

rsync läuft mit `-aAXH` und einem Ordner für angefangene Dateien auf der Sicherungsplatte;
SELinux-Labels werden nicht übertragen.

### Prüflauf

**Prüfen** vergleicht jede Datei einer Sicherungsplatte per Prüfsumme mit dem Array
(`rsync -n --checksum`), Array-Disk für Array-Disk, die Platte read-only eingehängt. Er lässt sich
anhalten und macht dort weiter; **Verwerfen** beginnt von vorn. Auf Wunsch läuft er nach dem
Sicherungslauf, wenn der letzte Prüflauf älter als N Tage ist.

Was nur noch nicht gesichert ist (auf dem Array neu, geändert oder gelöscht), zählt als
*ausstehend*, nicht als Abweichung. Eine **Abweichung** ist eine Datei mit gleicher Größe und
Änderungszeit auf beiden Seiten, aber anderem Inhalt. XFS hat keine Datenprüfsummen, Costrel kann
also nicht sagen, welche Seite recht hat: Es listet beide Seiten und repariert nie von selbst.

### Wiederherstellung

Der Tab **Wiederherstellung** erkennt einen Ausfall an Unraids eigenen Disk-Zuständen (eine Disk
fehlt, eine neue Disk ist zugewiesen, eine neue Konfiguration, eine Disk ist nicht die, die das
Inventar kennt); eine Array-Disk lässt sich auch von Hand als getauscht markieren. Ab dann ist
Costrel im **Wiederherstellungsmodus**: keine Sicherungsläufe, Sicherungsplatten werden nur
read-only eingehängt.

1. **Unraids Teil.** Ohne Parity weist man die neue Disk selbst zu, führt *Tools → New Config* aus,
   startet das Array und formatiert die neue Disk. Der Tab zeigt diese Schritte passend zum Zustand
   des Arrays und schon bei gestopptem Array (aus der Flash-Kopie des Inventars), was auf der Disk
   lag. Costrel klickt nie selbst etwas in Unraid.
2. **Der Plan.** Verloren = alles, was Costrel kennt (das neueste Inventar jeder Disk plus das
   Journal: dazugekommen, umbenannt, gelöscht) minus dem, was heute in `/mnt/user/<share>` liegt,
   aufgeteilt nach der Sicherungsplatte, die es hat, angezeigt als Einheiten. Nie gesicherte
   Dateien kommen auf eine **Wiederbeschaffungsliste** (Download als Text).
3. **Je Sicherungsplatte.** Einstecken, ihre Wiederherstellung starten: Jede verlorene Datei geht
   auf den Slot zurück, auf dem sie lag (`/mnt/diskN/<share>`), mit `rsync --files-from --update`,
   nie mit `--delete` und nie über eine neuere Datei. Vorher kommt eine Platzprüfung; ist die neue
   Disk kleiner, können die Dateien stattdessen über `/mnt/user` gehen, und Unraid verteilt sie.
   Danach wird jede zurückgeholte Datei von der Disk zurückgelesen (Seitencache vorher verworfen)
   und per Prüfsumme verglichen. Anhaltbar und fortsetzbar.
4. **Abschluss.** Abgelehnt, solange eine Sicherungsplatte noch Dateien zum Zurückholen hat oder
   Zurückgeholtes ungeprüft ist oder abweicht (er lässt sich erzwingen). Bericht und
   Wiederbeschaffungsliste gehen auf den Flash, die neue Disk wird die, die das Inventar kennt, der
   Wiederherstellungsmodus endet.

Im Normalbetrieb bietet der Tab eine **Probe**: was verloren wäre, wenn eine bestimmte Disk jetzt
ausfiele, aus dem Inventar und den Cold-Inventaren, ohne eine Platte anzufassen.

### Ausschlüsse

Je Quelle Muster wie bei rsync, z. B. `.Trash*/`, `*.partial`, `@eaDir/`. Ausgeschlossenes steht
nicht aus und erscheint im Wiederherstellungsplan als „bewusst nicht gesichert“, nicht als Verlust.
Costrels Matcher hält die Testsuite gleich mit dem von rsync. Nach einer Änderung vergleicht der
nächste Lauf einmal alle Einheiten.

### Dashboard-Kachel, Benachrichtigungen und Erinnerungen

Die Kachel zeigt die Statuskästchen (Start beim Einstecken, Überwachung, Inventar, was in keiner
Sicherung ist, was gerade läuft), eine Zeile je Sicherungsplatte mit Ampel, wann sie eingesteckt
war, was aussteht und wie voll sie ist, den Fortschrittsbalken eines laufenden Auftrags und welche
Platte als Nächstes dran ist. Die Gesamtampel wird rot bei einem fehlgeschlagenen, gebremsten oder
vollen Lauf, einer Abweichung im Prüflauf, Änderungen, die zu lange auf ihre Platte warten, einem
vollen Satz, einer fehlschlagenden Array-Prüfung oder im Wiederherstellungsmodus; gelb bei einem
angehaltenen Lauf, einer nie gesicherten oder lange nicht eingesteckten Platte, einem
unvollständigen Journal oder einem alten oder unvollständigen Inventar. Sie aktualisiert sich alle
30 Sekunden, ein laufender Auftrag alle 3.

Benachrichtigungen gehen über Unraids eigenes System: ein beendeter Lauf („media-2 kann raus“), ein
Fehler, die Bremse, eine eingesteckte Platte, für die nichts starten konnte. **Erinnerungen** richten
sich nach dem Ausstehenden, nicht nach dem Kalender: wenn die älteste ausstehende Änderung einer
Platte älter als 14 Tage ist, und eine sanfte nach 90 Tagen ohne Einstecken, damit die Platte ab und
zu läuft.

### Verlauf & Logs

Je Sicherungsplatte, wann sie zuletzt eingesteckt, gesichert und geprüft wurde; jedes Einrichten,
jeder Lauf, Prüflauf, jede Wiederherstellung und jedes Einstecken mit Ergebnis; die Logdateien aller
Teile.

### Sprache

Costrel folgt Unraids Anzeigesprache: Mit installiertem und aktivem deutschem Sprachpaket sind Tabs,
Kachel, alle Meldungen und die Benachrichtigungen deutsch, bei jeder anderen Sprache englisch. Logs
bleiben immer englisch.

---

## Was auf einer Sicherungsplatte liegt

```
/
├─ COSTREL-INHALT.txt          die Einheiten auf dieser Platte, Datum, Größe – für Menschen
├─ LIESMICH.txt                was diese Platte ist und wie man sie ohne Unraid liest
├─ .costrel/
│   ├─ disk.json               Identität (Costrel-Id, Label, Quelle)
│   └─ manifest.tsv.gz         Dateiliste: Pfad, Größe, mtime
└─ media/                      volle Pfade ab der Wurzel des Shares
    ├─ Movies/Alien Collection/…
    └─ TV/…
```

Die Platte lässt sich an jedem Linux ab Kernel 5.15 einhängen (`mount /dev/sdX1 /mnt`), die Dateien
liegen einfach da. Costrel selbst hängt sie unter `/mnt/addons/costrel/<label>` ein, beschreibbar
für einen Lauf, read-only für Prüflauf und Wiederherstellung.

---

## Sicherheitsnetze

| Situation | Reaktion |
|---|---|
| Eine Array-Disk fehlt, ist deaktiviert, nicht eingehängt, getauscht oder leer | kein Sicherungslauf startet; „Array unvollständig – Wiederherstellungsmodus?“ |
| Ein Lauf würde viel löschen oder überschreiben | die Bremse: nichts wird geschrieben, bis sie einmal freigegeben ist |
| Eine ganze Einheit verschwindet vom Array | sie bleibt 30 Tage auf der Sicherungsplatte |
| Eine Platte, die nur so aussieht wie die Sicherungsplatte | Seriennummer, XFS-UUID und Markerdatei müssen alle stimmen |
| Das Array stoppt während Lauf, Prüflauf oder Wiederherstellung | er wird angehalten und abgewartet; der nächste macht weiter |
| Eine Sicherungsplatte wird mitten im Lauf gezogen | der Lauf endet; der nächste setzt fort, angefangene Dateien eingeschlossen |
| Zwei Sicherungsplatten stecken | nacheinander, über eine Warteschlange |
| Das Array-Inventar geht verloren | es liegt auf dem Flash und auf jeder Array-Disk; verloren erst, wenn alle Kopien weg sind |
| Lücke in der Überwachung (Überlauf, Absturz, Neustart) | Journal als unvollständig markiert, der nächste Lauf vergleicht alle Einheiten |
| Eine Sicherungsplatte würde über 98 % gefüllt | die Einheit wird nicht kopiert |
| Eine Wiederherstellung trifft auf eine neuere Datei | sie bleibt (`--update`); eine Wiederherstellung löscht nie |
| Eine Datei mit feindseligem Namen (`'`, `"`, `[REC]`, `$`, `-` am Anfang, Umlaute, `·`) | Dateilisten sind NUL-getrennt; solche Namen sind Pflicht-Testfälle |

---

## Optionen

**Einstellungen → Costrel → Optionen**, für alle Quellen und Sicherungsplatten:

| Gruppe | Einstellung | Standard |
|---|---|---|
| Automatik | Start beim Einstecken | ja |
| | Prüflauf beim Einstecken, wenn der letzte älter ist als | 0 Tage (nie) |
| | Voller Vergleich alle | 5 Läufe |
| Erinnerungen | Ausstehendes älter als | 14 Tage |
| | Nicht eingesteckt seit | 90 Tagen |
| | Inventar älter als | 14 Tage |
| Zuordnung | Platz für Zuwachs | 7,5 % |
| | Eine Sicherung nie füllen über | 98 % |
| Bremse | Dateien gelöscht oder überschrieben | 2 % |
| | Daten gelöscht oder überschrieben | 5 % |
| | Verschwundene Ordner behalten | 30 Tage |
| Überwachung und Inventar | Ausstehend nach Ruhe von | 10 Minuten |
| | Laufende Disk inventarisieren nach | 24 Stunden |
| | Inventare auf dem Flash | 3 |
| | Tägliche / wöchentliche Kopien auf dem Array | 7 / 4 |

Quellen, ihre Ausschlüsse und der Satz werden unter **Quellen & Zuordnung** verwaltet.

---

## Kommandozeile

Die Skripte liegen in `/usr/local/emhttp/plugins/costrel/scripts/`; jedes erklärt sich in seinem
Kopf. Eine Platte wird mit Label oder Id angegeben.

```bash
costrel-run <platte> [--full] [--wait]        # Sicherungslauf einer eingesteckten Platte
costrel-run stop | release | eject <platte>   # sofort anhalten / Bremse einmal freigeben / schlafen und abmelden
costrel-verify <platte> [--restart]           # Prüflauf; stop | show | discard <platte>
costrel-plan [--probe diskN]                  # Wiederherstellungsplan nach einem Ausfall oder „was wäre, wenn“
costrel-restore <platte> [--user]             # Wiederherstellung von einer Platte; stop | show | mark diskN | finish [--force]
costrel-setup list | disk --serial <s> --disk <geplant> --confirm <label>
costrel-inventory [--all | --force] [diskN…]
costrel-assign [--dry-run]
costrel-watch start | stop | update
```

`php /usr/local/emhttp/plugins/costrel/include/cli.php` beantwortet die Fragen der Oberfläche auf
der Kommandozeile als JSON (`source-list`, `disk-list`, `assign-show`, `watch-status`,
`array-check`, …).

---

## Dateien und Orte

| Ort | Inhalt |
|---|---|
| `/boot/config/plugins/costrel/costrel.cfg` | Einstellungen |
| `/boot/config/plugins/costrel/disks.json` | Quellen, Sicherungsplatten, Sätze |
| `/boot/config/plugins/costrel/assign.json` | die Zuordnung: Einheit → Sicherungsplatte |
| `/boot/config/plugins/costrel/inventory/array/` | Array-Inventar, neueste Generation und die zwei davor (gz) |
| `/boot/config/plugins/costrel/inventory/cold/` | die Cold-Inventare (gz) |
| `/boot/config/plugins/costrel/journal.gz` | das Journal der Überwachung (stündlich bei Änderung, beim Array-Stopp) |
| `/boot/config/plugins/costrel/history.jsonl` | Verlauf & Logs |
| `/boot/config/plugins/costrel/restore/` | eine offene Wiederherstellung, Berichte und Wiederbeschaffungslisten abgeschlossener |
| `/boot/config/plugins/costrel/used_ids` | jede je vergebene Id (nie wiederverwendet) |
| `/mnt/diskN/costrel/inventory/` | eine Kopie des ganzen Array-Inventars auf jeder Array-Disk (Share `costrel`, ohne Export) |
| `/var/local/costrel/` | Laufzustand, Sperren, Journal, Pläne (RAM) |
| `/var/log/costrel/` | Logs (RAM) |

Alles Dauerhafte liegt auf dem Flash und wird nur bei Änderung geschrieben; alles andere im RAM.

---

## Erste Einrichtung – empfohlener Weg

1. **Installieren** und unter **Quellen & Zuordnung** eine Quelle anlegen (die Tiefe ist als
   Split-Level des Shares vorgeschlagen).
2. **Die erste Inventur jede Array-Disk lesen lassen.** Sicherungsplatten lassen sich planen,
   sobald jede Array-Disk gelesen wurde; das Kästchen *Inventar* oder der Dialog liest auch die
   schlafenden.
3. **Den Satz planen:** je echter Platte eine geplante mit ihrer Größe, dann Zuordnung und Belegung
   ansehen – reicht der Satz, oder braucht er eine weitere Platte?
4. **Die Platten nacheinander einrichten:** einstecken, **Sicherung einrichten**, und ihren ersten
   Lauf fertig werden lassen, bevor die nächste gelöscht wird. Hatten die Platten eine ältere
   Sicherung, ist so immer nur der Teil einer Platte ohne Kopie.
5. **Eine Probe ansehen** im Tab „Wiederherstellung“: „Was wäre, wenn disk2 ausfällt?“
6. **Jede Platte einmal prüfen.**

---

## Bekannte Grenzen

- **Noch kein Assistent „Sicherungsplatte ersetzen“ und kein „Sicherungsplatte ausmustern“.**
  Stirbt eine Sicherungsplatte, sind ihre Einheiten ungeschützt, bis eine neue Platte sie
  übernommen hat und gelaufen ist.
- **Noch kein SMART-Schnappschuss beim Einstecken**, und kein „jetzt entfernen“ für eine
  verschwundene Einheit vor Ablauf ihrer 30 Tage (danach löscht sie der nächste Lauf).
- **Schreibzugriffe am User-Share vorbei** (ein Container, der nach `/mnt/diskN/…` schreibt) sieht
  die Überwachung nicht; die nächste Inventur dieser Disk findet sie.
- **Die Tiefe einer Quelle lässt sich nicht ändern** (alle Einheiten würden neu geschnitten): Quelle
  entfernen und neu anlegen, das geht nur ohne Sicherungsplatten.
- **Ausschlüsse:** kein `**` und kein Backslash (rsync und Costrels Matcher würden sie verschieden
  lesen).
- **Nur USB.** Ein SATA-Hot-Swap-Schacht ginge technisch, ist aber nicht getestet.
- Ordner-Änderungszeiten werden bei der Wiederherstellung nicht zurückgesetzt.

---

## Voraussetzungen

Unraid 7.4 oder neuer (getestet mit 7.4.1). Benutzte Programme: `php`, `perl`, `jq`, `rsync`,
`flock`, `find`, `mkfs.xfs`, `sgdisk`, `wipefs`, `blkid`, `lsblk`, `hdparm`, `udevadm`, `at` – alle
in Unraid enthalten. Ein USB-Dock für die Sicherungsplatten.

---

## Aufbau des Repositorys

```
costrel.plg                     Installationsmanifest
build.sh                        baut das .txz-Paket und trägt Version/MD5 in costrel.plg ein
CHANGES.next.md                 Änderungen des nächsten Release (siehe Release)
LICENSE                         MIT
.github/                        CI (Lint + Suite), der Release-Workflow, changes-next.sh, Dependabot
src/usr/local/emhttp/plugins/costrel/
  Costrel*.page                 WebGUI (Einstellungen → Costrel; Tabs) + CostrelDashboard.page (Kachel)
  include/array.php             die Array-Prüfung: ist jede Array-Disk da?
  include/inventory.php         Array-Inventar (Generationen, Kopien auf dem Flash und jeder Disk)
  include/model.php             Quellen, Sicherungsplatten, Sätze
  include/assign.php            die Zuordnung (First Fit, Puffer, Umzüge, Umbenennungen, Teilen)
  include/exclude.php           Ausschlüsse, ein Matcher gleich dem von rsync
  include/journal.php           das Journal der Überwachung, Ausstehendes je Platte
  include/run.php, verify.php   Entscheidungen von Sicherungslauf und Prüflauf
  include/cold.php, plan.php    Cold-Inventar, Wiederherstellungsplan
  include/restore.php           Wiederherstellung je Sicherungsplatte
  include/setup.php             „Sicherung einrichten“
  include/auto.php              udev-Regel, Warteschlange, Cron, Erinnerungen
  include/status.php, progress.php, history.php   was Tabs und Kachel zeigen
  include/cli.php, api.php      die CLI der Skripte, der Endpunkt der Oberfläche (eine Regel, ein Ort)
  include/i18n.php, notify.php, lang/   deutsche Übersetzung (beim Ausgeben), Benachrichtigungen
  scripts/costrel-*             Lauf, Prüflauf, Wiederherstellung, Plan, Einrichten, Inventur, Zuordnung, Überwachung, Automatik
  scripts/lib/                  gemeinsame Shell-Teile (attach, run, verify, restore)
  event/                        Array-Ereignisse von Unraid (disks_mounted, unmounting_disks, stopping)
docs/KONZEPT.md                 das Konzept: Verhalten, Entscheidungen
docs/ARCHITECTURE.md            wie es funktioniert, die Regeln je Teil, das Bug-Log (englisch)
docs/ANNAHMEN.md                welche Annahmen über Unraid geprüft wurden und wie
docs/TESTUMGEBUNG.md            die Testumgebung: Container, Unraid-VM
preflight/                      nur lesende Prüfungen einer echten Box vor der Installation
dev/                            Test-Container, Unraid-Test-VM, Zeichnen des Logos
test/                           Regressionssuite, Fixtures von einem echten Unraid 7.4.1, Fakes
icons/                          Logo (farbig = README, Strichzeichnung = Icon des Plugins)
```

---

## Release

Releases baut der Workflow **Release** auf GitHub (`.github/workflows/release.yml`), nie ein
lokaler Rechner:

1. Unterwegs trägt jede für Nutzer sichtbare Änderung ihre Zeile in `CHANGES.next.md` ein
   (`- ...`, Englisch, so wie Unraid-Nutzer sie unter Plugins lesen). Die Datei ist das Changelog
   des nächsten Release und kommt mit den Änderungen nach `main`. `costrel.plg` bleibt unberührt:
   Changelog-Eintrag, `version` und `pkgMD5` schreibt der Workflow; eine von einem lokalen
   Test-Build veränderte `costrel.plg` nicht committen.
2. Auf GitHub: **Actions → Release → Run workflow**, Branch `main`, Version eintragen. Mit **Only
   test and build** ist es ein Probelauf: Nichts wird veröffentlicht, und das Paket lässt sich aus
   dem Lauf (Artefakt) herunterladen, um es erst auf einem Testserver zu probieren.
3. Der Workflow prüft die Version (Format, nicht in der Zukunft, neuer als die aktuelle, Einträge in
   `CHANGES.next.md`, noch nicht veröffentlicht), lässt Lint und Regressionssuite laufen, setzt die
   Einträge als `###<version>` in den `<CHANGES>`-Block von `costrel.plg`, baut das Paket einmal in
   einem festgelegten Container, committet `costrel.plg` mit neuem Changelog-Eintrag, Version und
   MD5 zusammen mit der geleerten `CHANGES.next.md`, setzt den Tag, legt das GitHub-Release mit dem
   Paket an (die Einträge werden die Release-Notes) und schiebt erst dann `main` - so sieht kein
   Unraid-Server eine neue `.plg`, bevor ihr Paket existiert. Zum Schluss lädt er das veröffentlichte
   Paket herunter und vergleicht seine MD5 mit `costrel.plg` auf `main`.

Das Paket wird nirgends sonst neu gebaut: Gleiche Quellen können mit einer anderen liblzma andere
Bytes ergeben, so gehört die MD5 in `costrel.plg` konstruktionsbedingt zu genau dieser Datei
([docs/ARCHITECTURE.md](docs/ARCHITECTURE.md), „Build, install, release“).

**Lokaler Test-Build** (für einen Testserver, siehe [Installation](#installation)), im selben
Container-Image wie der Workflow:

```bash
cp costrel.plg /tmp/costrel.plg.orig       # der Build trägt Version und MD5 in costrel.plg ein
podman run --rm -v "$PWD":/src -w /src \
  docker.io/library/python:3.12-slim@sha256:4a68d3169325c47e1bafbb86425220f03fbdff6f079a419e8d39407183288217 \
  bash -c 'export DEBIAN_FRONTEND=noninteractive; apt-get update -qq && apt-get install -y -qq libxml2-utils >/dev/null && bash ./build.sh <version>'
cp /tmp/costrel.plg.orig costrel.plg       # nicht zum Committen
```

Der Build schreibt `build/costrel-<version>-noarch-1.txz` und `build/local/costrel.plg` (eine
`file://`-URL für eine Testinstallation). Der Digest legt das `linux/amd64`-Image fest (GitHubs
Runner sind amd64); auf SELinux-Rechnern `--security-opt label=disable` ergänzen. Unter Linux mit
`python3`, `xmllint` und GNU-Werkzeugen geht auch direkt `./build.sh <version>`.

Versionen sind Kalenderdaten (`JJJJ.MM.TT`); weitere Releases am selben Tag bekommen einen
Buchstaben: `JJJJ.MM.TTa`, `…b` usw. Test-Builds heißen `JJJJ.MM.TTbeta`, `beta2`, … (nie mit `-`).
Unraid vergleicht Plugin-Versionen als Zeichenketten, also kommt `2026.12.09a` nach `2026.12.09` und
eine Beta nach dem Release ihres Tages.

---

## Mitmachen / Tests ausführen

`dev/ct.sh all` lässt den Lint (`bash -n`, `shellcheck`, `php -l`, `perl -c`, JS-Syntax, `xmllint`)
und die Regressionssuite in einem Wegwerf-Container mit rootless Podman laufen (Ubuntu 24.04; das
Image entsteht beim ersten Aufruf aus `dev/test-image/Containerfile`). Die Suite läuft als root in
einer Kopie des Checkouts, speist emhttpds Zustand aus Fixtures, die auf einem echten Unraid 7.4.1
aufgenommen wurden (darunter jede Stufe eines Disk-Tauschs ohne Parity), und nutzt Fakes für
`mountpoint`, `find`, `emcmd` und `at`. Die CI (`.github/workflows/ci.yml`) lässt beides bei jedem
Push und Pull Request laufen, in Ubuntu 24.04 mit den Paketen desselben Containerfile.

Was ein echtes Blockgerät, XFS, udev oder emhttpd braucht, läuft in der Unraid-Test-VM
(`dev/vm/vm.sh`, KVM/libvirt, bootet von einem echten USB-Stick mit Trial-Lizenz):
Sicherungsplatten sind virtuelle Platten, die per USB eingesteckt werden, ein Ausfall ist
`vm.sh fail-disk N`. Einzelheiten: [docs/TESTUMGEBUNG.md](docs/TESTUMGEBUNG.md).

---

## Lizenz

MIT - siehe [LICENSE](LICENSE).
