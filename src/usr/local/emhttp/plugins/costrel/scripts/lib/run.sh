#!/bin/bash
# costrel - the part of a backup run between mount and unmount, sourced by costrel-run (and by the
# test suite with a plain directory as the cold disk). Decisions are PHP's (include/run.php).
#
#   run_disk <disk id> <mount point>
#     scan -> plan -> renames -> dry run per unit -> brake (braked: renames undone) -> deletions ->
#     copy per unit (space forecast first) -> scan -> cold inventory, assignment,
#     COSTREL-INHALT.txt, manifest
#   Sets RUN_SUMMARY (JSON of run-finish) and RUN_STATUS. Returns 0 when it got to the end.
#
# Stopping: the caller's TERM trap sets RUN_STOP=1 and calls run_reap; the loops end after the
# current step, the disk is scanned and recorded as it is. RUN_LOST=1 (set by the caller when the
# disk vanished) skips the final scan.

RUN_RSYNC_PID=""
RUN_STOP=0
RUN_LOST=0
RUN_FULL=${RUN_FULL:-0}   # 1: compare every unit (costrel-run --full), also when a fast run would do
RUN_SUMMARY=""
# shellcheck disable=SC2034  # read by the caller (costrel-run)
RUN_STATUS=""

# is the cold disk still there? costrel-run overrides this (mount point, device); a plain
# directory (tests) is always there
run_disk_present() { return 0; }

# end the rsync of this run: own process group (setsid), so its helpers go too. On TERM rsync's
# receiver moves the interrupted file into the partial dir; it may outlive the main process, so
# wait for the whole group (at most 30 s) before KILL - killing it early left its temp file behind
# (VM, 02.12.2026)
run_reap() {
  local pid="$RUN_RSYNC_PID" _
  [ -n "$pid" ] || return 0
  kill -TERM -- "-$pid" 2>/dev/null
  for _ in $(seq 1 300); do kill -0 -- "-$pid" 2>/dev/null || break; sleep 0.1; done
  kill -KILL -- "-$pid" 2>/dev/null
  RUN_RSYNC_PID=""
}

# rsync in the background, so a trapped TERM is handled at once; stdout/stderr to files
run_rsync() {   # <out> <err> <args...>
  local out="$1" err="$2" rc; shift 2
  LC_ALL=C setsid rsync "$@" > "$out" 2> "$err" 4>&- 6>&- 7>&- 8>&- &
  RUN_RSYNC_PID=$!
  wait "$RUN_RSYNC_PID"; rc=$?
  # a trap interrupted wait: wait again for the real status
  while kill -0 "$RUN_RSYNC_PID" 2>/dev/null; do wait "$RUN_RSYNC_PID"; rc=$?; done
  RUN_RSYNC_PID=""
  return "$rc"
}

# where a run, verify or restore is, for the GUI (include/progress.php): one line in its RAM dir,
# "phase<TAB>item<TAB>bytes done before this item<TAB>since" (since: the start of the copying)
run_progress() {   # <dir> <phase> [item] [done] [since]
  printf '%s\t%s\t%s\t%s\n' "$2" "${3:-}" "${4:-0}" "${5:-0}" > "$1/progress.tmp" && mv -f "$1/progress.tmp" "$1/progress"
}

# find records of the disk's share folder (partial transfers left out)
run_scan() {   # <share dir> <out>
  find "$1" -name "${COSTREL_RUN_PARTIAL:-.costrel-partial}" -type d -prune -o -type f -printf '%H\t%s\t%T@\t%b\t%P\0' > "$2"
}

# bytes in the partial dirs of a unit's folder (loose: only the folder's own partial dir)
run_partial_find() {   # <mode> <dir> <find action...>
  local mode="$1" dir="$2" p="${COSTREL_RUN_PARTIAL:-.costrel-partial}"; shift 2
  [ -d "$dir" ] || return 0
  if [ "$mode" = loose ]; then
    [ -d "$dir/$p" ] && find "$dir/$p" -mindepth 1 -maxdepth 1 -type f "$@"
  else
    find "$dir" -path "*/$p/*" -type f "$@"
  fi
  return 0
}
run_partial_bytes() { run_partial_find "$1" "$2" -printf '%s\n' | awk '{ s += $1 } END { printf "%d", s }'; }
run_partial_drop() {
  local p="${COSTREL_RUN_PARTIAL:-.costrel-partial}"
  run_partial_find "$1" "$2" -delete
  if [ "$1" = loose ]; then rmdir "$2/$p" 2>/dev/null
  elif [ -d "$2" ]; then find "$2" -type d -name "$p" -empty -delete 2>/dev/null; fi
  return 0
}
# free space as it really is: XFS releases the blocks of deleted files in the background
# (inode GC), df shows them only after a sync of the file system
run_avail() { sync -f "$1" 2>/dev/null; df -B1 --output=avail "$1" | tail -1 | tr -d ' '; }

# removes empty folders above $1 up to (not including) $2 (no dirname: a name may end in a newline)
run_prune_up() {
  local d="${1%/*}"
  while [ "${#d}" -gt "${#2}" ] && [ "${d#"$2"/}" != "$d" ]; do rmdir -- "$d" 2>/dev/null || break; d="${d%/*}"; done
}

# the renames PHP planned (rename.list0: NUL pairs below the share): each file to its new name,
# never over something that is there (it is skipped then: rsync sorts it out). Done pairs go to
# ren.done for run_renames_undo; failures to ren.fail. Count of renames in ren.n.
run_renames() {   # <root> <run dir>
  local root="$1" rd="$2" from to n=0 skip=0 fail=0
  : > "$rd/ren.done"
  while IFS= read -r -d '' from && IFS= read -r -d '' to; do
    [ "$RUN_STOP" = 1 ] && break
    from="$root/$from"; to="$root/$to"
    if { [ ! -e "$from" ] && [ ! -L "$from" ]; } || [ -e "$to" ] || [ -L "$to" ]; then skip=$((skip + 1)); continue; fi
    if mkdir -p -- "${to%/*}" && mv -T -- "$from" "$to"; then
      printf '%s\0%s\0' "$from" "$to" >> "$rd/ren.done"
      n=$((n + 1)); run_prune_up "$from" "$root"
    else
      fail=$((fail + 1))
    fi
  done < "$rd/rename.list0"
  echo "$n" > "$rd/ren.n"
  [ "$n" -gt 0 ] && log "run: $n files renamed on the disk instead of copied again"
  [ "$skip" -gt 0 ] && log "run: $skip planned renames skipped (the file is gone, or its new name is taken)"
  if [ "$fail" -gt 0 ]; then log "run: $fail renames failed - those files are copied again"; : > "$rd/ren.fail"; return 1; fi
  [ "$RUN_STOP" != 1 ]                                     # stopped halfway: the next run does the rest
}

# a braked run leaves the disk as it was: the renames back, newest first
run_renames_undo() {   # <root> <run dir>
  local root="$1" rd="$2" a b i bad=0 from=() to=()
  [ -s "$rd/ren.done" ] || return 0
  while IFS= read -r -d '' a && IFS= read -r -d '' b; do from+=("$a"); to+=("$b"); done < "$rd/ren.done"
  for ((i = ${#from[@]} - 1; i >= 0; i--)); do
    if [ ! -e "${from[i]}" ] && [ ! -L "${from[i]}" ] && mkdir -p -- "${from[i]%/*}" && mv -T -- "${to[i]}" "${from[i]}"; then
      run_prune_up "${to[i]}" "$root"
    else
      bad=$((bad + 1))
    fi
  done
  : > "$rd/ren.done"; echo 0 > "$rd/ren.n"
  if [ "$bad" -gt 0 ]; then log "run: $bad renames could not be undone"; : > "$rd/ren.fail"; return 1; fi
  log "run: ${#from[@]} renames undone (braked)"
  return 0
}

# the filters of copy item <i> into the caller's array f: the held files it protects, then the
# source's exclusions (hide rules: the cold disk's copy goes with --delete) - merge files with any
# byte but NUL in a rule, so --from0; the held files first, the first matching rule wins - and for
# loose files the subfolders (other units, protected)
run_unit_filters() {   # <run dir> <i> <mode>
  local mf=()
  [ -s "$1/hold/$2" ] && mf+=(--filter="merge $1/hold/$2")
  [ -s "$1/excl/$2" ] && mf+=(--filter="merge $1/excl/$2")
  [ ${#mf[@]} -gt 0 ] && f+=(--from0 "${mf[@]}")
  [ "$3" = loose ] && f+=(--filter='- /*/')
  return 0
}

run_disk() {
  local disk="$1" mnt="$2" rd share root sum brake verdict="" i mode src dst rc opts pdir need avail partial res reserve stop_flags=() ren_ok=1 xdone=0 since=0
  rd="$COSTREL_VAR/run/$disk"
  rm -rf "$rd"; mkdir -p "$rd/dry" "$rd/copy" "$rd/del" || return 1
  share=$($COSTREL_CLI disk-list | jq -r --arg d "$disk" '.[$d].source // empty') || return 1
  share=$($COSTREL_CLI source-list | jq -r --arg s "$share" '.[$s].share // empty') || return 1
  [ -n "$share" ] || { log "run: no source for disk $disk"; return 1; }
  root="$mnt/$share"
  mkdir -p "$root" || { log "run: cannot create $root"; return 1; }

  # ---- plan
  run_progress "$rd" scan
  run_scan "$root" "$rd/before.scan" || { log "run: $root could not be read completely"; return 1; }
  local full=(); [ "$RUN_FULL" = 1 ] && full=(--full)
  sum=$($COSTREL_CLI run-prepare "$disk" "$mnt" "$rd/before.scan" "${full[@]}") || { log "run: no plan"; return 1; }
  log "run: $(jq -r 'if .mode == "fast" then "fast run: \(.copy) units compared, \(.skipped) unchanged left alone (\(.mode_why))" else "full run: every unit compared (\(.mode_why))" end' <<<"$sum")"
  log "run: $(jq -r '"\(.label): \(.copy) units to back up (\(.first) new on this disk), \(.delete) to delete, \(.keep|length) kept, \(.totals.files) files on the disk, \(.rename) to rename"' <<<"$sum")"
  # the copies go array disk by array disk (costrel_order_by_slot): each disk is read in one stretch
  jq -r 'select(any(.order[]; .slot != "")) | "run: order by array disk: " + ([.order[] | (if .slot == "+" then "several disks" elif .slot == "" then "not in the inventory" else .slot end) + " (" + (if .units == 1 then "1 unit" else "\(.units) units" end) + ")"] | join(", "))' <<<"$sum" | while IFS= read -r l; do log "$l"; done
  jq -r '.keep[] | if .why == "gone" then "run: kept until \(.until | todate[:10]): \(.unit) (vanished from the array)" elif .why == "held" then "run: kept while it holds files for another disk: \(.unit)" else "run: kept until the move is complete: \(.unit)" end' <<<"$sum" | while IFS= read -r l; do log "$l"; done
  [ "$(jq -r '.hold' <<<"$sum")" -gt 0 ] && log "run: $(jq -r '.hold' <<<"$sum") files moved to a unit of another disk are kept here until that disk has them"
  jq -r '.unknown[] | "run: not explained by any unit of this disk (left alone): \(.unit) (\(.files) files)"' <<<"$sum" | while IFS= read -r l; do log "$l"; done
  jq -r '.unsafe[] | "run: unit name cannot be a path, skipped: \(.)"' <<<"$sum" | while IFS= read -r l; do log "$l"; done
  pdir="${COSTREL_RUN_PARTIAL:-.costrel-partial}"
  opts=(-aAXH --filter='-x security.selinux' --numeric-ids --no-human-readable --delete-before --partial-dir="$pdir")

  # ---- renames first: the dry runs then see only what really changed
  run_progress "$rd" rename
  run_renames "$root" "$rd" || ren_ok=0

  # ---- dry run per unit; units new on this disk or moving onto it wait until right before their
  # copy (costrel_run_deferred): the brake never counts them, and comparing them up front woke
  # every array disk at the start of a run onto an empty disk (owner, 08.12.2026)
  while IFS= read -r -d '' i && IFS= read -r -d '' mode && IFS= read -r -d '' src && IFS= read -r -d '' dst; do
    [ "$RUN_STOP" = 1 ] && break
    if [ ! -d "$src" ]; then echo vanished > "$rd/copy/$i"; echo skip > "$rd/dry/$i.rc"; continue; fi
    run_progress "$rd" compare "$i"
    local f=(); run_unit_filters "$rd" "$i" "$mode"
    run_rsync "$rd/dry/$i.out" "$rd/dry/$i.err" "${opts[@]}" "${f[@]}" --dry-run --itemize-changes --out-format='%i %l %n' "$src/" "$dst/"
    rc=$?; echo "$rc" > "$rd/dry/$i.rc"
    if [ "$rc" != 0 ] && [ "$rc" != 24 ] && [ "$RUN_STOP" != 1 ]; then
      echo error > "$rd/copy/$i"; log "run: dry run failed for item $i (rsync $rc): $(tail -2 "$rd/dry/$i.err" | tr '\n' ' ')"
    fi
  done < <($COSTREL_CLI run-items "$disk" dry)

  # ---- brake
  if [ "$RUN_STOP" != 1 ]; then
    brake=$($COSTREL_CLI run-brake "$disk") || { log "run: brake evaluation failed"; return 1; }
    verdict=$(jq -r .verdict <<<"$brake")
    case "$verdict" in
      stop) log "run: BRAKE - nothing is written to this disk. $(jq -r '.reasons | join("; ")' <<<"$brake"). Most affected: $(jq -r '[.top[] | "\(.unit) (\(.files))"] | join(", ")' <<<"$brake"). If this was intended: costrel-run release, then run again."
            run_renames_undo "$root" "$rd"; ren_ok=0 ;;
      released) log "run: brake passed once as released: $(jq -r '.reasons | join("; ")' <<<"$brake")" ;;
    esac
  fi

  if [ "$RUN_STOP" != 1 ] && [ "$verdict" != stop ]; then
    # ---- deletions first: they make room
    run_progress "$rd" delete
    while IFS= read -r -d '' i && IFS= read -r -d '' mode && IFS= read -r -d '' _ && IFS= read -r -d '' dst; do
      [ "$RUN_STOP" = 1 ] && break
      case "$dst" in "$root"|"$root"/*) ;; *) echo error > "$rd/del/$i"; log "run: refused to delete outside $root"; continue ;; esac
      if [ "$mode" = dir ] && [ "$dst" != "$root" ]; then
        rm -rf -- "$dst"; rc=$?
      elif [ "$mode" = loose ]; then
        if [ -d "$dst" ]; then find "$dst" -mindepth 1 -maxdepth 1 -type f -delete; rc=$?; else rc=0; fi
      else
        rc=1
      fi
      if [ "$rc" = 0 ]; then
        echo ok > "$rd/del/$i"
        if [ "$dst" != "$root" ]; then rmdir "$dst" 2>/dev/null; run_prune_up "$dst" "$root"; fi
      else echo error > "$rd/del/$i"; log "run: could not delete item $i"; fi
    done < <($COSTREL_CLI run-items "$disk" delete)

    # ---- copy per unit, each after a space forecast
    reserve=$(jq -r '.reserve' <<<"$sum")             # the hard limit (ASSIGN_HARD_PCT) of the disk
    since=$(date +%s)
    while IFS= read -r -d '' i && IFS= read -r -d '' mode && IFS= read -r -d '' src && IFS= read -r -d '' dst; do
      [ "$RUN_STOP" = 1 ] && break
      [ -s "$rd/copy/$i" ] && continue                      # vanished or failed in the dry run
      local f=() tmp=()
      if jq -e --arg i "$i" '.deferred[$i] == true' <<<"$brake" >/dev/null; then   # its dry run now
        if [ ! -d "$src" ]; then echo vanished > "$rd/copy/$i"; continue; fi
        run_progress "$rd" copy "$i" "$xdone" "$since"
        run_unit_filters "$rd" "$i" "$mode"
        run_rsync "$rd/dry/$i.out" "$rd/dry/$i.err" "${opts[@]}" "${f[@]}" --dry-run --itemize-changes --out-format='%i %l %n' "$src/" "$dst/"
        rc=$?; echo "$rc" > "$rd/dry/$i.rc"
        [ "$RUN_STOP" = 1 ] && break
        if [ "$rc" != 0 ] && [ "$rc" != 24 ]; then
          echo error > "$rd/copy/$i"; log "run: dry run failed for item $i (rsync $rc): $(tail -2 "$rd/dry/$i.err" | tr '\n' ' ')"
          if ! run_disk_present; then RUN_LOST=1; break; fi
          continue
        fi
        brake=$($COSTREL_CLI run-dry "$disk" "$i") || { echo error > "$rd/copy/$i"; log "run: item $i: its dry run could not be read"; continue; }
        f=()
      fi
      # nothing to do: the disk is not touched (not even the partial dir, which a full disk refuses)
      if jq -e --arg i "$i" '.idle[$i] == true' <<<"$brake" >/dev/null; then echo ok > "$rd/copy/$i"; continue; fi
      need=$(jq -r --arg i "$i" '.need[$i] // 0' <<<"$brake")
      avail=$(run_avail "$mnt")
      if [ "$need" -gt 0 ] && [ "$need" -gt $((avail - reserve)) ]; then
        # files of an interrupted run (partial dir) hold space; rsync builds the new file next to
        # them, so with too little room they only block the unit: drop them and look again
        partial=$(run_partial_bytes "$mode" "$dst")
        if [ "$partial" -gt 0 ] && [ "$need" -le $((avail + partial - reserve)) ]; then
          log "run: item $i: dropping $partial bytes of interrupted transfers to make room"
          run_partial_drop "$mode" "$dst"
          avail=$(run_avail "$mnt")
        fi
      fi
      if [ "$need" -gt 0 ] && [ "$need" -gt $((avail - reserve)) ]; then
        echo nospace > "$rd/copy/$i"; log "run: no room for item $i ($need bytes needed, $avail free)"
        # its interrupted transfers help only this unit, which cannot go on: room for the others
        partial=$(run_partial_bytes "$mode" "$dst")
        if [ "$partial" -gt 0 ]; then log "run: item $i: dropping $partial bytes of its interrupted transfers"; run_partial_drop "$mode" "$dst"; fi
        continue
      fi
      run_progress "$rd" copy "$i" "$xdone" "$since"
      run_unit_filters "$rd" "$i" "$mode"
      # temp files in the unit's partial dir, not next to the files: after a crash a leftover is
      # protected from --delete and left out of the cold inventory, instead of braking the next run.
      # Only for file data: times, rights and deletions need no temp file, and a full disk refuses
      # even the folder
      if jq -e --arg i "$i" '.data[$i] == true' <<<"$brake" >/dev/null; then
        mkdir -p "$dst/$pdir" || { echo error > "$rd/copy/$i"; log "run: cannot create $dst"; continue; }
        tmp=(--temp-dir="$dst/$pdir")
      fi
      run_rsync "$rd/copy-$i.out" "$rd/copy-$i.err" "${opts[@]}" "${f[@]}" "${tmp[@]}" --info=progress2 "$src/" "$dst/"
      rc=$?
      xdone=$((xdone + $(jq -r --arg i "$i" '.xfer[$i] // 0' <<<"$brake")))
      if [ "$rc" = 0 ] && [ ${#tmp[@]} -gt 0 ]; then
        run_partial_drop "$mode" "$dst"                    # complete: leftovers of earlier runs are junk
        touch -m -r "$src" "$dst" 2>/dev/null              # removing the partial dir changed the folder's time
      fi
      if [ "$RUN_STOP" = 1 ]; then break
      elif [ "$rc" = 0 ]; then res=ok
      elif [ "$rc" = 24 ]; then res=warn; log "run: files vanished during the copy of item $i"
      else res=error; log "run: copy failed for item $i (rsync $rc): $(tail -2 "$rd/copy-$i.err" | tr '\n' ' ')"
           if ! run_disk_present; then RUN_LOST=1; echo "$res" > "$rd/copy/$i"; break; fi
      fi
      echo "$res" > "$rd/copy/$i"
      rm -f "$rd/copy-$i.out" "$rd/copy-$i.err"
    done < <($COSTREL_CLI run-items "$disk" copy)
  fi

  # ---- what the disk holds now
  run_progress "$rd" finish
  [ "$ren_ok" = 1 ] && : > "$rd/ren.ok"
  [ "$RUN_STOP" = 1 ] && stop_flags+=(--stopped)
  [ "$RUN_LOST" = 1 ] && stop_flags+=(--lost)
  if [ "$RUN_LOST" != 1 ] && run_scan "$root" "$rd/after.scan"; then
    RUN_SUMMARY=$($COSTREL_CLI run-finish "$disk" "$rd/after.scan" "${stop_flags[@]}") || { log "run: finishing failed"; return 1; }
    # install -m 0644: readable on any Linux (the flash's FAT shows every file as 0600)
    install -m 0644 "$rd/contents.txt" "$mnt/COSTREL-INHALT.txt" || log "run: could not write COSTREL-INHALT.txt"
    mkdir -p "$mnt/.costrel" && install -m 0644 "$COSTREL_PLG/inventory/cold/$disk.tsv.gz" "$mnt/.costrel/manifest.tsv.gz" \
      || log "run: could not write the manifest to the disk"
  else
    [ "$RUN_LOST" = 1 ] || log "run: the disk could not be scanned after the run"
    RUN_SUMMARY=$($COSTREL_CLI run-finish "$disk" - --lost) || { log "run: finishing failed"; return 1; }
  fi
  # shellcheck disable=SC2034  # read by the caller
  RUN_STATUS=$(jq -r .status <<<"$RUN_SUMMARY")
  jq -r '.errors[] | "run: \(.)"' <<<"$RUN_SUMMARY" | while IFS= read -r l; do log "$l"; done
  return 0
}
