#!/bin/bash
# test/lint.sh - static checks (run in the test container: dev/ct.sh lint).
set -uo pipefail
cd "$(dirname "$0")/.." || exit 1
rc=0
fail() { echo "LINT FAIL: $*"; rc=1; }
mapfile -t SH < <( { ls build.sh .github/*.sh preflight/*.sh dev/*.sh dev/vm/*.sh dev/vm/guest/*.sh dev/vm/guest/array-sim test/*.sh test/fakes/* 2>/dev/null
                     find src -type f \( -path '*/scripts/*' -o -path '*/event/*' \) 2>/dev/null; } | sort -u | while IFS= read -r f; do
           head -1 "$f" | grep -E '^#!.*perl' >/dev/null || echo "$f"; done)
# Perl (costrel-inotify): compile with warnings
while IFS= read -r f; do o=$(perl -c -w "$f" 2>&1); [ "$o" = "$f syntax OK" ] || { echo "$o"; fail "perl -c $f"; }; done \
  < <(find src -type f -path '*/scripts/*' -exec sh -c 'head -1 "$1" | grep -E "^#!.*perl" >/dev/null' _ {} \; -print)
for f in "${SH[@]}"; do bash -n "$f" || fail "bash -n $f"; done
shellcheck -S warning -x "${SH[@]}" || fail shellcheck
while IFS= read -r -d '' f; do php -l "$f" >/dev/null || fail "php -l $f"; done \
  < <(find src \( -name '*.php' -o -name '*.page' \) -print0 2>/dev/null)
while IFS= read -r -d '' f; do node -e "new Function(require('fs').readFileSync('$f','utf8'))" || fail "js $f"; done \
  < <(find src -name '*.js' -print0 2>/dev/null)
[ -f costrel.plg ] && { xmllint --noout costrel.plg || fail costrel.plg; }
# under pipefail "... | grep -q" can fail by SIGPIPE although it matched (Shive bug log 2026-09-24)
BAN=(); for f in "${SH[@]}"; do [ "$f" = test/lint.sh ] || BAN+=("$f"); done
hits=$(grep -nE '\|[[:space:]]*grep[[:space:]]+-[a-zA-Z]*q' "${BAN[@]}" | grep -vE '^[^:]+:[0-9]+:[[:space:]]*#' || true)
if [ -n "$hits" ]; then echo "$hits"; fail "'| grep -q' is banned (pipefail + SIGPIPE)"; fi
[ $rc = 0 ] && echo "lint: ok (${#SH[@]} shell files)"
exit $rc
