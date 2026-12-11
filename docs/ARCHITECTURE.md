# Costrel – Architecture

How Costrel works and the rules that keep it correct, per subsystem, as it is now. Behaviour is
decided in `docs/KONZEPT.md` (German); this file is about the code. Section 13 lists the known
limits, section 14 is a compact bug log.

All shipped code lives under `src/usr/local/emhttp/plugins/costrel/`. Bash orchestrates, PHP holds
the decisions; scripts reach PHP only through `include/cli.php`, the GUI only through `include/api.php`.

| File | Role |
|---|---|
| `include/base.php` | paths, settings (`costrel.cfg`), ids (`used_ids`), Unraid ini parser, atomic write-if-changed, JSON for files (`costrel_json`), TSV escaping |
| `include/array.php` | the array as emhttpd reports it, and the check before every run |
| `include/model.php` | `disks.json`: sources, cold disks, retired slots; one write path |
| `include/exclude.php` | exclusions per source: the pattern language, its check, the matcher, the rsync rules per unit |
| `include/inventory.php` | array inventory: units, generations, copies, retention, the share `costrel` |
| `include/assign.php` | assignment table `assign.json`: units → cold disks |
| `include/cold.php` | cold inventory: what a cold disk holds (format, record, load) |
| `include/plan.php` | restore plan: lost files, where each lies, lists for rsync |
| `include/setup.php` | "set up disk": which attached disk may become a cold disk, the files put on it |
| `include/run.php` | backup run: plan per unit, brake, commit of moves and deletions, COSTREL-INHALT.txt |
| `include/verify.php` | verify: units of a disk, what a difference means, resumable cycles, state |
| `include/restore.php` | restore: ready?, items per cold disk and target, space, check result, state, finish |
| `include/journal.php` | the watcher's journal (format, events, prune, pending per cold disk) and its reader |
| `include/auto.php` | automation: udev rule, plug-in match and plan, cron file, reminders |
| `include/cli.php` | command line for the scripts (list of commands in its header) |
| `include/api.php` | the GUI's endpoint: GET reads, POST changes (CSRF); ops in its header |
| `include/status.php` | the state of the Overview and the tile: pure builder + loader that wakes no disk |
| `include/progress.php` | the job that runs now and how far it is (reads only) |
| `include/notify.php` | the end of a run, verify or restore in words: notification (level, subject, lines) and log line |
| `include/history.php` | the history (`history.jsonl`: plug-ins, runs, verifies, restores, setups), "last plugged in" (`seen.json`), the log files for the GUI |
| `include/gui.php`, `include/head.php`, `include/i18n.php`, `include/lang/de_DE.json` | asset versions, CSRF token, settings form; what every page loads; language rule, catalog, reverse translation, tab titles |
| `Costrel.page`, `CostrelOverview.page`, `CostrelAssign.page`, `CostrelRestore.page`, `CostrelHistory.page`, `CostrelSettings.page`, `CostrelDashboard.page` | the menu entry and its tabs (Overview, Sources & Assignment, Restore, History & Logs, Options); the dashboard tile |
| `js/costrel.js`, `js/costrel-overview.js`, `js/costrel-assign.js`, `js/costrel-restore.js`, `js/costrel-history.js`, `js/costrel-tile.js`, `css/` | shared helpers (`Costrel.util`, `Costrel.cfg`, `Costrel.prog`), the Overview, the Assignment tab, the Restore tab, the History & Logs tab, the tile; Shive's styles with the prefix `costrel-` |
| `scripts/lib/common.sh` | PATH for cron, paths, `log` (with rotation), `die` |
| `scripts/costrel-inventory` | scans the array disks (find) and hands the lists to PHP |
| `scripts/costrel-share` | sets up the share `costrel` through emhttpd (`emcmd`) |
| `scripts/costrel-assign` | recomputes the assignment, logs placements, moves, warnings |
| `scripts/costrel-plan` | restore plan after a failure, or `--probe diskN` |
| `scripts/costrel-setup` | lists attached disks with a verdict; formats and registers a cold disk |
| `scripts/lib/attach.sh` | a cold disk for a run, a verify or a restore: lookup, lock, checks, mount, unmount, sleep, detach, stop, notification |
| `scripts/costrel-run`, `scripts/lib/run.sh` | backup run of one cold disk: checks, mount, the run (lib), unmount, sleep, detach |
| `scripts/costrel-verify`, `scripts/lib/verify.sh` | verify of one cold disk: read-only, checksum per unit, resumable |
| `scripts/costrel-restore`, `scripts/lib/restore.sh` | restore from one cold disk (copy, check), `show`, `finish` |
| `scripts/costrel-watch`, `scripts/costrel-inotify` | the watcher: start (A10 rule), stop, status; the inotify event source (Perl) |
| `scripts/costrel-trigger`, `scripts/costrel-auto` | the udev trigger and the job it queues through `at`; cron, reminders, array stop (section 10a) |
| `event/disks_mounted`, `event/stopping`, `event/unmounting_disks` | emhttpd events: watcher and inventory with the array; stop a job and the watcher before the unmount |
| `test/lint.sh`, `test/run.sh` | static checks; the regression suite (one `sec` per area; `test/*-cases.php` feed the pure functions) |
| `test/i18n.php`, `test/i18n-formats.py`, `test/note-cases.php` | translation checks: the catalog, every message format of the code, the end of every job (section 11b) |
| `.github/workflows/ci.yml`, `release.yml`, `.github/changes-next.sh` | CI (lint + suite) and the release (section 12) |

---

## 1. Array check (`include/array.php`)

- `costrel_array_read()` reads `var.ini` and `disks.ini` from `/var/local/emhttp`, data slots only
  (`type="Data"`, `diskN`); a slot that never held a disk (`DISK_NP`, empty `idSb`) is left out.
  Sizes are bytes (emhttpd writes KiB). Own ini parser (`costrel_ini_parse`): CRLF, quoted and
  unquoted sections, empty values.
- `costrel_array_check($array, $known, $retired)` is **the** check before every run and every
  inventory scan, and what the Restore tab shows. `$known` is slot → disk id + file count
  from the newest array inventory. Without parity a dead disk never turns red, so the disk id per
  slot compared with the inventory is what tells a replaced disk from normal operation.
- Stages, first problem wins: `unreadable`, `new_config` (NEW_ARRAY), `disk_missing`
  (DISK_NP_MISSING), `disk_wrong` (DISK_WRONG), `array_error` (any other state but STARTED/STOPPED),
  `replaced_unformatted` (started, not mounted, other id), `unmountable` (same id), `disk_error`
  (status not DISK_OK), `replaced` (mounted, other id), `disk_empty` (`fsEmpty=yes` but the
  inventory lists files), `slot_gone` (a known slot left the array and is not retired), `restoring`
  (a slot of a begun restore that looks normal again, until the finish; section 9); otherwise
  `stopped` or `ok`. `restore` is true when the state points at a failed and replaced disk; a disk
  that is merely unmountable with its old id is a repair case, not a restore.
- A slot that is new in the array (not in the inventory) is fine and only noted.
- Pinned by the fixtures `test/fixtures/unraid-7.4.1/0…6` (real emhttpd files of every step of a
  disk replacement) and by a run of all six steps with Unraid's emhttpd in the VM.

## 2. Array inventory (`include/inventory.php`, `costrel-inventory`)

- **Unit** = the folder at the source's depth (`costrel_unit_of`). Loose files above that depth
  form one unit per folder, keyed with a trailing slash: `Filme/` (loose files in `Filme`), `/`
  (share root). A real path never ends with a slash, so the key cannot clash with a folder; the GUI
  shows it as `Filme/(Dateien)`. Order everywhere: `costrel_unit_cmp` (natural, case-insensitive).
- **Generation** = the complete inventory of all slots in one gzip'd TSV (format in the header of
  `inventory.php`): per slot its disk id, scan time, file count and bytes used; per file slot,
  share, path, size, mtime (whole seconds), bytes used (`%b * 512`, like `du`). Paths are escaped
  (`\\ \t \n \r`), so a line is a record whatever the name; `#end <count>` proves completeness.
- **Missing slots** (`costrel_inv_missing`, pure): mounted array disks the newest inventory never read.
  The first inventory reads only disks that run, so with a sleeping disk it is incomplete. Status:
  `inventory.missing` and the warning `inventory_partial`; `op=assign` carries `inventory_missing`.
  `api.php` refuses `disk_plan` and `setup` of a new disk (`costrel_api_inventory_complete`) until
  nothing is missing - the assignment keeps what it placed, so a disk missing at the first
  placement would skew the set for good. The CLI stays open. `op=inventory` (POST, no job running;
  `wake=1`: all disks) runs `costrel-watch start` (`--now` with wake, else `--cron`) and then
  `costrel-inventory --force|--all --wait` detached: the watcher first, so its `since` lies before
  the scans (`watch.complete` needs that). The GUI dialog is `Costrel.util.inventoryDialog`, shared
  by the Overview (chip, Getting started) and the Assignment tab (banner, offered after `source_add`).
- **One run, one generation.** `costrel-inventory` lists every planned disk first, then hands all
  lists to one `inventory-update`. A run over four disks therefore writes the flash once and does
  not push older generations out (bug log 2026-12-02). A new generation is written only when a
  slot's list or disk id changed; scan times live in RAM (`/var/local/costrel/inventory-scans.json`).
- **Never record a disk in doubt.** Plan and update both refuse unless the array check is `ok`: a
  scan of a replaced, empty disk would record "nothing there" and push out what the inventory knows
  about the failed disk. Also refused: a slot that is not mounted (`mountpoint -q`, plus emhttpd's
  `fsStatus`), and a disk whose `find` fails (read errors must not become a shorter list). One bad
  disk does not stop the others of the run. The only way past a replaced disk is the end of a
  restore: `--accept=diskN` (from `costrel-restore finish`) takes the present disk as the known one
  and always scans it.
- **Never wake a disk.** The default plan takes only mounted, spinning disks whose scan is older
  than `INVENTORY_MAX_AGE_H`; `--all` ignores the age, only `--force` takes sleeping disks.
- **What the WebUI shows.** "Inventory read 5 min ago" is `status.inventory.scanned`, the oldest
  disk's scan (every disk at least that fresh); the generation's `created` moves only with a change,
  so it stays put after an unchanged scan (the chip's tooltip names it, with every disk's scan). The
  button runs `costrel-inventory --wait --report`: the report (`inventory-last.json`, RAM: pid and
  start at once, at the end read/changed/failed slots, refused, rc; written by an EXIT trap)
  gives `inventory.last` (`running` while its pid lives and it has not finished). The GUI shows
  "running…" and then one message with the result (`Costrel.util.inventoryDialog`); a slot neither
  read nor failed after "disks that run" was asleep. Cron and jobs write no report.
- **Copies.** Flash: `/boot/config/plugins/costrel/inventory/array/array-<UTC time>.tsv.gz`, the
  newest `INVENTORY_FLASH_KEEP` (3). Disks: `/mnt/diskN/costrel/inventory/array-<UTC time>-diskN.tsv.gz`,
  written only to disks that run anyway and pass the check, kept daily/weekly (`costrel_gfs_keep`,
  7/4); a disk that slept gets the newest generation the next time it runs. Copies are read only via
  `/mnt/diskN`, never `/mnt/user/costrel` (same-named files of several disks show once, A6).
- **Which copy counts** (`costrel_inv_latest`): the newest generation that loads completely among
  the flash and every mounted array disk; a truncated or corrupt file is skipped. With `$wake`
  false (the watcher, its status, the assignment it triggers) only the flash and spinning disks are
  read: the flash gets every generation first, the disks only copies.
- **Scan time** of a slot = when its `find` began (`inventory-update --started=<slot>:<epoch>`), not
  when it was recorded: a change during the scan lies after it and the journal (section 10) has it.
- Sources whose share is removed leave the inventory with its next change.

## 3. The share `costrel` (`costrel-share`)

Unraid makes a share of every top-level folder, so the folder for the disk copies must be a share
with its own settings. `costrel-share` sends the WebUI's form commands through `emcmd`
(URL-encoded): `cmdEditShare=Add Share` with array disks only, then, if the share is exported,
`changeShareSecurity`/`changeShareSecurityNFS` with export `-`. Unraid 7.4.1 creates a new share
unexported anyway (VM, 02.12.2026). Runs only with the array started; `costrel-inventory` calls it
before the copies, and the copies refuse while the share is missing or exported.

`costrel-share --remove` (spawned by `op=source_remove` when no source is left; it checks again
under the inventory lock) takes the share away like the WebUI's "Delete": it removes the
`inventory` folder on each mounted array disk (`share-dirs`), then sends
`cmdEditShare=Delete&shareName=costrel&shareNameOrig=costrel&confirmDelete=on`. emhttpd deletes
only a share that is empty (else 500) and that still has a folder: without one it logs "delete
share: costrel does not exist", answers 500 and keeps the `.cfg` (VM, 05.12.2026). So the empty
folders stay for emhttpd, which removes them on every disk and the `.cfg`; with no folder left
`share-forget` removes the `.cfg` itself. A folder that holds anything else keeps the share (exit 1,
logged). The flash inventory stays; the next source's inventory sets the share up again.

## 4. Model and assignment (`include/model.php`, `include/assign.php`)

- **Model** (`disks.json`, one write path `costrel_model_update`, validated as a whole): sources
  (share, depth, excludes), cold disks (label, source, state `planned|active|retired`, raw `size`,
  `capacity`, `order` = position in the set), retired array slots. Ids are 6-hex from `used_ids`,
  never digits only (PHP would make them int keys); code that compares a key casts it to string.
  A label names the mount point and the XFS label, so it is `[A-Za-z0-9][A-Za-z0-9._-]{0,11}` and
  unique among non-retired disks. The set of a source = its planned and active disks by `order`.
  A source is removed only while no disk (of any state) belongs to it (`costrel_source_remove`);
  a planned disk can change its label and size (`costrel_disk_edit`), a real one has both on the
  disk. The shares a source can be made of (`costrel_shares_free`) come from emhttpd's
  `shares.ini` and `/boot/config/shares/*.cfg`, never from listing `/mnt/user` (that reads every
  disk).
- **Sizes**: `costrel_size_parse` reads `8TB`/`8T` decimal (as disks are sold), `TiB` binary.
  A planned disk counts with `costrel_xfs_capacity(raw)` = raw × 0.99303 − log (raw/2048, at most
  2 GiB), measured in the VM (xfsprogs 7.3, `lts_5.15`, `df` after mount: 8 TiB → 99.28 % free;
  `xfs_db`'s `fdblocks` does not show the reflink reservation, `df` does). A real disk counts
  with its real free space, measured by "set up disk" after the format.
- **Assignment** (`costrel_assign_source`, pure; rules in the header of `assign.php`): stable
  entries; new units first-fit in set order (sorted by `costrel_unit_cmp`) up to the buffer line
  (`ASSIGN_BUFFER_PCT`, 7.5 %), the buffer being for growth; a disk whose own units outgrow
  `ASSIGN_HARD_PCT` (98 %) moves units away, most grown first (`size − base`), to the first disk
  with room below its line; no room: `disk = null` (unprotected) and `need_disk`. Load of a disk =
  its own units + old copies of units moving away (`from`), which stay until the new disk had a
  good run. Only an `active` disk holds copies: a move from a planned disk has no `from`, and a
  vanished unit whose disk is planned is dropped at once; otherwise it stays with `gone` and keeps
  its space until the deletion rules of the run remove it from the cold disk (section 7). A
  move ends in two phases: `ready` when the new disk has a good copy, then the old disk's run
  deletes its copy and clears `from`. The load rule is one function, `costrel_assign_load_of`
  (the assignment, a move by hand and the Assignment tab use it). A move by hand
  (`costrel_assign_set`) needs room below the target's hard limit (its own units and the old
  copies it holds), moving back before the handover cancels the move, a vanished unit is not moved.
- **Split / join** (`split` per source in `assign.json`, `costrel_unit_of(..., $split)`): a split
  unit is divided one level deeper; its own loose files become `<unit>/`. The parts first try the
  disk the unit was on; a part that has to go elsewhere becomes a move (its data is still on the
  old disk). Joining picks the disk that held most of the parts.
- **Renamed units** (KONZEPT, Randfälle): the entry moves to the new name and keeps its disk; every
  disk that holds a copy (`disk`, `from`, written) notes the old name in `renamed: {disk: old}` (a
  name already noted stays: renamed twice, the disk still has the first one; back to the old name:
  no mark). That disk's next run renames its copy (section 7) and clears the mark. A rename is
  recognised (`costrel_assign_renames_journal`) when the journal moved the unit's folder (or a
  parent) and the target is a unit of the inventory with no entry of its own, at the same depth
  (moved deeper or out is no rename); without the journal (`costrel_assign_renames_same`, folder
  units only) when every file of the old copy on a cold disk is in exactly one new unit under the
  same relative path, size and mtime. A split unit stays split under its new name
  (`costrel_assign_split_follow`). The inventory rows are read through the journal's moves
  (`costrel_journal_inv_rows`), so the units are today's names before the next scan.
- `costrel_assign_run` refuses without an array inventory and leaves a source alone whose share is
  not in the inventory yet (a source added after the last scan would otherwise lose all its units).
  `costrel-inventory` runs `costrel-assign --no-wake` after every new generation, `costrel-run`
  before every run (a rename the journal saw is followed even when the inventory did not need a new
  scan). `--no-wake`: inventory copies only from the flash and spinning disks.

## 4a. Exclusions (`include/exclude.php`)

- Patterns per source (`excludes` in the model, at most 64): a name pattern (no `/` but a trailing
  one) matches a file or folder name at any depth, a path pattern starts at the share's root, a
  trailing `/` means folders only; `*` `?` `[abc]` `[a-z]` `[!abc]`. Refused: backslash, `**`, a
  leading `/`, empty/`.`/`..` folders, other brackets, control characters; blanks at the ends are
  dropped. The model check refuses an invalid list written by hand. Set with
  `cli source-excludes` (or `--stdin`) and the API op `source_excludes`; a change records
  `excl_at`.
- **One language, two engines**: `costrel_excl_path()` (assignment, journal, restore plan) and
  rsync with the rules `costrel_excl_unit()` writes per unit (anchored at the unit's folder, a path
  pattern shortened by the folders the unit already is). `test/exclude-rsync.sh` compares both on
  a real tree with the awkward names; a matcher change must keep it green (it catches a wrong `?`,
  a folder-only rule applied to files, an unanchored path rule, a lost negation, a missed
  excluded unit).
- Excluded counts as deleted from the share. Run and verify use **hide rules** (`H`, merge file
  `excl/<i>` after the held files' `P` rules, `--from0`): the cold disk's copy is extraneous for
  `--delete`, so the next run deletes it and the brake counts it (a pattern added by mistake stops
  there). Never `-` rules or `--delete-excluded`: the latter would also delete through the loose
  files' `- /*/` rule, i.e. the other units' folders.
- A unit whose files are all excluded vanishes from the assignment (`gone`, grace period, its space
  counts) and carries `excluded: 1` while its files are still in the inventory; the tab shows
  "excluded" instead of "vanished". A unit whose folder is excluded but that still has a copy item
  (before the assignment ran) gets `- *`: nothing sent, nothing deleted.
- The journal does not count excluded paths as pending, touched or new units (a move only when
  both ends are excluded). Because the journal cannot see a pattern change, the next run of each
  disk of the source is full while `excl_at >= last_run.synced` (same second: full, the safe
  side); the Overview says so (`pending.excl`).
- The assignment's rename detection by identical files ignores excluded files of the old copy.

## 5. Cold inventory and restore plan (`include/cold.php`, `include/plan.php`, `costrel-plan`)

- **Cold inventory**: one gzip'd TSV per cold disk (format in the header of `cold.php`), on the
  flash under `inventory/cold/<disk id>.tsv.gz` and on the disk as `/.costrel/manifest.tsv.gz`. Made from the same find records as the array inventory (`costrel_inv_ingest`), run over
  `<mountpoint>/<share>`; only an `active` disk records one. `costrel_disk_register` turns a planned
  disk into an active one (serial, XFS UUID, real free space, raw size); "set up disk" calls it.
- **Lost** = every file of the newest array inventory minus what `find /mnt/user/<share>` lists today
  (`present` mode, array started, pools included). Before the array runs, and for `--probe diskN`,
  the plan is provisional: the files of those slots per inventory (`slots` mode). The slot a file
  was last on is for orientation; in present mode a lost file from a slot that did not fail is
  `unclear` (deleted or moved on purpose since the inventory, most likely) and is not restored.
- **Where from**: the disk the unit is assigned to, then the one it is moving away from, then any
  disk of the set whose cold inventory has the path. Same size and mtime = `ok`, otherwise
  `changed` (restored, with a hint); in no cold inventory = `none` (re-acquire list, with the disk
  it is assigned to).
- **Lists** in RAM (`/var/local/costrel/plan/`): `plan.json`, `<disk id>.files0` (NUL-separated
  paths relative to the cold disk's root, `<share>/<path>`, for
  `rsync -a --from0 --files-from=<list> <cold mount>/ /mnt/diskN/`), `none.txt` (one escaped path per
  line). The suite restores a name with tab and newline through such a list with real rsync.
- `costrel-plan` without `--probe` needs a failed disk (`restore` in the array check), else exit 3.
  Present mode needs the array started completely (`costrel_plan_mode`: md `STARTED` and fs
  `Started`, not while a disk is formatted; `cli plan-mode`); the Restore tab asks the same function
  which plan fits.
- **One plan at a time** (`locks/plan`, fd 4, `plan_lock` in `lib/common.sh`): costrel-plan waits for
  it. It deletes and rewrites `plan/`, so the Restore tab's plan could empty the lists between a
  restore's own plan and its `restore-prepare`: `costrel-restore` takes the lock, runs its plan with
  `COSTREL_PLAN_HELD=1`, and lets go once `restore-prepare` (or `restore-close`) has read it. The
  lock is released before anything that outlives the step (`run_rsync` closes fd 4 too).
- **Names**: a lost file is shown under its current name (after the journal's moves) and looked for
  on each candidate disk under that name, under the old name of a renamed unit that disk still has
  (`renamed`), and under the inventory's name; it is restored under the name the disk has. The
  lists carry the slot of each file (`<disk id>.slots0`, same order as `files0`): the restore
  takes it from there, since a renamed file is not under its inventory name.
- **Journal** (section 10): each inventory row is resolved through the journal's moves
  (`costrel_journal_resolve`, events after its slot's scan − `COSTREL_JOURNAL_SLACK`): present under
  the new name = not lost; lost = restored under the name the cold disk has; deleted after the scan
  = not lost (`deleted`); written after the scan = the journal's size and mtime decide ok/changed.
  Files the journal saw come after the scans and missing now count as `after`; in present mode they
  are lost with slot `''` (the restore puts them on the failed slot if exactly one failed, else
  asks for `--user`). `journal.complete` says whether the journal covers every scan (watcher alive,
  `since` ≤ the oldest scan); if not, the plan says files changed after the inventory may be missing.
- Excluded files (section 4a) that no cold disk has are `excluded` ("not backed up on purpose"),
  not `none`, and stay off the re-acquire list; an excluded file a cold disk still has is restored
  like any other. The space check on the new disk is the restore's (section 9).

## 6. Set up disk (`include/setup.php`, `costrel-setup`)

- **Facts in bash, verdict in PHP.** `costrel-setup` collects per block device: udev serial
  (`ID_SERIAL_SHORT`, else `ID_SERIAL` without `-N:N`), USB or not (`ID_USB_DRIVER`/`ID_PATH`), the
  by-id link (`usb-…` preferred), size, partition table and signatures (`blkid -p` on the disk and
  every partition the kernel sees), the number of signatures (`wipefs --no-act`: blkid prints nothing
  when it finds several), whether a probe failed (`unclear`), mounted (`findmnt -S`), holders
  (LUKS/md/dm), swap, the boot device.
  `blkid -p` reads the device itself, past every cache: it runs only on USB disks that are not
  assigned in Unraid (`cli unraid-names`, the device names in `disks.ini`); the others carry
  `"probed": false` and their content is `unknown` unless the serial is a known cold disk. Every
  run, verify and restore looks for its disk through this list, so probing all disks woke the
  whole array on each plug-in (VM: 28 sectors read per array disk).
  `costrel_setup_verdicts` decides; first reason wins: not USB, boot device, the RDX dock registered
  in Shive (`/boot/config/plugins/shive/rdx/rdx.cfg`: `DOCK_SERIAL` = full `ID_SERIAL`, or
  `DOCK_BYID`; also while Shive's RDX is off - owner's decision 02.12.2026), known to emhttpd (any
  `disks.ini` section, by device name and by disk id, the flash's `-0:0` stripped), mounted, in
  use, no or odd serial (`costrel_valid_serial`, the shell copy of the rule is in `costrel-setup`),
  under 1 GB, an active cold disk, foreign content. Allowed: blank (no partition table, no
  signature blkid names or wipefs counts, no partition the kernel sees, no failed probe), or an own
  retired disk (same serial) - the KONZEPT rule.
- **Addressed by serial, never by sdX**, confirmed by typing the label (`--confirm`). The verdict is
  computed twice: before anything happens and right before the first write (same device name,
  same size, still allowed, by-id link still pointing at it).
- **Phases with rollback** (Shive's RDX setup): PLAN (only for `--source/--label`: a new record at
  the end of the set) → WIPE → PARTITION (GPT, one partition, name `costrel`) → MKFS (`mkfs.xfs -c
  options=lts_5.15.conf -L <label>`) → MOUNT (`/mnt/addons/costrel/<label>`, real free space via
  `df`) → CONTENT (`/.costrel/disk.json`, `LIESMICH.txt`, `COSTREL-INHALT.txt`, `<share>/` 0777
  nobody:users) → UNMOUNT → REGISTER (`disk-register` with serial, XFS UUID, free space, raw size).
  Any failure: unmount, wipe the new table, remove a record made by PLAN; the id stays used. Tested
  in the VM with a failing `mkfs.xfs` and a failing `df` (after mount).
- After REGISTER: a reused retired disk's cold inventory is dropped (`cold-drop`, its data is gone),
  and `costrel-assign` runs, so the real capacity replaces the estimate.
- A read-only XFS mount (`mount -o ro`) still rewrites 5 bytes of the superblock (LSN, CRC) on a
  clean mount (VM, 02.12.2026); data blocks stay untouched. `blockdev --setro` on the partition
  prevents even that, if verify/restore ever need it strictly.

## 7. Backup run (`include/run.php`, `scripts/lib/run.sh`, `costrel-run`)

- **Checks before the disk is touched** (`lib/attach.sh`, shared with the verify): an active cold disk; the array check
  passes (no run with a missing, replaced or unmountable disk - KONZEPT "Kritischer Punkt"); a
  fresh `costrel-inventory` (only disks that run anyway); the disk attached exactly once (found
  by serial through `costrel-setup list`, the same rule), its XFS UUID as registered, nothing of
  it mounted; the source share not empty; after mounting at `/mnt/addons/costrel/<label>` the
  marker `/.costrel/disk.json` names this disk. One run or verify at a time (`locks/run`; `--wait`
  queues). **The array is the job's alone**: after `locks/run` a run, verify or restore waits for
  an inventory that runs and holds `locks/inventory` (fd 6) until it ends, so neither the cron
  inventory nor its copies onto the array disks start meanwhile (`costrel-inventory` exits 75; the
  next cron round scans). Its own inventory (the start of a run, the finish of a restore) scans
  without the lock (`COSTREL_INV_HELD=1`, exported by `cd_lock`); rsync gets fd 6 closed. A disk is named by id or label, the id first (`cd_disk_json`, like `costrel_disk_resolve`:
  a label may look like another disk's id).
- **Eject** (`costrel-run eject`, `op=eject`, the tile's "Eject"): a plugged-in disk without a job
  (AUTO_RUN off, after an error, only looked at) gets `sync`, `hdparm -y` and the sysfs delete of
  the end of a run (`cd_detach`). Refused while a job runs on it or waits for it, or while anything
  of it is mounted (`lsblk`); found by serial through `costrel-setup list` like `cd_find`. No
  automatic eject after a time (KONZEPT "Nach dem Lauf").
- **Fast or full** (`costrel_run_mode`, KONZEPT "Schnelllauf"): with the watcher alive and its
  journal's `since` not after the disk's `last_run.synced`, a fast run compares only: units the
  journal saw anything in after `synced` (`costrel_journal_touched`: writes, deletions, both ends of
  a move), units not on the disk yet, moving onto it, assigned to it after `synced` (a first copy
  cut short), with a rename mark for it, rename targets, units a held file leaves. Everything else
  is counted as `skipped` and not touched, so its array disk stays asleep. Full: no complete run
  yet, the journal incomplete, every `RUN_FULL_EVERY`-th run (default 5; `last_run.fast_runs`
  counts complete fast runs since the last complete full one) and `costrel-run --full`. Only a
  complete run moves the count. The log names the mode and its reason. A gap the journal cannot
  see (writing to `/mnt/diskN` past the user share, a damaged cold file) waits for the next full
  run or the verify.
- **Per unit** (`costrel_run_plan`, rules in the header of `run.php`): copy (disk = this),
  delete (move ready, or vanished longer than `RUN_GONE_GRACE_DAYS`), keep (within the grace
  period, move not ready), unknown files (reported, never deleted), unsafe names (skipped). One
  rsync per unit: `-aAXH --filter='-x security.selinux' --numeric-ids --delete-before
  --partial-dir=.costrel-partial`, loose files with `--filter='- /*/'` (subfolders are other units
  and stay protected). `--delete-before`: every deletion of the unit is done before the first
  file comes, so the space forecast may count it (rsync's default deletes folder by folder).
- **Units with nothing to do are not touched** (`idle` in `brake.json`: the dry run itemized
  nothing): no rsync, no folder. Only units that transfer file data (`data`: new or changed files)
  get the partial dir; times, rights and deletions run without `--temp-dir`.
- **ACLs and extended attributes** (`-A -X`, KONZEPT Engine; run, verify and restore alike): as
  root, `-X` copies every namespace. A SELinux label (`security.selinux`) is left out: Unraid has
  none, but a file with one (the suite's container) made every run end with rsync 23 where the
  target cannot set it. Through shfs, root also sees XFS's own form of an ACL,
  `trusted.SGI_ACL_FILE`; the cold XFS shows the same pair afterwards (VM), and a second run and
  a verify find no difference. Attribute-only changes are itemized with a leading `.` and are
  neither brake nor difference. A unit folder missing on the
  array (vanished since the inventory) is `vanished`: not copied, its copy kept.
- **Order**: scan of the disk → plan → dry run of every unit the brake counts → **brake** over all
  of them → if not braked: deletions (they make room) → per unit (the deferred ones: their dry run
  first) space forecast, then the copy → scan → cold
  inventory (flash + `/.costrel/manifest.tsv.gz`), `COSTREL-INHALT.txt`, assignment commit, `last_run`
  in the model. A braked disk is not written at all.
- **Brake** (`costrel_run_brake_eval`): lost = deleted files + overwritten files (old size from the
  disk), over the units that already have files there and are not moving onto it, against all
  files/bytes on the disk; over `BRAKE_FILES_PCT` (2) or `BRAKE_BYTES_PCT` (5) → stop. Counting
  overwrites goes beyond the KONZEPT's "löschen" (an overwrite destroys the cold version as well,
  e.g. encrypted files; owner's decision 02.12.2026, KONZEPT updated). `costrel-run release` = RAM flag, used up by the next
  braked run. A disk without files is never braked.
- **Moves** (two-phase): the new disk's good copy sets `ready` in the assignment; the next run of
  the old disk deletes its copy and clears `from`. Vanished units: after the grace period the run
  deletes the copy and the entry leaves the table once no copy is left.
- **rsync output** (`--itemize-changes --out-format='%i %l %n'`): every unprintable byte and a
  backslash before `#` come as `\#ooo` (`costrel_rsync_unesc`); names with newline, tab, UTF-8 are
  exact. The brake stats the old file on the disk (rsync prints the new size, 0 for a deletion).
- **Temp files** go to the unit's `.costrel-partial` (`--temp-dir`), not next to the files: a
  leftover after a crash is protected from `--delete` and left out of the scans, instead of being
  inventoried and braking the next run. After a complete copy the unit's leftovers are removed and
  the unit folder gets the source's time back (`touch -r`): making and removing the partial dir
  had changed it, so every later dry run listed `.d..t ./` for every unit and none was ever idle.
  A loose-files unit's folder also changes when the first run creates units in it; the next run
  corrects its time with an rsync that moves no data.
- **Space forecast** per unit, at the peak: growth (new files, changed files that get bigger) + the
  biggest changed file (rsync builds it next to the old one and renames it over) − deleted bytes ≤
  free − (100 − `ASSIGN_HARD_PCT`) % of the capacity (the
  hard limit of 98 %, the same the assignment keeps; `costrel_run_reserve`). Free
  space after `sync -f`: XFS releases deleted blocks in the background and `df` shows them only
  after a sync (VM, 6.18). If it fits only without the unit's interrupted transfers (rsync builds
  the new file next to the partial one), those are dropped first; a unit that does not fit at all
  drops them as well (they help only that unit) and is `nospace`.
- **Stop** (`costrel-run stop <disk>`, pid in `run/active.json`): TERM → `run_reap` ends rsync's
  process group and waits for all of it (the receiver moves the interrupted file into the partial
  dir), the disk is scanned and recorded as it is, unmounted, put to sleep, detached; status
  `stopped`, the next run continues. rsync runs under `setsid`, backgrounded + `wait`, lock fds
  closed.
- **After the run**: `ok`/`warning`/`stopped` → unmount, `hdparm -y`, `echo 1 > …/device/delete`
  (`--keep`: not after `ok`/`warning`, the notification then says "it stays attached"; a stopped run
  always gives the disk back), notification; `brake`/`nospace`/`error` → unmounted, stays attached, alert.
  Exit 0 / 3 / 1, 75 busy.
- **`last_run.synced`** = the start of the last run (its plan's `created`) that handled every unit:
  status `ok` or `warning`, no `warn` copies, the disk scanned afterwards. What the journal saw
  after it is pending for this disk (section 10); error, nospace, stopped keep the old value.
- **Renames** (`costrel_run_renames`, KONZEPT Löschregeln "Umbenannt → mv"): before the dry runs,
  each file on the disk is carried through the journal's moves since max(`synced`, `renamed_at`)
  (inclusive; a rename done twice finds its target taken and is skipped) and through the marks of
  renamed units (`renamed[this disk]`). If that gives another name in a unit this disk holds
  (`disk` or `from`), safe, not taken on the disk: `mv -T` there (`run_renames`, NUL list
  `rename.list0`, never over an existing file), so the dry runs see the disk as renamed and nothing
  is copied again. A file that went to a unit of another disk (or onto a taken name) is a
  recognised move: its deletion here does not count for the brake (`exempt0`, KONZEPT "Erkannte
  Umbenennungen und Umzüge zählen nicht für die Bremse"); one that left the share counts. A braked
  run undoes its renames newest first (`run_renames_undo`), so a braked disk is as it was. Done
  and kept (`ren.ok`): the commit clears the marks the plan used (not one set meanwhile) and
  `last_run.renamed_at` = the run's start. Folders made by an undo get default modes.
- **Held files** (owner's decision 02.12.2026, KONZEPT Randfälle): a file that went to a unit of
  another disk, or of no disk yet, is not deleted here until that disk has it - like a moving
  unit, there is never a moment without a cold copy. `costrel_run_renames` returns it as `away`;
  `costrel_run_plan` asks `$fate`: `gone` from the array → an ordinary deletion (counts); `there`
  (the new disk's cold inventory has it with this size and mtime, or that disk had a complete run
  since the file is held) → deleted as a recognised move (exempt); else `wait` → protected by an
  rsync rule `P /<path>` per copy item (`hold/<i>`, `--from0` merge file;
  `costrel_rsync_rule_escape`: literal without wildcards, else `\*?[` escaped - tested with
  backslash, `[REC]`, `*?`, trailing space, newline, leading `#`/`;`). A unit that would be
  deleted as a whole while it holds one is kept (`why: held`). The list outlives the journal's
  window: `inventory/cold/<disk>.held0` on the flash (NUL triples: path here, path on the array,
  since), rewritten by run-finish with what is still on the disk; held targets are carried
  through later moves. The verify protects them too (no pending deletion), and the restore plan
  finds such a file on the old disk under its old name (alias, like a renamed unit).
- **Order of the copies** (`costrel_order_by_slot`, KONZEPT "Backup-Lauf", Reihenfolge): array disk
  by array disk, in natural slot order (disk2 before disk10), by name within a disk; units on several
  disks, then units the inventory does not know, last. The slots come from the newest inventory on
  the flash (`costrel_inv_unit_slots`, wakes nothing). The plan is sorted before anything counts
  its indexes (`protect`, the dry runs, `run-items`); `order` holds the groups and the log names
  them ("order by array disk: disk1 (5 units), …", no line without an inventory of the share). The
  verify uses the same order (`costrel_verify_units`). Why: a long run in name order alternates the
  disks, and each spins down and up again between its units (the concern behind the old
  `spindown.sh`).
- **Deferred dry runs** (`costrel_run_deferred`): a unit with no file on the disk yet or moving onto
  it is `exempt` from the brake, so its dry run up front would only feed the space forecast - and
  wake its array disk at the start of the run, then again for the copy. Its dry run runs right
  before its copy instead (`run-items dry` leaves it out; `run-brake` puts the unit's inventory size
  in `need`/`xfer` and marks it `deferred`; `run-dry <disk> <i>` replaces that with the dry run's
  numbers). A first run (every unit new) then wakes each array disk once, in slot order. The units
  the brake counts are still compared up front (the brake needs all of them before anything is
  written); a fast run limits those to the touched ones.
- Not yet: "remove now" for vanished units, deleting unknown folders after confirmation
  (GUI), SMART snapshot at plug-in, "replace disk" (KONZEPT, "Offene Punkte").

## 8. Verify (`include/verify.php`, `scripts/lib/verify.sh`, `costrel-verify`)

- **Checks**: those of the run (`lib/attach.sh`), the array check included - a missing array disk
  would make all of its files look deleted. Mounted `ro,noatime` (XFS still writes a few superblock
  bytes, ANNAHMEN); the run lock is shared, so a run waits for a verify and the other way round.
- **Per unit** (`costrel_verify_units`: disk = this, present, safe name; moving away or vanished
  units are not maintained here): `rsync` with the run's options plus `--dry-run --checksum
  --stats`, loose units with the same filter. `--partial-dir` keeps interrupted transfers out.
- **What counts** (`costrel_verify_eval`): a `chg` line whose file has the same size and mtime on
  both sides = **differs** (a run would never notice: rsync copies on size or mtime); new, deleted,
  or changed with another size/mtime = **pending** (the next run). Metadata-only lines (`.f..t…`,
  equal content) do not count. Differences are listed (200 per unit, all counted) with size and
  mtime of both sides, paths that are not UTF-8 also as `b64`; never repaired.
- **Cycles** (resumable, KONZEPT "fortsetzbar"): `cycle` = id of the open cycle, every unit result
  records the cycle it belongs to; done = recorded in the open cycle with ok/differs/vanished. A
  new cycle is always greater than every earlier one (`last`): by time alone, two verifies in one
  second saw the last one's units as done. A stopped verify leaves the unit being checked open; an
  rsync error leaves it open too (status error). Complete → `complete` summary, `last_verify` in
  the model, `cycle` = 0. `--restart` opens a new cycle at once.
- **Discard** (`costrel-verify discard`, `op=verify_discard`, Overview menu "Discard the verify";
  owner's wish 08.12.2026: a verify started by mistake): `cycle` = 0 without a `complete`, so the
  next verify starts from the beginning. The unit results stay (what was seen: a difference found
  is still listed), `complete` and `last_verify` too. A verify of the disk that runs is stopped and
  waited for first (its end writes the state); the API spawns that case and answers `later`.
  The status reads only the head of the state file for `verify_open` (`costrel_verify_open`: the
  units after it may be megabytes); the tile shows "Open verify: paused".
- **State**: RAM `/var/local/costrel/verify/<id>.json` after every unit, flash
  `COSTREL_PLG/verify/<id>.json` at the end and at most every 30 min (8 TB = thousands of units);
  after a crash the units since the last flash write are verified again. `cold-drop` forgets it.
- **Outcome**: ok / stopped → detach; differs → alert, detach (nothing to keep it for); error →
  stays attached. Exit 0 / 3 / 1, 75 busy. `costrel-verify show` = progress, last complete cycle,
  every difference (JSON; the Overview names it when a verify found differences).
- **Notifications** (`cd_notify`): Unraid's `notify` keeps one per event and second and drops the
  next one silently; one at a time, and the next waits for a new second. The words at the end of a
  job come from `include/notify.php` (`cd_job_note`); translation and escaping: section 11b.
- Not yet: the list of differences in the GUI and an action per difference (back up from the
  array again / bring back from the cold disk).

## 9. Restore (`include/restore.php`, `scripts/lib/restore.sh`, `costrel-restore`)

- **Open and ready** (`costrel_restore_ready`): open while the array check names a failed disk
  (`restore`); ready once Unraid's part is done - array started and every problem a `replaced` or
  `disk_empty` mounted disk (the target), a `slot_gone` (no target: only `--user`) or `restoring`.
  Otherwise `why` says what is missing (not started: Unraid's steps; `replaced_unformatted`:
  format it). Runs and inventory scans are refused meanwhile by the array check itself.
- **Restore mode is sticky**: the first restore with work writes `restore/state.json` (RAM and at
  once the flash) with the failed slots; `costrel_inv_array_check` passes them as `$restoring`, and
  a slot without another problem becomes `restoring` (restore=true) until the finish. Without it a
  disk that was emptied, not replaced (`disk_empty`, same id), looked normal after the first
  restored files: the inventory would have scanned it and forgotten what is still missing.
- **By hand** (`costrel-restore mark diskN`, `cli restore-mark`, GUI "Restore the selected disk…",
  `costrel_restore_mark`): KONZEPT's "disk3 was replaced" for a disk Unraid does not report as
  failed but that lost files (xfs_repair, a copy with gaps). It writes the state with the slot, as
  the first restored piece would, so the slot is `restoring` from then on and everything else is
  the normal path (present-mode plan, `--accept` at the finish). Only with the array started, the
  array check ok, no restore open, the slot in the inventory and mounted. A disk marked by mistake
  loses nothing: present mode finds nothing missing and the finish ends it.
- **Per cold disk** (`costrel-restore <disk>`): `restore-check`, a fresh `costrel-plan` (present
  mode; `restore-prepare` refuses a plan older than 10 min or made from another inventory), then
  `restore-prepare` before the disk is mounted: the plan's `<disk>.files0`, each path to the slot
  it was on (inventory rows of the failed slots) or with `--user` to `/mnt/user`, grouped per unit
  and target (`"<target>/<unit>"`), sizes from the cold inventory. Refused (exit 3, nothing
  written): a file whose slot has no target (left the array) without `--user`, or a target whose
  free space (`run_avail`) is below the files plus max(1 GiB, 1 %). Nothing to do: exit 0, the disk
  is not mounted.
- **Copy** per item: `rsync -aAXH --numeric-ids --update --from0 --files-from` (no `--delete`, never
  over a newer file), cold `<mnt>/<share>/` → `<target>/<share>/`. No partial dir: a local copy is
  whole-file anyway, and rsync removes its temp file on TERM (VM: stopped in a 700 MB copy, nothing
  left). A share folder that is missing on the new disk gets owner and mode of the cold disk's
  (`chown/chmod --reference`). rsync 23/24 = partial: the files that are not there afterwards
  (`lstat`) stay lost and come up in the next plan; the log says "N not restored (see the rsync
  messages)" - rsync's lines that follow name the cause (a read error on the cold disk, or the target).
- **Check** per item: `rsync -n --checksum --update --existing --itemize-changes` of the cold unit
  folder against the target's (loose units with the run's filter), after `sync -f` and
  `dd iflag=nocache count=0` on every file of both folders - otherwise both sides come from the page
  cache and the check proves nothing. Every file rsync would transfer differs: listed (200 per
  unit), logged, never deleted (remove it and restore again). Through `/mnt/user` the check reads
  via shfs: the disk's own page cache is not dropped there.
- **Resumable** without a list: a restored file is present, so the next plan no longer has it. Only
  the check is remembered: `start` marks the unit `copying` before the copy; it stays to be checked
  (`copying`/`copied` → check-only item first) until `checked`/`differs`. State in RAM after every
  step, flash at the end and at most every 30 min; a crash before the next flash write loses the
  marks of the units since then (their files were copied by rsync, which verifies the transfer, but
  are not read back). A stop during a copy is recorded too (`copied stopped`): the listed files
  that are there count as restored (rsync renames a file into place only once it is whole), the
  rest is not "missing", the next plan lists it again, and the unit stays to be checked. The
  summary of a restore ("restored and checked") counts only checked units. A unit begun on a slot
  that is no target any more (it left the array) is not handed on again (`costrel_restore_items`).
- **Outcome**: ok / partial / stopped / differs → detach (read-only); error → stays attached.
  Exit 0 ok/stopped/nothing to do, 3 partial/differs/space/no restore open, 1 error, 75 busy. The
  plan is renewed after each restore, so `costrel-restore show` and the next disk see what is left.
- **Finish** (`costrel-restore finish [--force]`): a fresh plan; refused (exit 3) while a cold disk
  still has files to restore, units are unchecked or differ. Then the report
  `restore/done/<started>.json` and the re-acquire list `<started>-none.txt` (never backed up; with
  `--force` also what was not restored, since Costrel forgets it and the next run removes it from
  the cold disk) go to the flash, written once (a finish run again after a failed inventory would
  see nothing lost); slots that left the array are retired; `costrel-inventory --wait --all
  --accept=diskN` takes the new disks (`--wait`: an inventory that runs, from cron say, is waited
  for; without it the finish failed with exit 75) (accepted slots: known id = present id, always scanned, must
  be scanned, not `restoring`); then the state goes and the inventory copies are written (they
  skipped the new disk while the restore was open). The array check is ok again: backup runs.
- Unraid updates `fsEmpty` in `disks.ini` once files are on the disk (VM), so a restored disk does
  not raise `disk_empty` after the finish.
- Tests: the suite restores from directories after a real backup run, with the fixture of a real
  replacement; the container has no union under `/mnt/user`, so the test rebuilds `/mnt/user/rs`
  from the disks before each restore (else restored files never look present).
- Not yet: "replace a disk" for a dead cold disk (its files can only come from another disk of the
  set that has them). Directory mtimes are not restored (rsync sets those it creates itself; VM:
  after the restore every file equal in content, size, owner, mode and time, only the folders
  newer). A file written straight to `/mnt/diskN` after the last inventory is in no plan: the
  watcher sees only `/mnt/user` (ANNAHMEN A8).

## 10. Watch and journal (`include/journal.php`, `costrel-watch`, `costrel-inotify`, `event/`)

- **Processes**: `costrel-watch start` takes `locks/watch` (`flock -n`, else exit 75), asks
  `watch-check`, raises `fs.inotify.max_user_watches` to folders × 2 + 8192 if lower, and starts
  `setsid bash costrel-watch _daemon <roots>` with the lock fd closed (`9>&-`: an inherited lock
  held every later start off). The daemon `cd /` (a cwd under `/mnt/user` would block the
  unmount), makes a FIFO and runs `costrel-inotify <roots> > fifo` and `cli.php watch-journal < fifo`.
  Start waits until the reader set `started` (up to 10 min for a cold cache). Stop: TERM to
  `costrel-inotify` → the reader sees EOF, saves RAM and flash, ends; after 30 s the process group
  is killed (the flash copy is then up to an hour old).
- **Event source `costrel-inotify`** (Perl, core only, x86_64 syscall numbers 294/254/255 because
  Unraid's Perl has no `syscall.ph`): `inotifywait` cannot be used, it prints only events of its mask
  and `IN_Q_OVERFLOW` is never in it - lost events went unnoticed (VM: 695 of 1500, no notice). Same
  output as `inotifywait --format '%e%0%c%0%w%f%0'` (names, decimal cookie, path; NUL-terminated)
  plus a `Q_OVERFLOW` record. Watches a tree like `-r`: a new or moved-in folder gets its watches
  (folder first, then readdir, so a subfolder made meanwhile shows as CREATE); a folder renamed
  inside keeps its watches with new paths; a folder moved out (no MOVED_TO within 0.5 s) loses them.
  `ENOSPC` = watch limit → exit 1; no watch left (unmounted) → exit 0.
- **Reader** (`costrel_watch_reader`): one event at a time into the journal (`costrel_journal_event`):
  `CLOSE_WRITE` → stat → `w` with size and mtime; `DELETE` → `d`; MOVED_FROM/MOVED_TO pairs (same
  cookie) inside one share → `m` (a folder rekeys every entry below it; a target name that had a `d`
  is cleared); unpaired or across shares = out + in; a folder moved in or created is listed
  (`costrel_journal_list`). **New-folder race**: a file closed before the watch on its new folder
  exists gets no `CLOSE_WRITE` (VM, `cp -r`: a 786432-byte entry for a 5 MB file) → a new folder is
  listed again every 2 s until unchanged for `COSTREL_JOURNAL_RECHECK_QUIET` (10 s). Every tick
  (60 s, `COSTREL_WATCH_TICK` in tests) RAM save if dirty and the assignment of new units (and of
  folders moved onto a name without an entry) quiet for `WATCH_QUIET_MIN` (a failed assignment is
  tried again after `COSTREL_JOURNAL_ASSIGN_RETRY`, 5 min; `COSTREL_WATCH_ASSIGN_RETRY` in tests); hourly prune and flash
  save; every 5 s the array: not `STARTED` or another mount id of `/mnt/user` (mountinfo) → it ends
  (`why: array`).
- **Flush on request** (`costrel_watch_flush`, `cli watch-flush`): an assignment, a run's plan and
  the restore plan touch `watch/flush.req` and wait (≤ 10 s) until the reader (`watch/reader.pid`)
  saved the journal and removed it - once the pipe is drained and no half of a move is held, or
  after 3 s in a stream of events. Without it a run in the minute after a rename did not see it
  (VM). The reader's own assignments skip it.
- **since** = from when the journal is complete: set when "Watches established." comes, `now` on
  overflow (logged) or when `COSTREL_JOURNAL_MAX` (100000 paths) forces the oldest out (`why: full`),
  0 while starting. Complete for a cold disk's pending: alive, `since` ≤ `last_run.synced` (> 0).
  Complete for a plan: alive, `since` ≤ every slot's scan.
- **Prune** (`costrel_journal_keep_after`): entries older than the oldest scan − SLACK and the oldest
  `synced` of the active disks go; shares that are no longer sources go.
- **Pending** (`costrel_journal_pending`, `watch-status`): per active disk the units with entries
  after its `synced`, by the assignment (the unit's `disk`; a unit moving away counts at its new
  disk); `new` = the unit is not in the inventory and has files; a move inside one unit counts
  once; units without an active disk (not assigned yet, or on a planned disk) are listed apart. A unit is `busy` until quiet for `WATCH_QUIET_MIN`.
- **Start rule (A10)**: without `--now` only when every slot holding source files is spinning
  (`disks.ini`); the inventory for that check is read without waking a disk, `/mnt/user` only after
  it. `event/disks_mounted` starts with `--now` in the background (emhttpd waits for event scripts);
  the plugin install runs `costrel-watch update`: a running watcher whose code changed (sha256 of
  `costrel-watch`, `costrel-inotify`, `lib/common.sh`, `include/*.php`, written to `watch/code.sha`
  when it started) is stopped and started without `--now`; unchanged code keeps running; none
  running: start without `--now`. The 15-min cron (`costrel-auto cron`) starts it without `--now`
  once every disk spins; `--cron` logs a reason for not starting only when it changed.
  `event/unmounting_disks` stops it (journal to the flash) before Unraid unmounts; VM: the array
  stopped in 5 s with the watcher running.
- Not yet: watching pool paths.

## 10a. Automation (`include/auto.php`, `costrel-trigger`, `costrel-auto`, `event/`)

- **udev rule** `/etc/udev/rules.d/99-costrel.rules` (RAM, written at install/boot by `cli
  udev-write`, removed on uninstall; in place whatever `AUTO_RUN` says, so the plug-in history
  sees every cold disk and switching `AUTO_RUN` needs no reinstall): `ACTION=="add", SUBSYSTEM=="block",
  ENV{DEVTYPE}=="disk", RUN+=".../costrel-trigger"`. Generic on purpose: the serial is matched in
  PHP (`costrel_auto_match` → `costrel_disk_serial`), one rule for docks with and without
  `ID_SERIAL_SHORT`; a new cold disk needs no new rule. Only `add`: Costrel's own partitioning
  raises `change`, the detach `remove`.
- **Trigger** (udev environment, killed when slow): serials checked against `[A-Za-z0-9._:-]`
  before they reach PHP, an active cold disk and `AUTO_RUN` → `echo ".../costrel-auto <id>" | at
  now` (fixed path + 6-hex id, nothing else); `AUTO_RUN` off → `costrel-auto seen <id>` (only
  the plug-in event "nothing started", status `off`; `auto-match --any`); events of one disk within 10 s merged (stamp per
  disk). Log `auto.log`.
- **Job `costrel-auto <id>`**: one at a time (`locks/auto`, waiting: two docks = a queue; VM: the
  second disk started when the first ended), `udevadm settle` (the partition's by-id link comes
  after the disk), the disk still attached (`costrel-setup list`, else quiet exit: a doubled event
  after the run detached it), then `costrel_auto_plan`: restore open and ready → `costrel-restore`;
  open, not ready → notice with the reason, nothing done; else `costrel-run --wait`, and when
  `VERIFY_AUTO_DAYS` > 0 and the last verify is older (or none) `costrel-run --keep` →
  `costrel-verify` (only after `ok`/`warning`). Children get the auto lock closed (`6>&-`).
  Each way records one plug-in event (status `run`, `restore`, `wait` with the reason, `gone`
  when the disk is no longer attached).
- **Array stop**: `event/stopping` (start of cmdStop, before Docker/VMs/services) and again
  `event/unmounting_disks` run `costrel-auto array-stop`: marker `array-stopping` (queued jobs and
  cron then end quietly; `event/disks_mounted` removes it), TERM to the pid in `run/active.json` if
  its cmdline is a run, verify or restore, wait ≤ 60 s. VM: a throttled run (15 MB/s) stopped,
  "the next run continues", disk detached, array stopped in 33 s; the 28 s until the run ended were
  the unmount writing back the cold disk's dirty pages, `/mnt/user` was free at once.
- **Cron** (`costrel_cron_install`): `costrel.cron` on the flash (only on change), `update_cron`,
  checked in `/etc/cron.d/root`; during the plugin's own install update_cron does not know the
  plugin yet, so the file also goes to `dynamix/` and a job `at now + 1 minute` runs `cron-write`
  again, which removes that copy (VM). `cron` and `remind` take a lock (`flock -n`), so a copy left
  in both places cannot double them; children close it (`8>&-`: the watcher daemon would keep it).
  `*/15`: `costrel-auto cron` → array started, no stop marker, array check passes → inventory
  (only disks that spin anyway) and `costrel-watch start --cron`. Daily 9:23: `costrel-auto remind`.
- **Reminders** (`costrel_remind_due`): a disk's oldest pending change (not busy) older than
  `REMIND_PENDING_DAYS` (14) → warning "plug in"; not plugged in (last run, verify or history
  event, `seen.json`) for `REMIND_UNSEEN_DAYS` (90, from `registered` if never) → normal; a slot's scan older than `INVENTORY_WARN_DAYS` (14) →
  warning. Each key at most weekly; keys no longer due are dropped; `reminded.json` on the flash,
  written only on change.
- **Array start** (`event/disks_mounted`): stop marker removed, watcher `--now`, then
  `costrel-inventory --all` (KONZEPT: Array-Start), cron file checked again.

## 10b. History and logs (`include/history.php`)

- **`history.jsonl`** on the flash, one event per line `{t, kind, disk, label, status, reason?,
  numbers}`; kinds `plug`, `run`, `verify`, `restore`, `setup`, `finish` (the meanings are in the
  header of `history.php`). The flash is written only when something happened (one line per
  plug-in or job). Over 3000 lines it is cut to the newest 2000. Appends hold `.history.lock`; a
  torn last line (power cut) is skipped by the reader and closed by the next append (the suite
  found that otherwise the next event joins it and is lost too).
- **Recorded where the result is**: `cd_history`/`cd_history_end` in `lib/attach.sh` (run, verify,
  restore: `cd_refuse` records refusals with their reason, so "plugged in, refused: wrong serial"
  shows), `costrel-restore` (nothing to do, refused, finish), `costrel-setup`, `costrel-auto`
  (plug-ins). `history-add` takes the numbers of the script's summary JSON on stdin; only
  whitelisted numbers per kind and two strings (`mode`, `brake`) are kept, the label is the
  model's, the reason one line of valid UTF-8 (≤ 500 characters, English, translated on the way
  out like any `reason`).
- **`seen.json`** (RAM): disk ⇒ time of its last event, "last plugged in" for the status and the
  reminders without reading the history at every poll; rebuilt from the history after a reboot.
- **Logs**: `log()` in `common.sh` rotates a log above `COSTREL_LOG_MAX` (1 MiB) to `<log>.1`,
  checked at a script's first line and every 200th. Copy and truncate, not `mv`: the watcher daemon
  keeps `watch.log` open with `O_APPEND` and would go on writing into the moved file. The GUI reads
  logs by name only (`run`, `verify`, `restore`, `auto`, `setup`, `watch`, each with `.1`), the last
  256 KiB from a whole line on.

## 11. JSON files

`costrel_json()` for every JSON file: `json_encode` answers a string that is not valid UTF-8 with
`false`, and `false . "\n"` written over `assign.json` emptied the whole assignment. It throws
instead (the old file stays). Unit names are JSON keys and later paths, so a unit whose name is not
UTF-8 is left out of the assignment and reported ("rename it"); its files show as "not backed up"
in the restore plan. Reports for people (`plan.json`) use the display flag (U+FFFD).

## 11a. WebGUI (`include/api.php`, `include/status.php`, `include/progress.php`, pages, `js/`)

Shive's model (its `docs/ARCHITECTURE.md`, GUI): every page requires `include/head.php` (CSS,
CSRF token, catalog, `js/costrel.js`; `require_once`, because Unraid 7.4 renders all tabs of the
group in one view, so "this tab is open" means `:visible`). Assets carry a content hash
(`costrel_asset`). Styles are Shive's with the prefix `costrel-`; Unraid's state classes (`green`,
`red`, `warning`, …) are never used bare (Unraid styles them), modifiers are `is-ok/warn/err/off`.
Dialogs are in-page, never `confirm()`.

- **CSRF**: Unraid's `local_prepend.php` checks the POST field `csrf_token` (or the header
  `X-CSRF-Token`) and then **removes the field from `$_POST`** (VM). `api.php` therefore checks its
  own header `X-Costrel-Csrf`; `Costrel.util.post` sends field and header. A test with curl must
  send both.
- **Actions** name a cold disk by its 6-hex id only (an active disk of the model; a planned one for
  setup); labels and serials are checked against their patterns before any script sees them, and the
  script checks again. Long jobs start detached (`setsid`, arguments through `escapeshellarg`,
  `costrel_spawn`); short ones (`stop`, `release`, `setup`) run with `proc_open` and an argument
  array, no shell; their last log line (without time, pid and `FATAL:`) becomes the error. `run`
  refuses a disk that is not plugged in or busy; a run while another job runs waits in
  `costrel-run --wait` (one at a time) and the answer says `queued`.
- **Status** (`op=status`, polled every 30 s and on every job start/end): read from the flash and
  RAM only, never from a disk: `costrel_inv_latest($array, false)`, `costrel_watch_status()` (the
  pending rule and "journal complete" exist once, there), "attached" by a glob of
  `/dev/disk/by-id` (whole disks, `[_-]<serial>(-N:N)?$`; display only), the queue from
  `/proc/*/cmdline` of `costrel-auto <id>`. `costrel_status_build()` is pure and fed by
  `test/status-cases.php`. "Not in the cold backup" = pending bytes of disks with a complete run +
  everything assigned to planned or never-run disks + new units without a planned disk + units
  without a disk. Lights: KONZEPT, WebUI; the rules are in the header of `status.php`. The journal
  is a warning (`watch_off`, `journal_incomplete`) only once a cold disk had a complete run
  (`watch.needed`); before, the chip is grey ("ready"/"waiting") and "at least" in front of "Not in the
  cold backup" means a partial inventory. "The set is full" (`unprotected`) needs a set: with no cold
  disk (`need_disk` of the Assignment view too) units without one are just not placed.
- **Codes, not words**: notes per disk and the overall `alerts` are `[code, value]`, worded in
  `js/costrel.js` (`NOTES`, `CAUSES`). They must never sit under a key of `COSTREL_TR_KEYS`
  (`reasons`, `why`, …): `api.php` translates those on the way out, and a value like `stopped` or
  `never` would arrive as "angehalten"/"nie" (found in the VM; the first version used `reasons`).
  Verdicts of `costrel-setup list` are messages (`reason`) and are translated.
- **Progress**: the job writes one line to `<dir>/progress` (`run_progress`: phase, item, bytes done
  before the item, since); `run/active.json` names the job (written at mount). A line older than
  the job's `started` is an earlier job's. During a copy the run's rsync has `--info=progress2`
  into `copy-<i>.out` (tail parsed, capped at the item's `xfer` from `brake.json`), so bytes, rate
  and time left are real; otherwise pct counts items. The item is the raw unit (no
  `costrel_run_unit_label`: that one is German, for the disk's contents file). `Costrel.prog` polls
  every 3 s while a job runs and every 15 s otherwise, fills every `[data-costrel-prog="disk:<id>"]`,
  and tells its subscribers when a job starts or ends. **Our own attribute**: the dashboard is
  shared with other plugins, and a `fill()` empties a container without a job of its own; Shive
  filled every `[data-prog-for]` on the page, so with the same attribute each emptied the other's
  bars. Since Shive's 1a8cbe2 it fills only its own `[data-shive-prog]`; another plugin may still
  fill as broadly, which is why ours stays Costrel's. The bar's text wraps between its parts (each
  `nowrap`, the unit's name may break inside).
- **Dashboard tile** (`costrel-tile.css`): Unraid's dashboard cell is `white-space:nowrap`, and a
  long line there widens the whole column, so `#costrel-tile-body` sets `white-space:normal`; a
  disk's status line is one `<span>` per part joined by ` · ` (each `nowrap`, a part with names
  `.is-name` breaks inside), light and disk name sit side by side (flex), so a long name wraps next
  to the light. The rows look like Unraid's own tiles (Array, Shares): 25 px (13 px text, 3 px
  above and below), no rules between them; a source's heading is small like their column headings
  (11 px, normal weight), but not in upper case: the share's name is free text ("Media" and "media"
  may be two shares). In the tabs' tiles a long name without spaces wraps inside
  (head, tags) instead of sticking out.
- **Tabs share one page**: Unraid loads every tab of the plugin at once and only shows one. A tab's
  state is loaded on init, so a change in another tab (a source added, a disk set up) is not seen
  until the tab loads again. Every POST that succeeds (`Costrel.util.post`) marks every tab stale;
  `Costrel.util.live(sel, fn, busy)` reloads Overview, Assignment and Restore when they are stale or
  become visible, as soon as their `busy()` allows (a dialog or menu open, a field in use: then a
  second later). An action that decides on that state ("Set up a disk": is there a source?) loads
  it first. Reloading only when a tab is shown missed the Assignment tab after "Set up a disk"
  (bug log 2026-12-08).
- **Numbers** go through `Costrel.util.num` (German: decimal comma), also inside `bytes()`.
- **Set up a disk**: the wizard lists `costrel-setup list`, only `ok` disks can be chosen, the others
  are listed with their reason; the label must be typed again, checked in the browser before the
  POST (the script refuses too, but in English).
- **Assignment tab** (`op=assign`, `costrel_assign_view_build`, pure): per source its set with the
  load of each disk (own, held, vanished, line, hard limit) and every unit with its disk, `from`,
  growth, the parent it was split from and whether it is larger than any disk's line. The browser
  filters (a few thousand units are one answer) and shows 200 rows at a time. Changes name a source
  or disk by its id and a unit by its name, which must be in the table (join: in the split list);
  the name never reaches a shell or a path. Every change of this tab is refused while a job runs (a
  run works with the table it read at its start). Changes that place units again (plan, change or
  remove a planned disk, split, join, remove a source) run `costrel-assign --no-wake` at once; its
  trouble comes back as `hint`, the change stands. A new or removed source restarts the watcher
  (`costrel-watch restart`: without `--now`, so it waits for spinning disks like after an update);
  a new one also gets `costrel-inventory --all` and then `costrel-assign` in any case (the
  inventory runs the assignment only when it changed). The status ignores assignment entries of a
  source that is no longer in the model (until the next assignment drops them).
- **Exclusions** in the tab: the source's menu "Edit the exclusions" opens a dialog with one pattern
  per line (a textarea; patterns reach only the model and rsync merge files, never a shell, a path
  or an onclick); refusals come back translated and the dialog stays open; a change places the
  units again. Saved patterns show in one line under the source head.
- **History & Logs tab** (`op=history`, `costrel_history_view`, pure): per cold disk (retired and
  removed ones while they have events) the last event of each kind as a tile, every event newest
  first (the whole file, ≤ 3000 lines, one answer; the browser filters by disk and shows 200 at a
  time), the log files (`op=logs`) and one log's end (`op=log`, the name checked against the list,
  404 otherwise). Statuses of the history that the shared `STATUS` words lack (`refused`, the
  plug-in outcomes) are worded in `js/costrel-history.js`. Unraid 7.4's tabs are `<button
  role="tab" aria-selected>` (no radio inputs; a browser test must click the button).
- **Restore tab** (`op=restore`, `costrel_restore_view_build`, pure; loaded without waking a disk):
  without a failed disk the probe ("what if diskN fails": `restore_plan probe=diskN`, slots mode,
  touches no disk; refused while a restore is open) and, while the array runs, restore mode by hand
  for the selected disk (`restore_mark`). With one: the attention box, Unraid's steps
  (`costrel_restore_steps`: assign, New Config, start, format, then Costrel; `done/now/todo` from
  the array check's stage; Costrel clicks nothing in Unraid), the plan, the finish, the finished
  restores. A plan "fits" when its mode matches the array (slots while stopped, present once it
  runs), it was made from the newest inventory and, while a restore is open, for exactly the
  failed slots; else the tab offers "Make the plan". It makes it once by itself before the array
  runs (from the flash) and once Unraid's part is done: the plan lives in RAM and is gone after a
  reboot or an update (VM). Per cold disk (plan disks first, numbered): what is still to restore,
  restored and checked units, differing files, last restore since the last finish (history), the
  space per target slot, and Restore / through `/mnt/user` (primary when the slot is short or
  gone) / Stop, or "plug it in". Below: never backed up (with the re-acquire list,
  `op=reacquire&id=current`), unclear, excluded, deleted before the failure, after the inventory.
  The finish lists its blockers (`costrel_restore_blockers`, whole sentences per count) and offers
  "Finish anyway" (danger); it runs detached (`restore_finish`), the tab polls while
  `costrel-restore finish` is in `/proc`. A refused finish goes to the history with its reason.
  Finished restores: report and re-acquire list per `done/<started>`; `reacquire` takes `current`
  or digits only, never a path. The Overview's alert for restore mode, or for an array check that names a failed
  disk (`array.check.restore` in the status: the server decides, not a list of stages in the JS),
  points to the tab.
- **Table rows** have no empty cell before the last: in the VM an empty middle cell shifted the
  following ones under the wrong header; hints follow the name, the growth follows the size.

## 11b. Messages in German (`include/i18n.php`, `include/notify.php`, `cd_notify`)

Shive's model (its ARCHITECTURE, German translation): English is produced and stored everywhere;
the way out translates by matching the catalog's formats (`costrel_tr`).
- **Notifications**: `cd_notify <level> <subject> <description>`, the description one message per
  line (callers join with `<br>`). It splits at `<br>`, translates subject and each line through
  `cli.php tr` (only when `cli.php lang` says `de`), HTML-escapes each line (a unit name like
  "Tom & Jerry <2>" in a reason; Unraid renders the description as HTML) and joins with `<br>`.
  The log stays English.
- **One message per line**: a part that would hang on to a sentence (`; 3 not backed up yet`,
  ` (stopped after …)`) is a line of its own, and counts are whole sentences ("1 file (… GB)
  restored and checked" / "%d files …"): a format's `%s` would otherwise swallow words, and "3
  files" alone is too short to be a format (`COSTREL_TR_MIN_LITERAL` 7).
- **A count has its own text for 1**, in English and German alike ("1 unit is waiting for it" /
  "%d units are waiting for it"; JS: `n === 1 ? t('1 unit') : t('%d units', n)`, a note with a
  count is `[one, many]` in `NOTES`). Only words that read right for any number may share one text
  ("%d new", "%d im Schreiben"). Logs keep "1 units".
- **Codes are not words**: the array check's stage (`disk_missing`) never reaches a person. A
  refusal carries the check's messages, "; "-separated, each one a catalog entry (`cd_array_check`);
  the restore reasons name the first message; the GUI has words per stage (`STAGES` in
  `js/costrel.js`, `Costrel.util.stage`).
- **End of a job** (`costrel_job_note`, pure): level, subject, lines and log line per kind and status,
  from the job's summary. It was inline jq in the three scripts, where the suite never saw it (no
  real disk in the container: the end of a job happened only in the VM). `test/note-cases.php
  lines` produces every subject and line of every kind, status and variant.
- **A script's last line** becomes the error of `stop`, `release`, `setup` and the assignment hint
  (`costrel_script`): time, pid, `FATAL:` and the script's prefix (`COSTREL_SCRIPT_PREFIX`:
  `setup: `, `run: `, …) are dropped, the catalog holds the bare sentence. The script's stderr goes
  to a temp file, not a pipe: costrel-assign logs a line per unit before it prints its JSON, and past
  a pipe's 64 KiB the script and the GUI waited for each other.
- **German words** (decided by the owner, 05.12.2026): a cold disk is a "Sicherung" (plural
  "Sicherungen": "Sicherung einrichten", "Sicherung planen", "Quellen und ihre Sicherungen"), a run is
  a "Sicherungslauf", what no cold disk holds is "nicht gesichert"; the word "Cold-Backup" or
  "Cold-Platte" does not appear in German. "Platte" is left for the physical USB disk (erasing,
  serial, dock: "die USB-Platte wird gelöscht"), "Disk" for an array disk. The tab is "Quellen &
  Zuordnung" ("Sources & Assignment"). English keeps "cold disk"; the docs (KONZEPT, this file) too.
- **Sizes and unit names in logs and messages** are English (`costrel_size_log`: "1.5 GB",
  `costrel_unit_log`: "Filme/(files)", escaped once); `costrel_run_human` and
  `costrel_run_unit_label` are German, for `COSTREL-INHALT.txt` only. A translated message names
  number and unit apart (`costrel_size_parts`, catalog `(%d %s)`), so German gets "1,5 GB". Both
  live in `base.php` (notify.php needs them without run.php); the unit is the one that fits
  ("7.35 TB", never "7347.83 GB"). jq in the restore script: `RESTORE_JQ_SIZE` (lib/restore.sh),
  the same units, free space rounded down and the space needed rounded up.
- **Numbers**: a `%d` filled in German gets a decimal comma (`costrel_fill`: "1,05 GB"), like the GUI's
  `Costrel.util.num`; amounts with decimals are `%d` in the catalog.
- **Checks** (`test/run.sh`, section "German messages"):
  - `i18n.php check`: catalog complete, nothing stale, placeholders/tags, reverse match of each format.
  - `i18n-formats.py` + `i18n.php formats`: every message format of the code has an entry of its own
    (%s and %d alike). Taken from: `die`, `cd_refuse`, `cd_notify` (subject and lines, `${x:+<br>$x}`
    as a line of its own), `log` on a line that exits with an error, the strings of jq programs
    assigned to a variable, PHP validation errors, `fail()`, thrown errors, message fields of
    replies (`'why' => ..` and `$r['why'] = ..`), the problems of the array check (`$add(..)`) and
    both branches of a `?:` that chooses between texts (a small tokenizer: a literal right after
    the `?` or `:` of the code, with a space in it, not continued by `.`, not starting with a
    punctuation mark); lines that log and comments are skipped; `$CD_FAILED` expanded to each
    value, script prefixes dropped as in the API; a format has two words of 2+ letters
    (placeholders not counted). Not seen: strings inside a jq `\(..)` (covered by the corpora
    below) and JS (its `t()`/`N()` keys are checked by `i18n.php check`). A match through another, shorter
    format does not count: "Costrel: %s verified" would take "Costrel: m1 not verified" and leave
    "not" English.
  - Corpus: with `COSTREL_TEST_CORPUS` set, `die`, `cd_notify`, `cd_history` (the reason) and
    `test/apitest.php` (every message field of an English reply) append what a person would read;
    every line must translate (`i18n.php corpus`).
  - `i18n.php corpus-strict` on the end-of-job texts: also no value a format captured may keep an
    English word (the data there are short labels and numbers).

## 12. Build, install, release

`build.sh` is Shive's: a deterministic package with Python's tarfile/lzma, version and MD5 patched
into `costrel.plg`, and `build/local/costrel.plg` for a `file://` test install. Versions are
`YYYY.MM.DD`, a further release on the same day `YYYY.MM.DDa`, `b`, …; test builds
`YYYY.MM.DDbeta`, `beta2`, … (never a `-`: Slackware's pkgtools split name-version-arch-build at the
dashes). Unraid compares versions as strings, so a beta sorts after the release of its day.

- **Release** (`.github/workflows/release.yml`, started by hand with the version; Shive's): checks
  the version (format, not in the future, newer than the plg's, notes in `CHANGES.next.md`, no tag
  or release yet), runs `ci.yml` (lint and the suite in an Ubuntu 24.04 container with the packages
  of `dev/test-image/Containerfile`), moves the notes into `<CHANGES>` of `costrel.plg`
  (`.github/changes-next.sh insert`, XML-escaped), builds the package once in a pinned
  `python:3.12-slim` container, commits the plg (version, MD5, changelog) with the emptied
  `CHANGES.next.md`, tags, creates the GitHub release with the package attached and only then pushes
  `main`, so no server sees a plg whose package is missing; at the end it compares the published
  package's MD5 with the plg on `main`. "Only test and build" publishes nothing and keeps the
  package as an artifact of the run. The package is never rebuilt elsewhere: another liblzma can
  give other bytes for the same sources.
- **The plg in git** carries the last release (before the first one: a placeholder version and a
  zero MD5). A local build patches it: restore it from a copy made before the build, never with
  `git checkout` (that also drops uncommitted edits of the plg: it happened once), and never commit
  a locally patched MD5. Every user-visible change adds its line to `CHANGES.next.md`.
- **Test install in the VM**: copy the package to `/boot/config/plugins/costrel/`,
  `build/local/costrel.plg` to `/boot/config/plugins/`, then
  `plugin install /boot/config/plugins/costrel.plg` (the local plg must be named `costrel.plg`:
  `update_cron` only looks into the folder named after the plugin). After `vm.sh restore` the plugin
  of the state before may still be installed in RAM (Unraid installs plugins from the flash before
  the go file puts the saved `config/` back), and `plugin install` then answers "not re-installing
  same plugin": `plugin remove costrel.plg` first. If that answers "XML file doesn't exist" (the
  `config/` put back holds no `.plg`, but the package is still installed), do the plg's remove
  section by hand: `costrel-watch stop`, `pkill`, the udev rule, the cron file and `update_cron`,
  `cli.php titles-remove`, `removepkg costrel-<version>-noarch-1`, `rm -rf` of the plugin folder and
  `/var/local/costrel`; then also `rm /var/log/plugins/costrel.plg` (the plugin manager's record),
  or `plugin install` still answers "not re-installing same plugin". `plugin remove` runs
  `pkill -f "<plugin dir>/scripts/costrel-"`: an ssh command line that names a script path in the
  same line is killed with it (exit 255) - install and test in separate ssh calls.

## 13. Known limits

Deliberate or not built yet; the features still missing are listed in KONZEPT, "Offene Punkte".

- **Watcher**: pool paths are not watched, and writes straight to `/mnt/diskN` are not seen (A8):
  the next inventory of that disk, the next full run or the verify catch them; a restore plan does
  not know such a file written after the last inventory. inotify only on x86_64 (fixed syscall
  numbers).
- **Fast run**: whatever the journal cannot see (above, or a damaged file on the cold disk) waits
  for the next full run or the verify. Whether a fast run wakes no sleeping disk on real hardware is
  open (A15).
- **Renames without the journal**: only folder units are recognised (identical files), and only once
  the inventory knows the new name; single files and loose-file units are copied again and the old
  copy deleted (counts for the brake); so is a change between a split and a whole unit. A restore
  during a pending rename brings the files back under the cold disk's (old) name. An old file whose
  new name is taken on the disk stays as "unknown". Folders made by an undo get default modes.
- **Held files** take space on their old disk until released, which the assignment does not count;
  a unit that would be deleted as a whole stays meanwhile.
- **Space**: a changed file needs its full size again during the copy; a disk too full for that
  ends the run with "nospace" (the assignment counts only the usage).
- **Exclusions**: no `**`, no backslash; `?` is one byte like rsync's (an umlaut is two); a pattern
  starting with `--` goes only through `--stdin` on the command line. After a change the Overview
  says only that the next run compares every unit, not what it will delete (the brake does).
- **Assignment tab**: the depth of a source cannot change; the order of the disks in a set is the
  order they were planned in.
- **Restore**: folder mtimes are not restored; with `--user` the check reads through shfs (the
  disk's own page cache is not dropped there); a crash before the next flash write (at most 30 min)
  loses the check marks of the units since then; a power cut during a copy leaves rsync's temp file
  `.<name>.XXXXXX` in the target folder; a unit's "restored" count counts every restore of a file.
- **Automation**: a run that ends with an error leaves the disk attached; a doubled udev event more
  than 10 s later would start it again.
- **Inventory**: only regular files (`-type f`): a symlink is copied with its unit but no restore
  plan knows it; hard links are counted twice. A unit whose name is not UTF-8 is not backed up
  (section 11).

## 14. Bug log

| Date | Area | Bug → fix |
|---|---|---|
| 2026-12-02 | inventory | each disk of a run wrote its own generation: four disks pushed the three kept flash generations out → one generation per run |
| 2026-12-02 | cli | `cold-record` without a file: `file_get_contents('')` throws a ValueError in PHP 8, and Unraid shows no PHP errors → exit 255 without a word. Empty paths are no file (`$read`), and an exception handler prints `internal error: …` and exits 1 |
| 2026-12-02 | setup | `costrel-setup` was committed without the executable bit (works only as `bash costrel-setup`) → suite checks every script's mode |
| 2026-12-02 | run | a stopped run left rsync's temp file next to the files: `run_reap` sent KILL to the group as soon as rsync's main process was gone, while the receiver was still moving the file into the partial dir. The temp file was inventoried and braked the next run (41 % of the data) → wait for the whole group; temp files in `.costrel-partial` (`--temp-dir`) (VM) |
| 2026-12-02 | run | free space right after deleting files was the old value (XFS inode GC in the background) → `sync -f` before `df` (VM) |
| 2026-12-02 | run | `run/active.json` was written before its folder existed, so `costrel-run stop` found no run; the manifest on the disk was 0600 (copied from FAT); "1 min" for 4 s → `costrel_dirs` makes `run/`, `install -m 0644`, seconds under a minute (VM) |
| 2026-12-02 | assign | a unit whose name is not UTF-8 (a Latin-1 folder) made `json_encode` return false, and `assign.json` was written as an empty line: the whole assignment gone → `costrel_json` throws; such units are left out and reported |
| 2026-12-02 | verify | a new cycle began at `now`, and a unit verified in the same second counted as done: the next verify checked nothing (suite) → units record their cycle, a new cycle is greater than every earlier one |
| 2026-12-02 | verify | a refusal right after a verify never showed up: Unraid's `notify` drops a second notification of the same event in the same second → `cd_notify` waits for a new second (VM) |
| 2026-12-02 | ids | an id of digits only ("234185", 1 in 17) is an int key in a PHP array; `assign-show <source>` compared it with `!==` to the id string and showed nothing (the suite failed now and then) → `costrel_new_id` hands out no such id any more; key comparisons cast to string (old ids keep working) |
| 2026-12-02 | restore | a disk emptied, not replaced (`disk_empty`, same id) left the restore mode with the first restored file: the inventory could have scanned it and forgotten the files still missing (review) → the slots of a begun restore stay `restoring` until the finish |
| 2026-12-02 | restore | the finish took the new disk, but its inventory copy was skipped (the copies ran while the restore state still marked the slot) → copies again after the state is gone (VM) |
| 2026-12-02 | restore | `finish --force` left what was not restored off the re-acquire list, and the log named a list file that did not exist; the next run would remove those files from the cold disk → they are on the list, the report counts them (VM) |
| 2026-12-02 | inventory | log line "new generation (disk3 changed)disk3": `${changed:-unchanged}` also expands to the value → if/else (VM) |
| 2026-12-02 | tests | under pipefail (set by the preflight library) `cli array-check \| jq` failed on the expected exit 1 → capture first, then jq |
| 2026-12-02 | watch | the daemon inherited the start's lock fd 9 and held it for its whole life: every later start or stop found the lock taken → `9>&-` on the daemon (suite, counter-checked) |
| 2026-12-02 | watch | a file written into a new folder before inotify watched it got no `CLOSE_WRITE`; the journal kept the size of the moment the folder was listed (VM, `cp -r`) → new folders are listed again until quiet for 10 s |
| 2026-12-02 | watch | `inotifywait` dropped `IN_Q_OVERFLOW` silently (it prints only events of its mask): 695 of 1500 events and the journal still "complete" (VM, `max_queued_events` 8) → own event source `costrel-inotify`, overflow resets `since` |
| 2026-12-02 | watch | a rename onto a name the journal had as deleted kept the `d`: the plan would have called the renamed file deleted → the target entry is cleared (suite, counter-checked) |
| 2026-12-02 | watch | a move inside one unit counted twice in pending (once as gone, once as new) → counted once (suite) |
| 2026-12-02 | watch | the watcher read the inventory copies on every mounted disk, also sleeping ones (hourly prune, status, assignment): a directory read can wake a disk → `costrel_inv_latest($array, false)` reads only the flash and spinning disks (review) |
| 2026-12-02 | run | a run in the minute after a rename did not see it: the reader writes the journal to the RAM once a minute, so the run copied the renamed file again and the assignment did not follow (VM) → `costrel_watch_flush` before the journal is read; `costrel-run` runs the assignment before every run (the inventory before it scans only when old) |
| 2026-12-02 | run | `run-prepare`'s summary had no rename count: the log said "null to rename" (VM) → passed through; the suite checks the log line |
| 2026-12-02 | assign | `costrel-inventory` ran `costrel-assign`, which read the inventory copies of sleeping disks too (cron every 15 min) → `--no-wake` there and before a run (review) |
| 2026-12-02 | run | design: the commit must clear only the rename marks the plan used: a mark set while the run copied (the unit renamed again) would otherwise be lost and the copy keep its old name for good (suite) |
| 2026-12-02 | run | the run filled a cold disk to 99 % (`RUN_RESERVE_PCT` 1), the KONZEPT's hard limit is 98 % → the reserve is (100 − `ASSIGN_HARD_PCT`) % of the capacity, one rule for assignment and run; `RUN_RESERVE_PCT` is gone (phase-1 review) |
| 2026-12-02 | run | rsync ran without `-A -X` against the KONZEPT (ACLs, xattrs lost on a restore); with `-X` a file with a SELinux label ended every run with rsync 23 (suite container) → `-aAXH --filter='-x security.selinux'` in run, verify, restore (phase-1 review, VM) |
| 2026-12-02 | run | a file moved into a unit of another disk was deleted here at once: until that disk ran, no cold copy existed → held until that disk has it (phase-1 review, VM) |
| 2026-12-02 | run | `dirname` drops a trailing newline of a name: pruning the empty parents after a rename would have missed such a folder → `${x%/*}` (suite, names with newline) |
| 2026-12-04 | restore | a stop during a copy left the files rsync had already finished uncounted: the next plan no longer lists them, and the tile said 12 of 14 restored files (VM) → the stopped copy is recorded (`copied stopped`), the summary counts only checked units |
| 2026-12-04 | gui | after a plugin update (or reboot) during a restore the plan in RAM was gone and the Restore tab only said "no plan for this failure yet" (VM) → the tab makes the plan itself once Unraid's part is done |
| 2026-12-04 | plan | a refused plan reached the GUI as "no plan" only (the reason went to the cli's stderr) → `costrel-plan` passes it on ("no plan: disk9 is not in the array inventory") |
| 2026-12-04 | i18n | the formats extractor missed `fail($x ?: '…')` and `return [null, ['…']]`: nine messages had no German → extractor extended, translated |
| 2026-12-04 | test | "stopped after the copy" checked the status with `test("^copy")`, which `copied` does not match: it passed only while the state stayed `copying` → exact status |
| 2026-12-04 | gui | the status sent its codes under `reasons` and the journal's `why`, both keys translated on the way out: `never` arrived as "nie" (VM) → `alerts` and `watch.cause`, codes never under a translated key |
| 2026-12-04 | test | "the run after the first one only sets the time of the loose files' folder" failed now and then: it allows 0 or 1 copy but read the count file with `wc -l <`, which fails when no copy made it (whether one is needed depends on the order the first run created the folders) → the check creates the empty count file first |
| 2026-12-04 | gui | adding a share as a source that the inventory already knew (it was a source before) showed no units: the inventory found nothing changed, and only a changed inventory runs the assignment → after "add a source" `costrel-assign` runs in any case (VM, then a suite check that fails without the fix) |
| 2026-12-04 | gui | the units table had an empty cell in the middle of most rows (growth); in the VM the following cells shifted left under the wrong header (the theme's exact rule not pinned down) → no empty cell before the last one |
| 2026-12-04 | setup | `costrel-setup list` ran `blkid -p` on every disk, array disks included: each run, verify and restore looked for its disk that way and woke the whole array, which the fast run is meant to avoid → only USB disks not assigned in Unraid are probed (VM: 28 → 0 sectors per array disk) |
| 2026-12-04 | run | design: a fast run that compared only the units with journal entries would skip a unit assigned since the last complete run whose first copy was cut short → such units are always compared (`since` > `synced`, like the pending count) |
| 2026-12-04 | run | the space forecast counted only the net growth: a changed 500 MB file of the same size needed 1 byte, rsync built the new copy next to the old one and the cold disk ran full (rsync 11, VM) → the peak: growth + the biggest changed file − deletions, and `--delete-before` so the deletions are done when they are counted |
| 2026-12-04 | run | every run made and removed `.costrel-partial` in every unit: the unit folder's time never matched, every dry run listed `.d..t ./`, and on a full disk the `mkdir` failed for every unit → idle units are not touched, the partial dir only for file data, the folder time restored after removing it; a unit that does not fit drops its leftovers |
| 2026-12-04 | auto | during its own install `update_cron` does not know the plugin, the cron file also went to `dynamix/`; left there, the next `update_cron` would run everything twice → `cron-write` again a minute later (`at`), and `cron`/`remind` under `flock -n` |
| 2026-12-04 | exclude | design: dropping a cold disk's excluded copies with `--delete-excluded` (the plain way) would also have deleted through the loose files' `- /*/` rule, i.e. the folders of the other units → hide rules (`H`) per unit, the brake counts what they delete |
| 2026-12-04 | test | `exclude-rsync.sh` stayed green with a deliberately broken `?`: its only case (`x.yz`) was already excluded by another pattern (`Serien/[!S]*`) → a case may not be covered by a second pattern; a matcher test gets negative runs with planted bugs (wrong `?`, folder rule on files, unanchored path, lost negation, missed excluded unit) |
| 2026-12-04 | history | a power cut in the middle of an append leaves a line without its newline; the next append joined it and the reader dropped both → `costrel_history_add` closes a torn last line first (suite check) |
| 2026-12-04 | i18n | the end of a run, verify or restore was worded by inline jq in the scripts; the suite never ran it (no real disk in the container), so its parts were checked by nobody and partly unmatchable ("3 files" too short for a format, `; …` hanging on a sentence) → `include/notify.php`, one message per line, every status checked in English and German |
| 2026-12-04 | i18n | the formats check accepted any pattern that matched: without an entry of its own "Costrel: m1 not verified" went through "Costrel: %s verified" as "Costrel: m1 not geprüft", and "inventory refused: …" through the GUI's "inventory %s" (negative test) → every format needs its own entry; end-of-job texts checked strictly for English left in a captured value |
| 2026-12-04 | i18n | the extractor's word filter ("3 letters, space, 2 letters") skipped every notification subject ("Costrel: %s done": a colon between the words, the `s` of `%s` counted as a letter) → words of 2+ letters, placeholders removed first |
| 2026-12-04 | gui | a hint ("every share is a source already", "add a source first") came as a red "Error" dialog → `Costrel.util.toast(msg, 'info')` (VM, Phase 3 acceptance) |
| 2026-12-04 | i18n | counts without a text for 1: "1 werden geschrieben", "seit 1 Tagen", "1 Einheiten haben keine Cold-Platte", "Ihre 1 Einheiten" (English alike: "1 units") → a text of its own for 1 in the GUI and the reminders; the reminder's two facts on two lines (VM, Phase 3 acceptance) |
| 2026-12-04 | i18n | the array check's refusal read "array check: disk_missing - disk3 is missing - restore mode?": a stage code, parts joined by " - " (the reverse matcher splits at "; " and ", " only), and none of the check's messages in the catalog; the GUI showed "check fails (disk_missing)" → messages "; "-joined and in the catalog, words per stage in the GUI, restore reasons without codes |
| 2026-12-04 | i18n | the formats extractor did not see `$r['why'] = ..`, the array check's `$add(..)` nor the branches of `?:`: the restore reasons of a plug-in notification had no German → extracted (tokenizer for `?:`), comments and log lines skipped |
| 2026-12-04 | gui | the Overview tile named no last successful run (concept: "letzter erfolgreicher Lauf"): after a brake it showed only "brake · 1 min ago" → row "Last complete run" from `last_run.synced`, shown when the last run did not handle every unit |
| 2026-12-04 | gui | the open "Pending" list spilled far out of its tile: Unraid's `default-base.css` gives every `td` `white-space: nowrap` and 2.6rem, and four columns do not fit 250 px → the whole row is the `<summary>`, the list under it at full width, one unit on two lines (divs, not a table) |
| 2026-12-04 | gui | after a reboot or a plugin update a braked disk showed "stopped by the brake" without a way on: `brake.json` is in RAM (`/var/local/costrel`, removed with the plugin) and the release button needs it → hint plus "Run again": the run stops at the brake again before it writes and brings back details and release |
| 2026-12-05 | gui | `costrel_script` read stderr only after stdout's end: costrel-assign logs a line per unit before its JSON, and past 64 KiB (some 600 units placed at once, the first plan of a large share) it waited on the full pipe while the GUI waited for it → stderr into a temp file (suite: 3000 lines) |
| 2026-12-05 | restore | `costrel-plan` took no lock: the Restore tab's plan and a restore's own plan could run at once (same temp names; both delete and rewrite `plan/`), and a tab plan between a restore's plan and its `restore-prepare` could empty the lists it reads → `locks/plan`, held by the restore until it has read the plan |
| 2026-12-05 | restore | present mode had two rules: costrel-plan wanted md `STARTED` and fs `Started`, the Restore tab only `STARTED` → while a disk was formatted the tab asked for a plan the script did not make → `costrel_plan_mode` for both |
| 2026-12-05 | restore | the finish failed when another inventory (cron) held its lock: exit 75, "run costrel-restore finish again" → `costrel-inventory --wait` (VM: waited 8 s, then finished) |
| 2026-12-05 | restore | a unit begun on a slot that then left the targets stayed in `items.json` without a root: never copied or checked, and every restore from that disk ended "stopped" → not handed on |
| 2026-12-05 | logs | restore and verify logs escaped a unit name twice (`Zeile\\nUmbruch`) and wrote German into English logs ("(Dateien)", "1,50 GB"); the finish's refusal reason in the English GUI too → English helpers for logs and messages, German only in COSTREL-INHALT.txt |
| 2026-12-05 | run | `cd_disk_json` matched id or label in one go: a 6-hex label equal to another disk's id gave two disks (two JSON lines in `D`) → the id first, one disk at most |
| 2026-12-05 | watch | new units whose assignment failed were never tried again while the watcher ran (`$tried` kept them) → tried again after 5 min |
| 2026-12-05 | setup | the serial check of `costrel-setup disk` did nothing (its `\|\| die` sat in the comment); harmless, the verdict refused an empty or odd serial before the wipe → a real check |
| 2026-12-05 | gui | first install on the real box (found by the owner): the Overview showed "watcher incomplete" in orange and "the set is full" for 440 units with no cold disk planned, and the Assignment tab "needs another disk"; the first inventory had read only the one disk that ran, with no button to read the rest → status: the journal warns only after a disk's first complete run, "full" only with a set; `inventory.missing`, a button (`op=inventory`), planning waits for a complete inventory |
| 2026-12-05 | gui | after adding a source in the Assignment tab, "Set up a disk" in the Overview said "add a source first": every tab is on one page and the Overview judged by the state it had loaded before → `Costrel.util.onShow` reloads a tab when it is shown, and "Set up a disk" loads the state first |
| 2026-12-08 | gui | after "Set up a disk" in the Overview the Assignment tab still showed the old set until Ctrl+R (owner): reloading only when a tab is shown missed it → every successful POST marks every tab stale, `Costrel.util.live` reloads it when its dialogs allow |
| 2026-12-08 | gui | "Eject" stuck out of the disk tile on the box (owner): tiles were at most ~260 px (`minmax(24rem)`, Unraid's 1rem = 10px), three German buttons need ~330 px and the foot did not wrap; checked only through the API → tiles at least 34rem, the foot wraps; checked in the real WebUI (headless Firefox) at 620-1920 px |
| 2026-12-08 | run | the first run onto an empty disk woke all four array disks at once in its comparison (owner, on the box): every unit's dry run ran up front, though new units are exempt from the brake → their dry run waits until right before their copy (`costrel_run_deferred`), the array disks wake one by one in slot order |
| 2026-12-08 | run | the owner's USB array (four disks behind one enclosure) dropped out early in a run, the box hung; the old scripts never had more than one rsync on the array, Costrel's cron inventory (`find` over the running disks, copies onto each) could run beside a run → a run, verify or restore holds the inventory's lock for its whole time (cause not proven: the syslog was in RAM) |
| 2026-12-09 | gui | the dashboard tile jumped every 15 s during a run (owner's screen recording): Shive's tile fills every `[data-prog-for]` on the page and emptied ours until our next poll; not seen in the VM (no Shive) until Shive's fill was played into the real dashboard → own attribute `data-costrel-prog`; also: Unraid's dashboard cell is `nowrap`, the bar's text widened the column and broke inside "1,5 MB/s" → wraps between its parts |
| 2026-12-09 | gui | the inventory button seemed to do nothing (owner, on the box; the syslog showed every press scanning all four disks, "unchanged"): the chip and the tile showed the generation's `created`, which an unchanged scan does not move ("4 days ago"), and there was no feedback → they show when it was read (the oldest disk's scan), "running…", and the result as a message (`--report`). In the VM the result vanished after a scan under a second: swal is one box, and the "Reading…" toast's 2.5 s timer closed it too → the result is looked for after 3 s |
| 2026-12-09 | setup | a USB disk with data could be offered as blank: blkid prints nothing for several signatures (VM, util-linux 2.42: ext4 with a FAT boot sector → exit 2, "nothing found", not the 8 of its man page), and a partition the kernel sees counted only for swap → `wipefs --no-act` counts every signature, a kernel partition or a failed probe is content; checked on real disks in the VM |
| 2026-12-09 | watch | the reader never forgot a unit it had tried to assign: one placed, deleted, dropped from the table after its grace period and made anew while the watcher ran got its disk only with the next run, not at once → only the units still unplaced stay tried (`costrel_watch_due`) |
| 2026-12-09 | gui | durations and ages rounded hours and minutes apart: "1 h 60 min", "60 min", "60 min ago", "24 h ago" → whole minutes first |
