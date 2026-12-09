#!/bin/bash
# costrel - shared shell library, sourced by every costrel-* script.
# Bash orchestrates; every decision is PHP's, reached through cli.php ($COSTREL_CLI).
#
# Never `... | grep -q` to decide something: under `set -o pipefail` grep -q exits at the first
# match, the writer gets SIGPIPE and the pipeline reports failure although grep matched (Shive bug
# log 2026-09-24). Use `grep ... >/dev/null`.

# cron's PATH lacks /usr/sbin and /sbin; appended, the caller's PATH stays first
export PATH="$PATH:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"

# shellcheck disable=SC2034  # read by the scripts that source this file
COSTREL_PLG="/boot/config/plugins/costrel"
COSTREL_EMHTTP="/usr/local/emhttp/plugins/costrel"
COSTREL_VAR="/var/local/costrel"
COSTREL_LOG="/var/log/costrel"
# shellcheck disable=SC2034
COSTREL_CLI="php ${COSTREL_EMHTTP}/include/cli.php"

costrel_dirs() { mkdir -p "$COSTREL_VAR/locks" "$COSTREL_VAR/tmp" "$COSTREL_VAR/run" "$COSTREL_LOG"; }

# One plan at a time (fd 4 on locks/plan): costrel-plan rewrites the plan in RAM. A restore holds the
# lock from its own plan until it has read it: plan_lock, COSTREL_PLAN_HELD=1 costrel-plan, read,
# plan_unlock (before anything that outlives the step: a child keeps the lock while it holds fd 4)
plan_lock()   { exec 4>"$COSTREL_VAR/locks/plan" && flock 4; }
plan_unlock() { exec 4>&-; }

# log <message>: stderr, the run's log file (LOG_FILE) and syslog. English; translated on the way out.
# The log files live in RAM (/var/log): one beyond COSTREL_LOG_MAX bytes is copied to <log>.1 and
# emptied (checked at the first line of a process and every 200th; copy + truncate, not mv: the
# watcher's daemon keeps its log open with O_APPEND and goes on at the new end).
COSTREL_LOG_MAX=${COSTREL_LOG_MAX:-1048576}
LOG_LINES=0
log_rotate() {   # <file>
  local size
  size=$(stat -c %s "$1" 2>/dev/null) || return 0
  [ "$size" -gt "$COSTREL_LOG_MAX" ] || return 0
  cp -f -- "$1" "$1.1" 2>/dev/null && : > "$1"
}
log() {
  local msg; msg="$(date '+%Y-%m-%d %H:%M:%S') [$$] $*"
  echo "$msg" >&2
  if [ -n "${LOG_FILE:-}" ]; then
    [ $((LOG_LINES % 200)) = 0 ] && log_rotate "$LOG_FILE"
    LOG_LINES=$((LOG_LINES + 1))
    echo "$msg" >> "$LOG_FILE"
  fi
  logger -t costrel -- "$*" 2>/dev/null || true
}
die() {
  log "FATAL: $*"
  # test/run.sh only: the GUI shows a script's last line (api.php costrel_script), translated
  [ -z "${COSTREL_TEST_CORPUS:-}" ] || printf 'FATAL: %s\n' "$*" >> "$COSTREL_TEST_CORPUS"
  exit 1
}
