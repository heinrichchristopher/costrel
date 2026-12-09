#!/bin/bash
# dev/ct.sh - lint and tests in a throwaway rootless Podman container.
#
#   dev/ct.sh lint          shellcheck, bash -n, php -l, JS syntax, XML (test/lint.sh)
#   dev/ct.sh test          regression suite (test/run.sh)
#   dev/ct.sh all           lint + test
#   dev/ct.sh shell         interactive shell in a fresh copy of the checkout
#   dev/ct.sh run CMD...    any command in a fresh copy of the checkout
#   dev/ct.sh build         (re)build the image
#
# The checkout is mounted read-only and copied to /work inside the container, so tests may write
# anywhere (they run as root in the container: /boot, /var, /mnt are the container's own).
set -euo pipefail
REPO="$(cd "$(dirname "$0")/.." && pwd)"
IMAGE=localhost/costrel-test
CF="$REPO/dev/test-image/Containerfile"
HASH=$(sha256sum "$CF" | cut -c1-12)

build() {
  podman build -q -t "$IMAGE:latest" --label "costrel.cf=$HASH" -f "$CF" "$REPO/dev/test-image" >/dev/null
  echo "image $IMAGE built ($HASH)"
}
ensure() {
  local have
  have=$(podman image inspect "$IMAGE:latest" --format '{{index .Labels "costrel.cf"}}' 2>/dev/null || true)
  [ "$have" = "$HASH" ] || build
}
run() {
  ensure
  local tty=(); [ -t 0 ] && [ -t 1 ] && tty=(-it)
  podman run --rm "${tty[@]}" --security-opt label=disable --tmpfs /tmp:exec \
    -v "$REPO":/src:ro "$IMAGE:latest" bash -c 'cp -a /src/. /work/ && cd /work && exec "$@"' bash "$@"
}
case "${1:-all}" in
  build) build ;;
  lint)  run bash test/lint.sh ;;
  test)  run bash test/run.sh ;;
  all)   run bash -c 'bash test/lint.sh && bash test/run.sh' ;;
  shell) run bash ;;
  run)   shift; run "$@" ;;
  *) sed -n '2,13p' "$0"; exit 2 ;;
esac
