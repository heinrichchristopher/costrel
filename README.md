<img src="icons/costrel-color.png" width="96" align="right" alt="Costrel">

# Costrel – cold backup of an Unraid array to USB disks, and a guided restore

[![CI](https://github.com/heinrichchristopher/costrel/actions/workflows/ci.yml/badge.svg)](https://github.com/heinrichchristopher/costrel/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

**Install** (Unraid → Plugins → Install Plugin):

```
https://raw.githubusercontent.com/heinrichchristopher/costrel/main/costrel.plg
```

*Deutsche Fassung: [README.de.md](README.de.md)*

Costrel is built for one situation: an array without parity, a data disk dies and is replaced.
Costrel then knows what was on it, which cold disk holds which part, and what was never backed
up, and it leads you through bringing it back, one cold disk after the other.

The cold disks are ordinary hard disks in a USB dock, formatted with plain XFS that any Linux can
read. Each share you back up (a *source*) is cut into *units*, one folder at a fixed depth (a film
collection, a TV show), and each unit lives on exactly one cold disk of its *set*. Plug a cold disk
in, Costrel backs up what changed for it, puts it to sleep and tells you it can go back into the
cupboard. In between, a watcher keeps track of what is pending for each disk, without ever waking
a disk to find out.

**Development.** Built in close collaboration with Claude (Anthropic). The concept, architecture
decisions, all testing on real hardware (an Unraid box with a USB dock and the cold disks that
old scripts used to back up) and every design and safety call were mine; Claude wrote code under that
direction, ran a regression suite in a container and every step in an Unraid 7.4.1 test VM with
real emhttpd, array, udev and hot-plugged disks, and went through a QC pass against the old
scripts and a code review.

---

## Contents

- [Why Costrel](#why-costrel)
- [Screenshots](#screenshots)
- [Installation](#installation)
- [Terms](#terms)
- [Features](#features)
  - [Setting up a cold disk](#setting-up-a-cold-disk)
  - [Assignment](#assignment)
  - [Watcher and pending changes](#watcher-and-pending-changes)
  - [Backup run](#backup-run)
  - [Verify](#verify)
  - [Restore](#restore)
  - [Exclusions](#exclusions)
  - [Dashboard tile, notifications and reminders](#dashboard-tile-notifications-and-reminders)
  - [History & Logs](#history--logs)
  - [Language](#language)
- [What is on a cold disk](#what-is-on-a-cold-disk)
- [Safety nets](#safety-nets)
- [Options](#options)
- [Command line](#command-line)
- [Files and locations](#files-and-locations)
- [First-time setup – recommended path](#first-time-setup--recommended-path)
- [Known limitations](#known-limitations)
- [Requirements](#requirements)
- [Repository layout](#repository-layout)
- [Releasing](#releasing)
- [Contributing / running the tests](#contributing--running-the-tests)
- [License](#license)

---

## Why Costrel

Without parity, a dead array disk simply takes its files with it: they vanish from
`/mnt/user/<share>`, and nothing in Unraid says what they were. A plain mirror to an external disk
does not help either: its next run would see the files missing and delete them from the backup
too. Costrel is built around that moment:

- **No backup run on an incomplete array.** A missing, unmountable, replaced or unexpectedly empty
  array disk stops every run before it writes, and a brake stops any run that would delete or
  overwrite more than a small share of a cold disk.
- **It always knows what was where.** An inventory of every array disk is kept on the flash drive
  and on every array disk, so after a failure the list of what was lost still exists.
- **Nothing wakes up for nothing.** The watcher works from kernel events, the inventory reads only
  disks that already spin, and a backup run only touches the array disks that hold its changes.
- **Readable without Costrel.** GPT, one partition, XFS with a profile that any Linux from kernel
  5.15 mounts, the files in their normal folders.

---

## Screenshots

Taken from the Unraid 7.4.1 test VM with demo data, English language; with Unraid's German
language pack everything is German.

**Overview** - one card per cold disk: what is pending (open, it lists the units), when it was
last plugged in, backed up and verified, how full it is. Here `media-2` is being backed up for
the first time and `media-3` is only planned.

![Overview](docs/images/overview.png)

**Dashboard tile** - the same status chips, one line per cold disk with what is pending, the
progress of the running job, and which disk to plug in next.

![Dashboard tile](docs/images/tile.png)

**Sources & Assignment** - a source, its set of cold disks with their fill, and every unit with
the cold disk it belongs to.

![Sources & Assignment](docs/images/assign.png)

**Restore** - in normal operation a probe: what would be lost if `disk1` failed now, which cold
disk would bring back what, and what was never backed up.

![Restore, probe plan](docs/images/restore.png)

**History & Logs** - per cold disk when it was last plugged in, backed up and verified; every
event with its result, and the log files.

![History & Logs](docs/images/history.png)

---

## Installation

Via Unraid's Plugins page, using the URL above. Costrel then lives under **Settings → Costrel**.

For a test without a GitHub release, build the package (see [Releasing](#releasing), "Local test
build") and install it on the server:

```bash
mkdir -p /boot/config/plugins/costrel
cp build/costrel-*.txz /boot/config/plugins/costrel/
cp build/local/costrel.plg /boot/config/plugins/
plugin install /boot/config/plugins/costrel.plg
```

The local `.plg` must be named `costrel.plg`: Unraid's `update_cron` only looks into the folder
named after the installed plugin.

With the first source Costrel creates its own share `costrel` (array disks only, no SMB, no NFS)
for the inventory copies on every array disk; it goes again with the last source. Uninstalling deliberately leaves the settings, the model and
the inventories under `/boot/config/plugins/costrel/` and the share in place.

---

## Terms

| Term | Meaning |
|---|---|
| **Source** | a share on the array that is backed up, e.g. `media`. Several sources are possible, each with its own depth, set and exclusions. |
| **Unit** | a folder at the source's depth, e.g. `Movies/Alien Collection` at depth 2. The depth defaults to the share's split level, so a unit lies on one array disk and goes to one cold disk as a whole. Loose files above that depth form a unit `<folder>/(files)`. |
| **Cold disk** | a registered external disk, recognised by its serial number, the UUID of its file system and a marker file - all three must match. |
| **Set** | the cold disks of one source, in order (`media-1`, `media-2`, …). A cold disk belongs to exactly one source. |
| **Array inventory** | the list of source files per array disk: on the flash drive and as a copy on every array disk. |
| **Cold inventory** | the list of files on a cold disk, written after every run: on the disk itself and on the flash drive. |

---

## Features

### Setting up a cold disk

**Overview → Set up a disk** lists every attached disk with a verdict. Only USB disks of at least
1 GB that are blank, or a retired cold disk of Costrel, can be chosen; array and pool disks, the
boot device, mounted disks and an RDX dock registered in [Shive](https://github.com/heinrichchristopher/shive)
are never offered, whatever the connection. Setting up erases the disk (confirmed by typing its
label): GPT, one partition, XFS with the `lts_5.15` profile (`mkfs.xfs` defaults of current
Unraid use features older kernels cannot mount), Costrel's marker and read-me files, then it is
registered. Every step rolls back on failure; nothing is registered half-way.

A set can be **planned** before the disks exist: label and size (e.g. `media-3`, 8 TB). The
assignment counts planned disks like real ones; setting up a planned disk keeps its place in the
set, and from then on the real size of its file system counts.

### Assignment

New units go to the first disk of the set with room below its line (first fit, by path, numbers
in natural order). The **room left for growth** (default 7.5 % of each disk) is kept free for the
units already there: a TV show that gets a new season may use it, so not every season means a
move. Assignments are stable; nothing moves around because another disk was plugged in first.

- **A unit outgrows its disk:** it moves to another disk of the set. The old copy stays until the
  new one is written; the next run of the old disk deletes it.
- **The set is full:** a unit that fits nowhere is shown as *unprotected*, with an alert that the
  set needs another disk. A new (planned) disk at the end of the set takes the waiting units.
- **A unit larger than a disk:** split it one level deeper in the Assignment tab (its folders are
  assigned one by one); joining it back works the same way.
- **Renamed folders keep their disk**: the watcher sees the rename (or the inventory finds the
  same files under the new name), and the next run renames on the cold disk with `mv` instead of
  copying everything again.
- A unit can be moved to another disk by hand. No disk is ever filled beyond 98 % (adjustable).

The assignment is recomputed after every new inventory and before every run, and a new unit is
assigned as soon as the watcher reports it - not when a disk happens to be plugged in.

### Watcher and pending changes

`costrel-watch` follows `/mnt/user/<share>` of every source through inotify (its own small
reader, because `inotifywait` silently drops a full event queue). Writes, renames and deletions
land in a journal in RAM, saved to the flash drive at most hourly and when the array stops. From
it Costrel shows per cold disk what is **pending**: new and changed units, their size, since when.
A unit only counts once it has been quiet for a while (default 10 minutes), so a copy in progress
does not show up as "new, 2 GB".

No disk is read for any of this. Setting up inotify watches on a cold directory cache would wake
every disk of the share, so the watcher starts with the array (when the disks spin anyway) or once
every array disk with source files is spinning. A gap (event overflow, a crash, a reboot) marks the
journal *incomplete*; the next run of a cold disk then compares all of its units once.

The **array inventory** runs opportunistically: every 15 minutes Costrel reads the spin state of
each disk and scans a disk only when it spins anyway and its scan is older than 24 hours, plus at
array start and on request (the *Inventory* chip). It warns when a disk was never spinning for 14
days. Forcing a scan of sleeping disks is an option, never the default.

### Backup run

```
plug in ─► udev ─► at ─► costrel-auto ─► costrel-run
  precheck: known disk (serial + XFS UUID + marker)? array started and every array disk in place,
            healthy, mounted, the one the inventory knows, not empty where the inventory has data?
            source not empty? no restore open?
  mount ─► renames (mv) ─► dry run per unit ─► brake ─► deletions ─► rsync per unit
  cold inventory, COSTREL-INHALT.txt ─► unmount ─► sleep ─► detach ─► "can be removed"
```

- **Fast run.** With a complete journal a run compares only the units that saw a change; the
  array disks that hold nothing pending stay asleep. Every fifth run (adjustable), the first one,
  and any run after a journal gap compares every unit.
- **One array disk after the other.** Units are copied in the order of the array disk they lie on,
  so in a long first run each disk spins up once for its block instead of dozing off between its
  units. Units new to the cold disk are compared right before their copy, not all at the start.
- **The brake.** If a run would delete or overwrite more than 2 % of a cold disk's files or 5 % of
  its data (adjustable), nothing is written and you get an alert; **Release once and run** lets
  it pass. Overwritten files count like deleted ones: after an encryption trojan the old versions
  would be gone from the backup just the same. Recognised renames and moves do not count.
- **Deletion rules.** A file deleted inside a unit is deleted at the next run (and counts for the
  brake). A whole unit that left the array stays on the cold disk for 30 days (adjustable, 0 =
  mirror at once) - a safety margin for an accidental delete by Sonarr, Radarr or a slip of the
  mouse. Folders on a cold disk that no unit explains are reported, never deleted.
- **Stop and resume.** **Stop** ends the copy at once (the partial file is kept), unmounts, puts
  the disk to sleep and detaches it. The next run continues where it stopped. A pulled disk or a
  stopped array is handled the same way.
- **One job at a time.** Two docks: the second disk waits in a queue. While a run, verify or
  restore works, no inventory starts on the array.
- **Eject.** A disk that is plugged in without a job (automatic start off, after an error) is put
  to sleep and detached with one click.

rsync runs with `-aAXH` and a partial directory on the cold disk; SELinux labels are not copied.

### Verify

**Verify** compares every file of a cold disk with the array by checksum (`rsync -n --checksum`),
array disk by array disk, with the cold disk mounted read-only. It can be stopped and continues
where it stopped; **Discard** starts over. Optionally it runs after the backup run when the last
verify is older than N days.

What simply is not backed up yet (new, changed or deleted on the array) counts as *pending*, not as
a difference. A **difference** is a file with the same size and modification time on both sides but
different content. XFS has no data checksums, so Costrel cannot tell which side is right: it lists
both sides and never repairs anything by itself.

### Restore

The **Restore** tab notices a failure from Unraid's own disk states (a disk missing, a new disk
assigned, a new configuration, a disk that is not the one the inventory knows), and an array disk
can also be marked as replaced by hand. From then on Costrel is in **restore mode**: no backup
runs, cold disks are mounted read-only.

1. **Unraid's part.** Without parity you assign the new disk, run *Tools → New Config*, start the
   array and format the new disk yourself. The tab shows these steps for the state the array is
   in, and already with the array stopped (from the flash copy of the inventory) what was on the
   disk. Costrel never clicks anything in Unraid.
2. **The plan.** Lost = everything Costrel knows (the newest inventory of every disk plus the
   journal: added, renamed, deleted) minus what is in `/mnt/user/<share>` today, split by the cold
   disk that holds it, shown as units. Files that were never backed up become a **re-acquire
   list** (download as text).
3. **Per cold disk.** Plug it in, start its restore: every lost file goes back to the slot it was
   on (`/mnt/diskN/<share>`), with `rsync --files-from --update`, never `--delete` and never over a
   newer file. A space check comes first; if the new disk is smaller, the files can go through
   `/mnt/user` instead and Unraid places them. Then every restored file is read back from the
   disk (page cache dropped first) and compared by checksum. Stoppable and resumable.
4. **Finish.** Refused while a cold disk still has files to restore or something restored is
   unchecked or differs (it can be forced). The report and the re-acquire list go to the flash
   drive, the new disk becomes the one the inventory knows, restore mode ends.

In normal operation the tab offers a **probe**: what would be lost if a given disk failed now,
from the inventory and the cold inventories, without touching any disk.

### Exclusions

Per source, rsync-style patterns such as `.Trash*/`, `*.partial`, `@eaDir/`. Excluded files are
not pending and appear in a restore plan as "deliberately not backed up", not as lost. Costrel's
matcher is kept equal to rsync's by the test suite. A changed exclusion makes the next run compare
every unit once.

### Dashboard tile, notifications and reminders

The tile shows the status chips (start when plugged in, watcher, inventory, what is in no cold
backup, what runs now), one line per cold disk with its light, when it was plugged in, what is
pending and how full it is, the progress bar of a running job, and which disk to plug in next. The
overall light turns red on a failed, braked or full run, a verify difference, changes that wait
too long for their disk, a full set, a failing array check or restore mode; yellow on a stopped
run, a disk never backed up or long not plugged in, an incomplete journal or an old or incomplete
inventory. It refreshes every 30 seconds, a running job every 3.

Notifications go through Unraid's own system: a run that ended ("media-2 can be removed"), a
failure, the brake, a cold disk plugged in while nothing could start. **Reminders** follow what is
pending, not the calendar: when the oldest pending change of a disk is older than 14 days, and a
gentle one after 90 days without plugging a disk in, so that it spins now and then.

### History & Logs

Per cold disk when it was last plugged in, backed up and verified; every setup, run, verify,
restore and plug-in with its result; the log files of every part.

### Language

Costrel follows Unraid's display language: with the German language pack installed and active,
the tabs, the tile, all messages and the notifications are German; with any other language they
are English. Logs always stay English.

---

## What is on a cold disk

```
/
├─ COSTREL-INHALT.txt          the units on this disk, date, size - for people
├─ LIESMICH.txt                what this disk is and how to read it without Unraid
├─ .costrel/
│   ├─ disk.json               identity (Costrel id, label, source)
│   └─ manifest.tsv.gz         file list: path, size, mtime
└─ media/                      full paths from the share's root
    ├─ Movies/Alien Collection/…
    └─ TV/…
```

The disk mounts on any Linux from kernel 5.15 (`mount /dev/sdX1 /mnt`) and the files are just
there. Costrel itself mounts it under `/mnt/addons/costrel/<label>`, writable for a run, read-only
for verify and restore.

---

## Safety nets

| Situation | Response |
|---|---|
| An array disk is missing, disabled, unmountable, replaced or empty | no backup run starts; "array incomplete - restore mode?" |
| A run would delete or overwrite a lot | the brake: nothing is written until it is released once |
| A whole unit vanishes from the array | it stays on the cold disk for 30 days |
| A disk that only looks like the cold disk | serial, XFS UUID and marker file must all match |
| The array stops during a run, verify or restore | it is stopped and waited for; the next one continues |
| A cold disk is pulled mid-run | the run ends; the next run resumes, partial files included |
| Two cold disks plugged in | one after the other, through a queue |
| The array inventory is lost | it exists on the flash drive and on every array disk; lost only when all copies are |
| Watcher gap (overflow, crash, reboot) | journal marked incomplete, the next run compares every unit |
| A cold disk would be filled beyond 98 % | the unit is not copied |
| A restore meets a newer file | it is kept (`--update`); a restore never deletes |
| A file under a hostile name (`'`, `"`, `[REC]`, `$`, leading `-`, umlauts, `·`) | file lists are NUL-separated; such names are mandatory test cases |

---

## Options

**Settings → Costrel → Options**, for every source and cold disk:

| Group | Setting | Default |
|---|---|---|
| Automation | Start when plugged in | yes |
| | Verify when plugged in, when the last verify is older than | 0 days (never) |
| | Full comparison every | 5 runs |
| Reminders | Pending changes older than | 14 days |
| | Not plugged in for | 90 days |
| | Inventory older than | 14 days |
| Assignment | Room left for growth | 7.5 % |
| | Never fill a disk beyond | 98 % |
| Brake | Files deleted or overwritten | 2 % |
| | Data deleted or overwritten | 5 % |
| | Keep vanished folders | 30 days |
| Watcher and inventory | Pending once quiet for | 10 minutes |
| | Scan a spinning disk after | 24 hours |
| | Inventories on the flash | 3 |
| | Daily / weekly copies on the array | 7 / 4 |

Sources, their exclusions and the set are managed in **Sources & Assignment**.

---

## Command line

The scripts live in `/usr/local/emhttp/plugins/costrel/scripts/`; each explains itself in its
header. A disk is named by its label or its id.

```bash
costrel-run <disk> [--full] [--wait]        # backup run of a plugged-in cold disk
costrel-run stop | release | eject <disk>   # stop now / pass the brake once / sleep and detach
costrel-verify <disk> [--restart]           # verify; stop | show | discard <disk>
costrel-plan [--probe diskN]                # restore plan after a failure, or "what if"
costrel-restore <disk> [--user]             # restore from one cold disk; stop | show | mark diskN | finish [--force]
costrel-setup list | disk --serial <s> --disk <planned> --confirm <label>
costrel-inventory [--all | --force] [diskN…]
costrel-assign [--dry-run]
costrel-watch start | stop | update
```

`php /usr/local/emhttp/plugins/costrel/include/cli.php` answers the GUI's questions on the command
line as JSON (`source-list`, `disk-list`, `assign-show`, `watch-status`, `array-check`, …).

---

## Files and locations

| Location | Content |
|---|---|
| `/boot/config/plugins/costrel/costrel.cfg` | settings |
| `/boot/config/plugins/costrel/disks.json` | sources, cold disks, sets |
| `/boot/config/plugins/costrel/assign.json` | the assignment: unit → cold disk |
| `/boot/config/plugins/costrel/inventory/array/` | array inventory, newest generation and the two before it (gz) |
| `/boot/config/plugins/costrel/inventory/cold/` | the cold inventories (gz) |
| `/boot/config/plugins/costrel/journal.gz` | the watcher's journal (hourly when changed, at array stop) |
| `/boot/config/plugins/costrel/history.jsonl` | History & Logs |
| `/boot/config/plugins/costrel/restore/` | an open restore, reports and re-acquire lists of finished ones |
| `/boot/config/plugins/costrel/used_ids` | every id ever handed out (never reused) |
| `/mnt/diskN/costrel/inventory/` | a copy of the whole array inventory on every array disk (share `costrel`, not exported) |
| `/var/local/costrel/` | run state, locks, the journal, plans (RAM) |
| `/var/log/costrel/` | logs (RAM) |

Everything durable lives on the flash drive, written only when it changes; everything else is in
RAM.

---

## First-time setup – recommended path

1. **Install** and add a source in **Sources & Assignment** (the depth defaults to the share's
   split level).
2. **Let the first inventory read every array disk.** Cold disks can be planned once every array
   disk was read; the *Inventory* chip or the dialog reads the sleeping ones too.
3. **Plan the set**: one planned disk per real disk with its size, then look at the assignment and
   the fill - does the set suffice, or does it need another disk?
4. **Set up the disks one at a time**: plug in, **Set up a disk**, and let its first run finish
   before you erase the next one. If those disks held an older backup, only one disk's part is
   ever without a cold copy that way.
5. **Look at a probe** in the Restore tab: "what if disk2 failed?"
6. **Verify** each disk once.

---

## Known limitations

- **No "replace a cold disk" wizard and no "retire a cold disk" yet.** If a cold disk dies, its
  units are unprotected until a new disk has taken them over and run.
- **No SMART snapshot on plug-in yet**, and no "remove now" for a vanished unit before its 30 days
  are over (it is deleted by the run after them).
- **Writes past the user share** (a container writing to `/mnt/diskN/…`) are not seen by the
  watcher; the next inventory of that disk finds them.
- **The depth of a source cannot be changed** (every unit would be cut anew): remove the source
  and add it again, which works only without cold disks.
- **Exclusions:** no `**` and no backslash (rsync and Costrel's matcher would read them
  differently).
- **USB only.** A SATA hot-swap bay would work technically, but it is not tested.
- **The read-me files on a cold disk are German** (`LIESMICH.txt`, `COSTREL-INHALT.txt`).
- Folder modification times are not restored.

---

## Requirements

Unraid 7.4 or newer (tested with 7.4.1). Binaries used: `php`, `perl`, `jq`, `rsync`, `flock`,
`find`, `mkfs.xfs`, `sgdisk`, `wipefs`, `blkid`, `lsblk`, `hdparm`, `udevadm`, `at` - all included
with Unraid. A USB dock for the cold disks.

---

## Repository layout

```
costrel.plg                     installer manifest
build.sh                        builds the .txz package and patches version/MD5 into costrel.plg
CHANGES.next.md                 changelog of the next release (see Releasing)
LICENSE                         MIT
.github/                        CI (lint + suite), the Release workflow, changes-next.sh, Dependabot
src/usr/local/emhttp/plugins/costrel/
  Costrel*.page                 WebGUI (Settings → Costrel; tabs) + CostrelDashboard.page (tile)
  include/array.php             the array check: is every array disk in place?
  include/inventory.php         array inventory (generations, copies on the flash and every disk)
  include/model.php             sources, cold disks, sets
  include/assign.php            the assignment (first fit, buffer, moves, renames, split/join)
  include/exclude.php           exclusions, a matcher equal to rsync's
  include/journal.php           the watcher's journal, pending per cold disk
  include/run.php, verify.php   decisions of the backup run and the verify
  include/cold.php, plan.php    cold inventory, restore plan
  include/restore.php           restore per cold disk
  include/setup.php             "set up a disk"
  include/auto.php              udev rule, queue, cron, reminders
  include/status.php, progress.php, history.php   what the tabs and the tile show
  include/cli.php, api.php      the CLI used by the scripts, the GUI's endpoint (one rule, one place)
  include/i18n.php, notify.php, lang/   German translation (on the way out), notifications
  scripts/costrel-*             run, verify, restore, plan, setup, inventory, assign, watch, auto, trigger, share
  scripts/lib/                  shared shell parts (attach, run, verify, restore)
  event/                        Unraid array hooks (disks_mounted, unmounting_disks, stopping)
docs/KONZEPT.md                 the concept (German): behaviour, decisions
docs/ARCHITECTURE.md            how it works, the rules per subsystem, the bug log
docs/ANNAHMEN.md                which assumptions about Unraid were checked, and how (German)
docs/TESTUMGEBUNG.md            the test environment: container, Unraid VM (German)
preflight/                      read-only checks for a real box before installing (German)
dev/                            test container, Unraid test VM, icon drawing
test/                           regression suite, fixtures from a real Unraid 7.4.1, fakes
icons/                          logo (colour = README, line-art = the plugin's icon)
```

---

## Releasing

Releases are built on GitHub by the **Release** workflow (`.github/workflows/release.yml`), never
on a local machine:

1. Along the way, every user-visible change adds its line to `CHANGES.next.md` (`- ...`, English,
   as Unraid users read it under Plugins). That file is the changelog of the next release; merge it
   into `main` with the changes. Leave `costrel.plg` alone - the workflow writes the changelog
   entry, `version` and `pkgMD5`; do not commit a `costrel.plg` a local test build has patched.
2. On GitHub: **Actions → Release → Run workflow**, branch `main`, enter the version. Tick
   **Only test and build** for a dry run: nothing is published, and the package can be downloaded
   from the run (artifact) to try it on a test box first.
3. The workflow checks the version (format, not in the future, newer than the current one, notes in
   `CHANGES.next.md`, not released yet), runs lint and the regression suite, puts the notes as
   `###<version>` into the `<CHANGES>` block of `costrel.plg`, builds the package once in a pinned
   container, commits `costrel.plg` with the new changelog entry, version and MD5 together with the
   emptied `CHANGES.next.md`, tags it, creates the GitHub release with the package attached (the
   notes become the release notes) and only then pushes `main` - so no Unraid server sees a new
   `.plg` before its package exists. At the end it downloads the published package and compares
   its MD5 with `costrel.plg` on `main`.

The package is never rebuilt anywhere else: identical sources can give different bytes with another
liblzma build, so the MD5 in `costrel.plg` belongs to this one file by construction
([docs/ARCHITECTURE.md](docs/ARCHITECTURE.md), "Build, install, release").

**Local test build** (for a test box, see [Installation](#installation)), in the same container
image as the workflow:

```bash
cp costrel.plg /tmp/costrel.plg.orig       # the build patches version and MD5 into costrel.plg
podman run --rm -v "$PWD":/src -w /src \
  docker.io/library/python:3.12-slim@sha256:4a68d3169325c47e1bafbb86425220f03fbdff6f079a419e8d39407183288217 \
  bash -c 'export DEBIAN_FRONTEND=noninteractive; apt-get update -qq && apt-get install -y -qq libxml2-utils >/dev/null && bash ./build.sh <version>'
cp /tmp/costrel.plg.orig costrel.plg       # not for committing
```

The build writes `build/costrel-<version>-noarch-1.txz` and `build/local/costrel.plg` (a `file://`
URL for a test install). The digest pins the `linux/amd64` image (GitHub's runners are amd64); on
SELinux hosts add `--security-opt label=disable`. On Linux with `python3`, `xmllint` and GNU tools,
`./build.sh <version>` also works directly.

Versions are calendar dates (`YYYY.MM.DD`); further releases on the same day get a letter suffix:
`YYYY.MM.DDa`, `…b`, and so on. Test builds are `YYYY.MM.DDbeta`, `beta2`, … (never with a `-`).
Unraid compares plugin versions as strings, so `2026.12.09a` sorts after `2026.12.09`, and a beta
after the release of its day.

---

## Contributing / running the tests

`dev/ct.sh all` runs the lint (`bash -n`, `shellcheck`, `php -l`, `perl -c`, JS syntax, `xmllint`)
and the regression suite in a throwaway rootless Podman container (Ubuntu 24.04; the image is built
from `dev/test-image/Containerfile` on first use). The suite runs as root in a copy of the checkout,
feeds emhttpd's state from fixtures recorded on a real Unraid 7.4.1 (including every stage of a
disk replacement without parity), and uses fakes for `mountpoint`, `find`, `emcmd` and `at`. CI
(`.github/workflows/ci.yml`) runs both on every push and pull request, in Ubuntu 24.04 with the
packages of the same Containerfile.

Anything that needs a real block device, XFS, udev or emhttpd runs in the Unraid test VM
(`dev/vm/vm.sh`, KVM/libvirt, booting a real USB stick with a trial licence): cold disks are
virtual disks hot-plugged over USB, a failure is `vm.sh fail-disk N`. Details (German):
[docs/TESTUMGEBUNG.md](docs/TESTUMGEBUNG.md).

---

## License

MIT - see [LICENSE](LICENSE).
