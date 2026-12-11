#!/bin/bash
# costrel - a cold disk for a run, a verify or a restore: find it, check it, mount it, give it back.
# Sourced by costrel-run, costrel-verify and costrel-restore after lib/common.sh; one rule for all.
# The caller sets HERE (its folder) and
#   CD_WHAT    log tag: run | verify | restore
#   CD_FAILED  what did not happen, for the alert: "not backed up" | "not verified" | "not restored"
#
#   cd_lookup <ref>     D ID LABEL SERIAL UUID of an active cold disk (label or id), or die
#   cd_lock <wait>      one run, verify or restore at a time (fd 7 on locks/run; two docks: the second
#                       waits, KONZEPT "Zwei Cold-Platten gleichzeitig"); 1 = wait, else exit 75.
#                       Then the array is the job's alone: it waits for an inventory that runs and
#                       holds the inventory's lock (fd 6) until it ends, so none starts meanwhile -
#                       one stream on the array disks at a time, as the owner's old scripts had.
#                       COSTREL_INV_HELD=1 lets the job's own inventory (costrel-run's start, the
#                       finish of a restore) scan without the lock.
#   cd_refuse <msg>     no run: log, alert, exit 1
#   cd_array_check      refuses unless the array check passes (no run with a missing, replaced or
#                       unmountable disk; KONZEPT "Kritischer Punkt")
#   cd_find             the disk attached exactly once (by serial, the rule of costrel-setup), its
#                       XFS UUID as registered, nothing of it mounted: DEVNAME BYID PART
#   cd_mount <rw|ro>    at /mnt/addons/costrel/<label>; the marker /.costrel/disk.json must name
#                       this disk: MNT
#   cd_active           run/active.json (pid, for "stop"); cd_present: still mounted and attached
#   cd_unmount          unmount, drop active.json; 1 when it stayed mounted
#   cd_detach           sleep (hdparm -y) and detach (sysfs delete)
#   cd_stop <ref>       TERM to the run, verify or restore of that disk
#   cd_duration <t0> [now]  "N s" under a minute, "N min" under an hour, else "H h M min" (as dur()
#                       in js/costrel.js: whole minutes first, 7170 s is "2 h 0 min")
#   cd_notify <normal|warning|alert> <subject> <description>   the description: one message per
#                       line, lines joined with <br>; each is translated (German Unraid) and
#                       HTML-escaped on the way out, the log stays English
#   cd_job_note <summary JSON> <status>   the end of the job: its log line and notification
#                       (include/notify.php; KEEP and MIN of the script)
#   cd_history <status> [summary JSON]   the job's event in the history (include/history.php);
#                       cd_refuse records "refused" itself; a failure is logged, never fatal

CD_MOUNT_BASE=/mnt/addons/costrel
CD_ACTIVE="$COSTREL_VAR/run/active.json"
CD_NOTIFY=/usr/local/emhttp/webGui/scripts/notify
CD_MOUNTED=0

# Unraid's notify keeps one notification per event and second (Costrel_<epoch>.notify) and drops a
# second one in the same second without a word (VM: a refusal right after a verify was lost); so
# one at a time, and the next waits for a new second
cd_notify() {
  [ -x "$CD_NOTIFY" ] || return 0
  local last="$COSTREL_VAR/notify.last" subj="$2" desc="${3//<br>/$'\n'}" t
  # test/run.sh only: every notification text, one message per line, for its translation check
  [ -z "${COSTREL_TEST_CORPUS:-}" ] || printf '%s\n' "$subj" "$desc" | sed -e '/^$/d' -e 's/^/NOTIFY: /' >> "$COSTREL_TEST_CORPUS"
  if [ "${COSTREL_LANG:=$($COSTREL_CLI lang 2>/dev/null || echo en)}" = de ]; then
    t=$(printf '%s' "$subj" | $COSTREL_CLI tr 2>/dev/null) && [ -n "$t" ] && subj=$t
    t=$(printf '%s' "$desc" | $COSTREL_CLI tr 2>/dev/null) && [ -n "$t" ] && desc=$t
  fi
  desc=$(printf '%s' "$desc" | sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g' -e 's/>/\&gt;/g' | sed -e ':a' -e 'N' -e '$!ba' -e 's/\n/<br>/g')
  {
    flock 9
    [ "$(cat "$last" 2>/dev/null)" = "$(date +%s)" ] && sleep 1
    "$CD_NOTIFY" -e Costrel -s "$subj" -d "$desc" -i "$1" >/dev/null 2>&1 || true
    date +%s > "$last"
  } 9>"$COSTREL_VAR/locks/notify"
}

cd_job_note() {
  local note
  note=$(printf '%s' "$1" | $COSTREL_CLI job-note "$CD_WHAT" "${2:-error}" "${KEEP:-0}" "${MIN:-?}" 2>/dev/null) \
    || { log "$CD_WHAT: $LABEL ended with status ${2:-error} (no words for it: job-note failed)"; return 0; }
  [ -z "$(jq -r .log <<<"$note")" ] || log "$(jq -r .log <<<"$note")"
  cd_notify "$(jq -r .level <<<"$note")" "$(jq -r .subject <<<"$note")" "$(jq -r '.lines | join("<br>")' <<<"$note")"
}

# an active disk by id or label; the id first (a label may look like another disk's id), as costrel_disk_resolve
cd_disk_json() { $COSTREL_CLI disk-list | jq -c --arg d "$1" '[to_entries[] | select(.value.state == "active") | .value + {id: .key}]
  | (map(select(.id == $d)) + map(select(.label == $d)))[0] // empty'; }

cd_lookup() {
  D=$(cd_disk_json "$1"); [ -n "$D" ] || die "$CD_WHAT: $1 is not an active cold disk"
  ID=$(jq -r .id <<<"$D"); LABEL=$(jq -r .label <<<"$D"); SERIAL=$(jq -r .serial <<<"$D"); UUID=$(jq -r .uuid <<<"$D")
}

cd_lock() {
  exec 7>"$COSTREL_VAR/locks/run"
  if [ "$1" = 1 ]; then flock 7; elif ! flock -n 7; then log "$CD_WHAT: another run, verify or restore is active"; exit 75; fi
  exec 6>"$COSTREL_VAR/locks/inventory"
  if ! flock -n 6; then log "$CD_WHAT: waiting for the inventory of the array disks to end"; flock 6; fi
  export COSTREL_INV_HELD=1
}

cd_history() {
  case "$CD_WHAT" in run|verify|restore) ;; *) return 0 ;; esac
  [ -n "${ID:-}" ] || return 0
  printf '%s' "${2:-}" | $COSTREL_CLI history-add "$CD_WHAT" "$ID" "$1" >/dev/null 2>&1 || log "$CD_WHAT: the history could not be written"
  # test/run.sh only: the reason shows in the History tab, translated
  [ -z "${COSTREL_TEST_CORPUS:-}" ] || jq -r '.reason // empty' <<<"${2:-}" 2>/dev/null | sed 's/^/REASON: /' >> "$COSTREL_TEST_CORPUS" || true
}
# the job's summary for the history: its duration, whether the disk is detached, the errors as reason
cd_history_end() {   # <status> <summary JSON> <t0>
  local det=false
  [ -n "${DEVNAME:-}" ] && [ ! -e "/sys/block/$DEVNAME" ] && det=true
  cd_history "$1" "$(jq -c --argjson dur $(( $(date +%s) - $3 )) --argjson det $det \
    '. + {dur: $dur, detached: $det} | if ((.errors // []) | length) > 0 then .reason = (.errors | join("; ")) else . end' <<<"$2" 2>/dev/null)"
}

cd_refuse() {
  log "$CD_WHAT: $LABEL $CD_FAILED: $1"
  cd_history refused "$(jq -nc --arg r "$1" '{reason: $r}')"
  cd_notify alert "Costrel: $LABEL $CD_FAILED" "$1"
  exit 1
}

cd_array_check() {
  local chk
  chk=$($COSTREL_CLI array-check)
  if [ "$(jq -r .ok <<<"$chk")" != true ]; then
    # its messages, "; "-separated (each one a catalog entry, cd_notify translates them one by one)
    cd_refuse "array check: $(jq -r '[.problems[]?.msg] | if length > 0 then join("; ") else "the array is stopped" end' <<<"$chk")$( [ "$(jq -r .restore <<<"$chk")" = true ] && echo '; a restore may be needed')"
  fi
}

cd_find() {
  local v
  v=$("$HERE/costrel-setup" list | jq -c --arg s "$SERIAL" '[.[] | select(.serial == $s)]') || cd_refuse "the attached disks could not be read"
  [ "$(jq length <<<"$v")" = 1 ] || cd_refuse "$(jq length <<<"$v") attached disks have the serial $SERIAL (expected 1)"
  DEVNAME=$(jq -r '.[0].name' <<<"$v"); BYID=$(jq -r '.[0].byid' <<<"$v")
  [ "$(jq -r '.[0].content' <<<"$v")" = active ] || cd_refuse "the disk with serial $SERIAL is not recognised as $LABEL"
  [[ "$BYID" =~ ^[A-Za-z0-9._:+-]+$ ]] && [ -e "/dev/disk/by-id/$BYID-part1" ] || cd_refuse "no partition on /dev/$DEVNAME"
  PART="/dev/disk/by-id/$BYID-part1"
  [ "$(blkid -p -s UUID -o value "$PART" 2>/dev/null)" = "$UUID" ] || cd_refuse "the file system on /dev/$DEVNAME is not the one set up for $LABEL (XFS UUID differs)"
  if findmnt -rn -S "$PART" >/dev/null 2>&1; then cd_refuse "/dev/$DEVNAME is mounted already: $(findmnt -rn -o TARGET -S "$PART" | head -1)"; fi
}

cd_mount() {
  local o=noatime
  [ "$1" = ro ] && o=ro,noatime
  MNT="$CD_MOUNT_BASE/$LABEL"
  if mountpoint -q "$MNT" 2>/dev/null; then cd_refuse "something is mounted at $MNT"; fi
  mkdir -p "$MNT" && mount -t xfs -o "$o" "$PART" "$MNT" || cd_refuse "mount failed"
  CD_MOUNTED=1
  if [ "$(jq -r .id "$MNT/.costrel/disk.json" 2>/dev/null)" != "$ID" ]; then
    umount "$MNT"; rmdir "$MNT" 2>/dev/null; CD_MOUNTED=0
    cd_refuse "the disk's marker /.costrel/disk.json does not name $LABEL [$ID]"
  fi
}

cd_present() { mountpoint -q "$MNT" 2>/dev/null && [ -e "/sys/block/$DEVNAME" ]; }

cd_active() {
  jq -nc --arg d "$ID" --arg l "$LABEL" --arg k "$CD_WHAT" --argjson p $$ --arg dev "$DEVNAME" \
    '{disk:$d, label:$l, kind:$k, pid:$p, device:$dev, started:now}' > "$CD_ACTIVE"
}

cd_unmount() {
  local rc=0
  sync
  if [ "$CD_MOUNTED" = 1 ]; then
    if umount "$MNT" 2>/dev/null || { sleep 2; umount "$MNT" 2>/dev/null; }; then rmdir "$MNT" 2>/dev/null; CD_MOUNTED=0
    else log "$CD_WHAT: $MNT could not be unmounted"; rc=1; fi
  fi
  rm -f "$CD_ACTIVE"
  return $rc
}

cd_detach() {
  [ -e "/sys/block/$DEVNAME" ] || return 0
  hdparm -y "/dev/$DEVNAME" >/dev/null 2>&1 || true
  echo 1 > "/sys/block/$DEVNAME/device/delete" 2>/dev/null || log "$CD_WHAT: /dev/$DEVNAME could not be detached"
}

cd_stop() {
  local d pid
  d=$(cd_disk_json "${1:-}"); [ -n "$d" ] || die "$CD_WHAT: unknown disk"
  [ -f "$CD_ACTIVE" ] && [ "$(jq -r .disk "$CD_ACTIVE")" = "$(jq -r .id <<<"$d")" ] || die "$CD_WHAT: nothing runs on $(jq -r .label <<<"$d")"
  pid=$(jq -r .pid "$CD_ACTIVE")
  [[ "$pid" =~ ^[0-9]+$ ]] && tr '\0' ' ' < "/proc/$pid/cmdline" 2>/dev/null | grep -E 'costrel-(run|verify|restore)' >/dev/null || die "$CD_WHAT: the job on $(jq -r .label <<<"$d") has ended already"
  kill -TERM "$pid" && log "$CD_WHAT: stop requested for the $(jq -r '.kind // "run"' "$CD_ACTIVE") of $(jq -r .label <<<"$d")"
}

cd_duration() {
  local s=$(( ${2:-$(date +%s)} - $1 )) m
  [ $s -lt 0 ] && s=0
  m=$(( (s + 30) / 60 ))
  if [ $s -lt 60 ]; then echo "$s s"
  elif [ $m -lt 60 ]; then echo "$m min"
  else echo "$(( m / 60 )) h $(( m % 60 )) min"; fi
}
