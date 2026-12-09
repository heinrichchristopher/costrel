#!/bin/bash
# costrel - the part of a verify between mount and unmount, sourced by costrel-verify (and by the
# test suite with a plain directory as the cold disk) after lib/run.sh (run_rsync, run_reap).
# Decisions are PHP's (include/verify.php).
#
#   verify_disk <disk id> <mount point> [--restart]
#     open or continue the cycle -> per open unit: rsync -n --checksum array -> disk, evaluate ->
#     close the cycle when complete, state to the flash
#   Sets VERIFY_SUMMARY (JSON of verify-finish) and VERIFY_STATUS. Returns 0 when it got to the end.
#
# Stopping: the caller's TERM trap sets RUN_STOP=1 and calls run_reap; the unit being checked
# stays open for the next verify.

VERIFY_SUMMARY=""
# shellcheck disable=SC2034  # read by the caller (costrel-verify)
VERIFY_STATUS=""

verify_disk() {
  local disk="$1" mnt="$2" restart=() vd sum i mode src dst rc res out opts pdir lost=0 flags=()
  [ "${3:-}" = --restart ] && restart=(--restart)
  vd="$COSTREL_VAR/verify/$disk"
  sum=$($COSTREL_CLI verify-prepare "$disk" "$mnt" "${restart[@]}") || { log "verify: no plan"; return 1; }
  log "verify: $(jq -r '"\(.label): \(.todo) of \(.units) units to verify" + (if .resumed then " (continuing the verify begun \(.cycle | todate[:10]))" else "" end)' <<<"$sum")"
  pdir="${COSTREL_RUN_PARTIAL:-.costrel-partial}"
  # the options of the run, so the comparison is the one a run makes; --partial-dir also keeps
  # interrupted transfers out of it
  opts=(-aAXH --filter='-x security.selinux' --numeric-ids --no-human-readable --delete --partial-dir="$pdir" --dry-run --checksum --stats --itemize-changes --out-format='%i %l %n')

  while IFS= read -r -d '' i && IFS= read -r -d '' mode && IFS= read -r -d '' src && IFS= read -r -d '' dst; do
    [ "$RUN_STOP" = 1 ] && break
    run_progress "$vd" verify "$i"
    if [ ! -d "$src" ]; then
      res=vanished
    else
      local f=(); run_unit_filters "$vd" "$i" "$mode"
      run_rsync "$vd/$i.out" "$vd/$i.err" "${opts[@]}" "${f[@]}" "$src/" "$dst/"
      rc=$?
      [ "$RUN_STOP" = 1 ] && break                         # this unit stays open
      if [ "$rc" = 0 ] || [ "$rc" = 24 ]; then res=ok     # 24: a file vanished on the array meanwhile
      else
        res=error; log "verify: rsync $rc for item $i: $(tail -2 "$vd/$i.err" | tr '\n' ' ')"
        if ! run_disk_present; then lost=1; fi
      fi
    fi
    out=$($COSTREL_CLI verify-unit "$disk" "$i" "$res") || { log "verify: could not record item $i"; return 1; }
    jq -r '.log[] | "verify: \(.)"' <<<"$out" | while IFS= read -r l; do log "$l"; done
    rm -f "$vd/$i.out" "$vd/$i.err"
    [ "$lost" = 1 ] && break
  done < <($COSTREL_CLI verify-items "$disk")

  [ "$RUN_STOP" = 1 ] && flags+=(--stopped)
  [ "$lost" = 1 ] && flags+=(--lost)
  VERIFY_SUMMARY=$($COSTREL_CLI verify-finish "$disk" "${flags[@]}") || { log "verify: finishing failed"; return 1; }
  # shellcheck disable=SC2034  # read by the caller
  VERIFY_STATUS=$(jq -r .status <<<"$VERIFY_SUMMARY")
  jq -r '.errors[] | "verify: \(.)"' <<<"$VERIFY_SUMMARY" | while IFS= read -r l; do log "$l"; done
  return 0
}
