#!/bin/bash
# Build the Slackware-style package and set version + MD5 in costrel.plg.
#   ./build.sh [version]     (default: today, YYYY.MM.DD; same-day re-releases: YYYY.MM.DDa, b, c, ...;
#                             test builds: YYYY.MM.DDbeta, beta2, ...). No '-': Slackware's pkgtools split
#                             name-version-arch-build at the dashes.
#
# Needs GNU/Linux tools (md5sum, GNU sed, xmllint, python3); README.md ("Releasing") shows the
# pinned container, and the test container has them too (dev/ct.sh run ./build.sh). Releases are
# built by .github/workflows/release.yml, which attaches exactly the file built here, so the MD5 in
# costrel.plg belongs to the published file by construction.
set -euo pipefail
for tool in python3 md5sum xmllint; do
  command -v "$tool" >/dev/null 2>&1 || { echo "build.sh needs '$tool' - run it in the container (see README.md, Releasing)"; exit 1; }
done
VER="${1:-$(date +%Y.%m.%d)}"
[[ "$VER" =~ ^[0-9]{4}\.[0-9]{2}\.[0-9]{2}([a-z]+[0-9]*)?$ ]] || { echo "build.sh: version '$VER' is not YYYY.MM.DD[letters[digits]]"; exit 1; }
PKG="costrel-${VER}-noarch-1.txz"
rm -rf build && mkdir -p build/pkg && cp -a src/. build/pkg/
# This packs the working directory, not git: never ship OS metadata a checkout may hold.
find build/pkg \( -name '.DS_Store' -o -name '._*' \) -delete
mkdir -p build/pkg/install
cat > build/pkg/install/slack-desc <<'D'
costrel: costrel (cold backup of Unraid array shares to external XFS disks)
costrel:
costrel: Knows which file of a share lies on which array disk and which cold disk,
costrel: what was never backed up, and guides the restore of a failed data disk.
D
chmod 0755 build/pkg/usr/local/emhttp/plugins/costrel/scripts/costrel-*
[ ! -d build/pkg/usr/local/emhttp/plugins/costrel/event ] || chmod 0755 build/pkg/usr/local/emhttp/plugins/costrel/event/*
# Deterministic package: entries are added in sorted order with mtime/uid/gid/uname/gname zeroed and
# the xz stream is produced with fixed parameters. The tar is built with Python's tarfile module
# instead of the platform's tar binary (bsdtar on macOS does not know GNU tar's --sort). Identical
# sources give identical bytes with the same interpreter/liblzma, i.e. inside the pinned container.
# Different liblzma builds can still produce different bytes, which is why the release process
# never rebuilds the package on another machine (see docs/ARCHITECTURE.md).
python3 - "$PKG" <<'PYEOF'
import tarfile, os, sys, lzma, io
pkg = sys.argv[1]
# tarfile.open(mode="w:xz") leaves the compression preset/check to lzma's own defaults, which are
# NOT guaranteed identical across Python/liblzma builds (macOS's bundled liblzma vs. Ubuntu's) even
# for byte-identical input - the exact failure mode this reproducibility fix was supposed to close.
# Pin every parameter explicitly so the compressed output depends only on the input bytes.
filters = [{"id": lzma.FILTER_LZMA2, "preset": 6}]
buf = io.BytesIO()
with tarfile.open(fileobj=buf, mode="w") as tf:
    for root, dirs, files in os.walk("build/pkg"):
        dirs.sort()
        for name in sorted(files):
            path = os.path.join(root, name)
            arcname = "." + path[len("build/pkg"):]
            info = tf.gettarinfo(path, arcname=arcname)
            info.mtime = 0; info.uid = 0; info.gid = 0; info.uname = ""; info.gname = ""
            with open(path, "rb") as f:
                tf.addfile(info, f)
with open(f"build/{pkg}", "wb") as out:
    out.write(lzma.compress(buf.getvalue(), format=lzma.FORMAT_XZ, check=lzma.CHECK_CRC32, filters=filters))
PYEOF
MD5=$(md5sum "build/$PKG" | cut -d' ' -f1)
sed -i -e "s/<!ENTITY version   \"[^\"]*\">/<!ENTITY version   \"$VER\">/" \
       -e "s/<!ENTITY pkgMD5    \"[^\"]*\">/<!ENTITY pkgMD5    \"$MD5\">/" costrel.plg
xmllint --noout costrel.plg || { echo "costrel.plg is not well-formed XML"; exit 1; }
# Local variant: reads the package from the flash drive instead of a GitHub release.
# It MUST be named costrel.plg: update_cron derives the directories it scans from the symlink
# names in /var/log/plugins, so a "costrel-local.plg" would make it look in
# /boot/config/plugins/costrel-local/ and never find our costrel.cron.
mkdir -p build/local
sed "s#<URL>.*</URL>#<URL>file:///boot/config/plugins/costrel/$PKG</URL>#" costrel.plg > "build/local/costrel.plg"
echo "built build/$PKG  md5=$MD5  (costrel.plg updated, XML validated)"
echo "Local test install on the Unraid box:"
echo "  mkdir -p /boot/config/plugins/costrel && cp build/$PKG /boot/config/plugins/costrel/"
echo "  cp build/local/costrel.plg /boot/config/plugins/"
echo "  plugin install /boot/config/plugins/costrel.plg"
