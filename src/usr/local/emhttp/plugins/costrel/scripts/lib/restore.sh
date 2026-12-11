#!/bin/bash
# costrel - the restore from one cold disk, sourced by costrel-restore (and by the test suite with
# a plain directory as the cold disk) after lib/run.sh (run_rsync, run_reap, run_avail). Decisions
# are PHP's (include/restore.php).
#
#   restore_prepare <disk id> <mount point> [--user]
#     free space of every target -> restore-prepare. Sets RESTORE_PREP (its JSON). Returns 0 with
#     items, 2 nothing to do on this disk, 3 refused (no target for a slot, not enough space),
#     1 error. Run it after costrel-plan; it does not touch the cold disk.
#   restore_disk <disk id> <mount point>
#     per item: copy (rsync --files-from, --update, no --delete), then check (rsync -n --checksum
#     against the target, both sides out of the page cache). Sets RESTORE_SUMMARY (JSON of
#     restore-finish) and RESTORE_STATUS. Returns 0 when it got to the end.
#   RESTORE_JQ_SIZE
#     jq: def size(bytes; round): [number, unit] in the unit that fits, 2 decimals rounded by round
#     (floor for what is free, ceil for what is needed, round else), as costrel_size_parts in
#     include/base.php: [7.35, "TB"]. Put it before the jq program; a message writes the two apart
#     ("\($n) \($u)") so the catalog's "%d %s" gives German its decimal comma.
#
# Stopping: the caller's TERM trap sets RUN_STOP=1 and calls run_reap; a unit whose copy began
# is checked with the next restore from this disk.

RESTORE_PREP=""
RESTORE_SUMMARY=""
# shellcheck disable=SC2034  # read by the caller (costrel-restore)
RESTORE_STATUS=""
# shellcheck disable=SC2016,SC2034  # jq, not the shell; read by the caller (costrel-restore)
RESTORE_JQ_SIZE='def size(b; r): (if b >= 1e12 then [1e12, "TB"] elif b >= 1e9 then [1e9, "GB"] elif b >= 1e6 then [1e6, "MB"]
  elif b >= 1e3 then [1e3, "kB"] else [1, "B"] end) as [$f, $u] | [b / $f * 100 | r / 100, $u]; '

# drop a unit folder's files from the page cache, so the check reads them from the disk
restore_uncache() {   # <mode> <dir>
  local depth=()
  [ -d "$2" ] || return 0
  [ "$1" = loose ] && depth=(-maxdepth 1)
  find "$2" "${depth[@]}" -type f -print0 2>/dev/null | xargs -0 -r -I{} dd if={} iflag=nocache count=0 status=none 2>/dev/null
  return 0
}

restore_prepare() {
  local disk="$1" mnt="$2" user=() t path a avail=() rc
  [ "${3:-}" = --user ] && user=(--user)
  while IFS=$'\t' read -r t path; do
    [ -n "$t" ] || continue
    [ -d "$path" ] || path=$(dirname "$path")             # /mnt/user/<share> before its first file
    a=$(run_avail "$path")
    [[ "$a" =~ ^[0-9]+$ ]] && avail+=("--avail=$t:$a")
  done < <($COSTREL_CLI restore-targets "$disk")
  RESTORE_PREP=$($COSTREL_CLI restore-prepare "$disk" "$mnt" "${user[@]}" "${avail[@]}"); rc=$?
  [ $rc = 3 ] && return 3
  [ $rc = 0 ] || { log "restore: no plan for this disk"; return 1; }
  [ "$(jq -r .units <<<"$RESTORE_PREP")" -gt 0 ] || return 2
  return 0
}

restore_disk() {
  local disk="$1" mnt="$2" wd i copy mode src dst dir s d rc res out lost=0 flags=() f
  wd="$COSTREL_VAR/restore/$disk"
  while IFS= read -r -d '' i && IFS= read -r -d '' copy && IFS= read -r -d '' mode && IFS= read -r -d '' src \
        && IFS= read -r -d '' dst && IFS= read -r -d '' dir; do
    [ "$RUN_STOP" = 1 ] && break
    if [ "$copy" != 0 ]; then
      run_progress "$wd" copy "$i"
      $COSTREL_CLI restore-step "$disk" "$i" start >/dev/null || { log "restore: could not record item $i"; return 1; }
      # the share folder on a new disk: owner and mode as on the cold disk (Unraid: nobody:users 0777)
      if [ ! -d "$dst" ] && [ -d "$src" ]; then
        mkdir -p "$dst" && chown --reference="$src" "$dst" && chmod --reference="$src" "$dst" || log "restore: could not create $dst like $src"
      fi
      run_rsync "$wd/$i.copy" "$wd/$i.err" -aAXH --filter='-x security.selinux' --numeric-ids --no-human-readable --update --from0 --files-from="$wd/$i.files0" "$src/" "$dst/"
      rc=$?
      if [ "$RUN_STOP" = 1 ]; then                          # count what is there; checked with the next restore
        out=$($COSTREL_CLI restore-step "$disk" "$i" copied stopped) || { log "restore: could not record item $i"; return 1; }
        jq -r '.log[] | "restore: \(.)"' <<<"$out" | while IFS= read -r l; do log "$l"; done
        break
      fi
      case "$rc" in
        0) res=ok ;;
        23|24) res=partial ;;                                # some files could not be read
        *) res=error; log "restore: rsync $rc for item $i: $(tail -2 "$wd/$i.err" | tr '\n' ' ')"
           if ! run_disk_present; then lost=1; fi ;;
      esac
      out=$($COSTREL_CLI restore-step "$disk" "$i" copied "$res") || { log "restore: could not record item $i"; return 1; }
      jq -r '.log[] | "restore: \(.)"' <<<"$out" | while IFS= read -r l; do log "$l"; done
      [ "$res" = partial ] && grep -v '^rsync error' "$wd/$i.err" | head -5 | while IFS= read -r l; do log "restore: $l"; done
      rm -f "$wd/$i.copy"
      [ "$lost" = 1 ] && break
      [ "$res" = error ] && continue                        # the check follows with the next restore
    fi
    # ---- check: the cold unit folder against the target's, read from the disks
    run_progress "$wd" check "$i"
    s="$src${dir:+/$dir}"; d="$dst${dir:+/$dir}"
    if [ -d "$s" ] && [ -d "$d" ]; then
      sync -f "$d" 2>/dev/null
      restore_uncache "$mode" "$s"; restore_uncache "$mode" "$d"
      f=(); [ "$mode" = loose ] && f=(--filter='- /*/')
      run_rsync "$wd/$i.out" "$wd/$i.err" -aAXH --filter='-x security.selinux' --numeric-ids --no-human-readable --dry-run --checksum --update --existing \
        --itemize-changes --out-format='%i %l %n' "${f[@]}" "$s/" "$d/"
      rc=$?
      [ "$RUN_STOP" = 1 ] && break
      if [ "$rc" = 0 ] || [ "$rc" = 24 ]; then res=ok
      else
        res=error; log "restore: check: rsync $rc for item $i: $(tail -2 "$wd/$i.err" | tr '\n' ' ')"
        if ! run_disk_present; then lost=1; fi
      fi
    else
      : > "$wd/$i.out"; res=ok                              # nothing of it on both sides
    fi
    out=$($COSTREL_CLI restore-step "$disk" "$i" checked "$res") || { log "restore: could not record item $i"; return 1; }
    jq -r '.log[] | "restore: \(.)"' <<<"$out" | while IFS= read -r l; do log "$l"; done
    rm -f "$wd/$i.out" "$wd/$i.err"
    [ "$lost" = 1 ] && break
  done < <($COSTREL_CLI restore-items "$disk")

  [ "$RUN_STOP" = 1 ] && flags+=(--stopped)
  [ "$lost" = 1 ] && flags+=(--lost)
  RESTORE_SUMMARY=$($COSTREL_CLI restore-finish "$disk" "${flags[@]}") || { log "restore: finishing failed"; return 1; }
  # shellcheck disable=SC2034  # read by the caller
  RESTORE_STATUS=$(jq -r .status <<<"$RESTORE_SUMMARY")
  jq -r '.errors[] | "restore: \(.)"' <<<"$RESTORE_SUMMARY" | while IFS= read -r l; do log "$l"; done
  return 0
}
