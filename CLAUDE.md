# CLAUDE.md

Costrel is an Unraid plugin for one scenario: a data disk of a parity-less array fails and is
replaced; Costrel says what was on it, which cold disk (external XFS disk in a USB dock) holds which
part, what was never backed up, and guides the restore. The concept is
`docs/KONZEPT.md` (German, the source of truth for behaviour); `docs/ANNAHMEN.md` tracks which of
its assumptions have been checked. Shive (`../shive`, same author) is the template for look,
structure, build and release: read its `CLAUDE.md` and `docs/ARCHITECTURE.md` before building a
subsystem that has a Shive counterpart (udev trigger, run state, brake, tiles, i18n, build.sh).

## Status

Everything in `docs/KONZEPT.md` is built except its "Offene Punkte", checked in the Unraid test VM;
the plugin runs on the owner's server. Claude does not connect to that server unless asked. Code-level
rules per subsystem, the known limits (section 13) and the bug log (section 14):
`docs/ARCHITECTURE.md` (English, like Shive's; add a line to the bug log for non-trivial bugs).
`README.md` (English) and `README.de.md` (German) describe the plugin for users: keep both in step
with the code and with each other (same sections, same images in `docs/images/`).

## Commands

```bash
dev/ct.sh all            # lint + regression suite in a rootless Podman container (also: lint, test, shell)
dev/vm/vm.sh status      # Unraid test VM (KVM, qemu:///system): create/start/stop/ssh/push/plug/... see dev/vm/vm.sh
./build.sh 2026.12.09beta # package + build/local/costrel.plg for a test install (docs/ARCHITECTURE.md, 12)
```

- Releases are made on GitHub only: Actions → Release (`.github/workflows/release.yml`, Shive's).
  Every user-visible change adds its line to `CHANGES.next.md` (English, `- ...`). Never commit a
  `costrel.plg` that a local build patched (version, MD5); the workflow writes those.
- `test/lint.sh`: `bash -n` + `shellcheck -S warning -x` on every shell file, `php -l`, JS syntax,
  `xmllint` on `costrel.plg`, `perl -c`, and a ban on `| grep -q` (pipefail + SIGPIPE, Shive bug log).
- `test/run.sh`: linear PASS/FAIL suite, one `sec` per area; new features and fixes get a check.
  Runs as root in the container (it may write under `/boot`, `/var`, `/mnt`): it copies `src/` to
  `/`, puts `test/fakes/` (`mountpoint`, `find`, `emcmd`, `at`) first in PATH and feeds emhttpd's state
  from the fixtures. `php test/t.php '<expr>'` evaluates a PHP expression with the modules loaded.
  The preflight library it sources sets `pipefail`: a check that pipes a failing command into `jq`
  fails, capture first.
- Rootless Podman has no loop devices: anything that needs a real block device, XFS mount, udev
  or emhttp runs in the VM (`dev/vm/vm.sh push`, then `dev/vm/vm.sh ssh …`).
- The VM boots from a real USB stick passed through by vendor:product (`vm.sh usb-flash`, state in
  `.state/flash-usb`) and runs a normal Unraid trial: real emhttpd, shfs and array. Fallback
  without the stick (`vm.sh usb-off`): QEMU's virtual stick, which Unraid blacklists for licences;
  then `dev/vm/guest/array-sim` drives
  Unraid's GPL md driver through `/proc/mdcmd` like emhttpd (real disk/array states, own
  superblock file), mounts the pools, uses mergerfs as `/mnt/user` and writes the emhttp state
  files and events; emhttpd is stopped meanwhile. Do not run emhttpd/shfs past the licence check.
  Real hardware (dock, bay, SMART, spin-down) comes only from the preflight on the real box.
- Real-Unraid setup steps go through `emcmd` (WebUI form commands): `dev/vm/guest/real-setup.sh`.
  `vm.sh stop` stops the array and copies the stick's `config/` for `save`; `restore` hands it
  back through a transfer disk that `config/go` unpacks before emhttpd starts.
- `dev/vm/preflight-vm.sh` runs the preflight in the VM, hardware rounds included (FIFO answers,
  scripted plug/unplug).
- The working title was "Stave". Test-VM internals keep it on purpose, because existing volumes,
  snapshots and the stick's `config/go` depend on them: VM `stave-unraid`, disk serials
  `STAVEDISK…`/`STAVEPOOL1`/`STAVECACHE1`/`STAVE-<NAME>`, flash dir `config/stave-dev`, hostname
  `stave-vm`, transfer disk `STAVEXFER`. Everything product-facing is `costrel`.
- The VM's root password is `password`; it lives only on libvirt's NAT network. The SSH key is in
  `dev/vm/.state/` (git-ignored).

## Rules carried over from Shive

- Nothing is hard-coded: no share, disk or pool names, no paths of the owner's server. Examples
  in docs may use them (`media`, `minikeg`, media1-3).
- Identity by random, never-reused 6-hex ids; free text (labels, folder names) never reaches a
  shell command, a path or an `onclick`.
- Bash orchestrates, PHP holds decisions and the GUI backend (`cli.php` for scripts, `api.php`
  for the GUI, GET read / POST + CSRF write). One rule, one implementation.
- `set -o pipefail` everywhere; never `... | grep -q`.
- File lists are NUL-separated (`--files-from -0`); names with quotes, `[REC]`, umlauts, `·`,
  `$`, leading `-` are mandatory test cases (`dev/vm/guest/testdata.sh` creates them).
- English in code, state and logs; German translation on the way out (Shive's i18n model).
  Exception: the dev tools `preflight/` and `dev/` talk German to the owner.
- Flash (`/boot`) is written only when content changes.
