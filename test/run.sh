#!/bin/bash
# Costrel regression suite. Run in the test container: dev/ct.sh test
# Every check prints PASS/FAIL; the exit status is non-zero if anything failed.
# German typographic quotes in file names are test data:
# shellcheck disable=SC1111
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"; REPO="$(dirname "$HERE")"
FX="$HERE/fixtures"
PASS=0; FAIL=0
ok()   { PASS=$((PASS+1)); echo "  PASS  $1"; }
bad()  { FAIL=$((FAIL+1)); echo "  FAIL  $1"; }
check(){ if eval "$2" >/dev/null 2>&1; then ok "$1"; else bad "$1"; fi; }
sec()  { echo; echo "== $1"; }

sec "preflight: ini helpers"
# shellcheck source=../preflight/costrel-preflight.sh
COSTREL_PF_LIBONLY=1 source "$REPO/preflight/costrel-preflight.sh"
check "flat ini value"                    "[ \"\$(ini_get $FX/unraid/var.ini mdState)\" = STARTED ]"
check "missing key is empty"              "[ -z \"\$(ini_get $FX/unraid/var.ini nope)\" ]"
check "sectioned value (quoted section)"  "[ \"\$(ini_get $FX/unraid/disks.ini status disk3)\" = DISK_NP_MISSING ]"
check "missing file is empty, rc 0"       "[ -z \"\$(ini_get /nonexistent x)\" ]"
check "CRLF share cfg (flash, Windows)"   "[ \"\$(ini_get $FX/unraid/share-crlf.cfg shareSplitLevel)\" = 2 ]"
# shellcheck disable=SC2034  # used inside check strings
DT=$(disks_tsv "$FX/unraid/disks.ini")
check "disks_tsv: one line per section"   "[ \$(wc -l <<<\"\$DT\") = 5 ]"
check "disks_tsv: device + spundown"      "awk -F'\t' '\$1==\"disk2\" && \$3==\"sdc\" && \$9==\"1\"' <<<\"\$DT\" | grep -c . | grep -x 1"
check "disks_tsv: empty value printed as -" "awk -F'\t' '\$1==\"disk3\" && \$3==\"-\" && \$5==\"DISK_NP_MISSING\"' <<<\"\$DT\" | grep -c . | grep -x 1"
check "disks_tsv: Data disk not OK found" "[ \"\$(awk -F'\t' '\$6==\"Data\" && \$5!=\"DISK_OK\" {print \$1}' <<<\"\$DT\")\" = disk3 ]"

sec "fixtures: disk replacement without parity (Unraid 7.4.1, emhttpd with trial)"
U="$FX/unraid-7.4.1"
st() { ini_get "$U/$1/var.ini" mdState; }
v() { ini_get "$U/$1/var.ini" "$2"; }
d3() { ini_get "$U/$1/disks.ini" "$2" disk3; }
check "normal: STARTED, invalid=disabled=2"        "[ \"\$(st 1-normal)\" = STARTED ] && [ \"\$(v 1-normal mdNumInvalid)\" = 2 ] && [ \"\$(v 1-normal mdNumDisabled)\" = 2 ]"
check "missing: TOO_MANY_MISSING, DISK_NP_MISSING" "[ \"\$(st 2-disk3-missing)\" = ERROR:TOO_MANY_MISSING_DISKS ] && [ \"\$(d3 2-disk3-missing status)\" = DISK_NP_MISSING ] && [ \"\$(d3 2-disk3-missing idSb)\" = \"\$(d3 1-normal id)\" ]"
check "wrong: DISK_WRONG, id differs from idSb"    "[ \"\$(d3 3-disk3-wrong status)\" = DISK_WRONG ] && [ \"\$(d3 3-disk3-wrong id)\" != \"\$(d3 3-disk3-wrong idSb)\" ]"
check "New Config: NEW_ARRAY, all DISK_NEW"        "[ \"\$(st 4-newconfig-stopped)\" = NEW_ARRAY ] && [ \"\$(d3 4-newconfig-stopped status)\" = DISK_NEW ] && [ \"\$(ini_get $U/4-newconfig-stopped/disks.ini status disk1)\" = DISK_NEW ]"
check "started: disk3 unmountable, share served"   "[ \"\$(st 5-newconfig-unmountable)\" = STARTED ] && [ \"\$(d3 5-newconfig-unmountable status)\" = DISK_OK ] && [ \"\$(v 5-newconfig-unmountable fsNumUnmountable)\" = 1 ] && [ \"\$(v 5-newconfig-unmountable shareCount)\" = 1 ]"
check "formatted: all normal, id changed"          "[ \"\$(v 6-newconfig-formatted fsNumUnmountable)\" = 0 ] && [ \"\$(d3 6-newconfig-formatted fsStatus)\" = Mounted ] && [ \"\$(d3 6-newconfig-formatted id)\" != \"\$(d3 1-normal id)\" ]"

sec "preflight: command line"
check "--help exits 0"                    "bash $REPO/preflight/costrel-preflight.sh --help"
check "unknown option exits 2"            "bash $REPO/preflight/costrel-preflight.sh --bogus; [ \$? = 2 ]"
check "share name validated"              "bash $REPO/preflight/costrel-preflight.sh --share 'a;b'; [ \$? = 2 ]"

sec "plugin: install into the container"
cp -a "$REPO/src/." /
export PATH="$HERE/fakes:$PATH"
P=/usr/local/emhttp/plugins/costrel
CLI="php $P/include/cli.php"
# every message for a person (notifications, a script's last line, history reasons, API replies),
# collected for the last section: each must have German
export COSTREL_TEST_CORPUS=/tmp/costrel-msg-corpus.log; : > "$COSTREL_TEST_CORPUS"
# Unraid's notify: records its arguments (one notification per line, arguments tab-separated)
mkdir -p /usr/local/emhttp/webGui/scripts; : > /tmp/notify.log
cat > /usr/local/emhttp/webGui/scripts/notify <<'EOF'
#!/bin/bash
for a in "$@"; do printf '%s\t' "$a"; done >> /tmp/notify.log; echo >> /tmp/notify.log
EOF
chmod +x /usr/local/emhttp/webGui/scripts/notify
j() { php "$HERE/t.php" "$1"; }   # PHP expression -> JSON
check "cli answers"                       "$CLI cfg | jq -e '.INVENTORY_MAX_AGE_H == \"24\"'"
check "unknown command exits 2"           "$CLI bogus; [ \$? = 2 ]"
check "missing file argument: usage, not a crash" "$CLI cold-record abc; [ \$? = 2 ] && $CLI plan --present media ''; [ \$? != 255 ]"
check "an internal error is reported, exit 1" "php -d disable_functions=json_encode $P/include/cli.php cfg 2>&1 | grep '^internal error: '; [ \${PIPESTATUS[0]} = 1 ]"
check "every script is executable (git keeps the mode)" "[ -z \"\$(find $REPO/src/usr/local/emhttp/plugins/costrel/scripts -maxdepth 1 -type f ! -perm -u+x)\" ]"

sec "base: ini parser, TSV escaping"
check "CRLF share cfg"                    "[ \"\$(j 'costrel_ini_read(\"$FX/unraid/share-crlf.cfg\")[\"shareSplitLevel\"]')\" = '\"2\"' ]"
check "quoted sections, empty values"     "j 'costrel_ini_read(\"$FX/unraid/disks.ini\", true)[\"disk3\"]' | jq -e '.device == \"\" and .status == \"DISK_NP_MISSING\"'"
check "TSV escape round trip"             "j 'costrel_tsv_unesc(costrel_tsv_esc(\"a\\\\tb\tc\nd\re\\\\\\\\\"))===\"a\\\\tb\tc\nd\re\\\\\\\\\"' | grep -x true"
check "escaped line has no tab/newline"   "j 'costrel_tsv_esc(\"x\ty\nz\")' | grep -x '\"x\\\\\\\\ty\\\\\\\\nz\"'"

sec "array: state and check against the fixtures"
K='["disk1"=>["id"=>"QEMU_HARDDISK_STAVEDISK1","files"=>9],"disk2"=>["id"=>"QEMU_HARDDISK_STAVEDISK2","files"=>9],"disk3"=>["id"=>"QEMU_HARDDISK_STAVEDISK3","files"=>9],"disk4"=>["id"=>"QEMU_HARDDISK_STAVEDISK4","files"=>9]]'
ac() { j "costrel_array_check(costrel_array_read(\"$U/$1\"), ${2:-$K}${3:+, $3})"; }
check "read: 4 data slots, parity/pools left out" "j 'array_keys(costrel_array_read(\"$U/1-normal\")[\"disks\"])' | jq -e '. == [\"disk1\",\"disk2\",\"disk3\",\"disk4\"]'"
check "read: sizes in bytes"              "j 'costrel_array_read(\"$U/1-normal\")[\"disks\"][\"disk1\"][\"fs_size\"]' | grep -x 10670256128"
check "stopped: no run, no restore"       "ac 0-stopped | jq -e '.ok == false and .stage == \"stopped\" and .restore == false'"
check "normal: ok"                        "ac 1-normal | jq -e '.ok and .stage == \"ok\" and .problems == []'"
check "missing: disk_missing disk3, restore" "ac 2-disk3-missing | jq -e '(.ok|not) and .stage == \"disk_missing\" and .slots == [\"disk3\"] and .restore'"
check "wrong: disk_wrong disk3, restore"  "ac 3-disk3-wrong | jq -e '.stage == \"disk_wrong\" and .slots == [\"disk3\"] and .restore'"
check "New Config: names the replaced slot" "ac 4-newconfig-stopped | jq -e '.stage == \"new_config\" and .slots == [\"disk3\"] and .restore'"
check "New Config without inventory: no slot" "ac 4-newconfig-stopped '[]' | jq -e '.stage == \"new_config\" and .slots == [] and (.restore|not) and (.ok|not)'"
check "started, new disk unformatted"     "ac 5-newconfig-unmountable | jq -e '.stage == \"replaced_unformatted\" and .slots == [\"disk3\"] and .restore'"
check "unmountable without inventory: no restore" "ac 5-newconfig-unmountable '[]' | jq -e '.stage == \"unmountable\" and (.restore|not) and (.ok|not)'"
check "formatted: replaced disk3 (share served!)" "ac 6-newconfig-formatted | jq -e '(.ok|not) and .stage == \"replaced\" and .slots == [\"disk3\"] and .restore'"
K6=$(sed 's/STAVEDISK3"/STAVEDISK3R1"/' <<<"$K")
check "empty disk where the inventory has files" "ac 6-newconfig-formatted '$K6' | jq -e '.stage == \"disk_empty\" and .slots == [\"disk3\"] and .restore'"
K5=$(sed 's/]]$/],"disk5"=>["id"=>"X","files"=>1]]/' <<<"$K")
check "slot gone from the array"          "ac 1-normal '$K5' | jq -e '.stage == \"slot_gone\" and .slots == [\"disk5\"] and .restore'"
check "retired slot is not missed"        "ac 1-normal '$K5' '[\"disk5\"]' | jq -e '.ok'"
K3=$(sed 's/,"disk4"=>[^]]*]//' <<<"$K")
check "new slot: ok with a note"          "ac 1-normal '$K3' | jq -e '.ok and .notes == [\"disk4 is new in the array\"]'"
check "no state files: unreadable"        "j 'costrel_array_check(costrel_array_read(\"/nonexistent\"))' | jq -e '.stage == \"unreadable\" and (.ok|not)'"

sec "inventory: units, retention"
check "unit at depth 2"                   "j 'costrel_unit_of(\"Filme/Alien/Alien (1979)/a.mkv\", 2)' | grep -x '\"Filme/Alien\"'"
check "loose file in a level-1 folder"    "j 'costrel_unit_of(\"Filme/x.txt\", 2)' | grep -x '\"Filme/\"'"
check "loose file in the share root"      "j 'costrel_unit_of(\"x.txt\", 2)' | grep -x '\"/\"'"
check "depth 1"                           "j 'costrel_unit_of(\"Filme/Alien/a.mkv\", 1)' | grep -x '\"Filme\"'"
check "natural, case-insensitive order"   "j '(function(){\$a=[\"b10\",\"B2\",\"a\",\"2012\"]; usort(\$a,\"costrel_unit_cmp\"); return \$a;})()' | jq -e '. == [\"2012\",\"a\",\"B2\",\"b10\"]'"
# hourly generations over 40 days: 7 days + 4 weeks (newest always kept)
check "GFS: 7 daily + 4 weekly"           "j 'count(costrel_gfs_keep(array_combine(array_map(fn(\$i)=>\"g\$i\", range(0,959)), array_map(fn(\$i)=>1764547200-\$i*3600, range(0,959))), 7, 4))' | grep -xE '9|10|11'"
check "GFS: newest kept with 0/0"         "j 'costrel_gfs_keep([\"a\"=>5,\"b\"=>9], 0, 0)' | jq -e '. == [\"b\"]'"

sec "inventory: sources"
mkdir -p /var/local/emhttp /boot/config/shares
cp "$U/1-normal/"*.ini /var/local/emhttp/
cp "$FX/unraid/share-crlf.cfg" /boot/config/shares/media.cfg
SRC=$($CLI source-add media 2>/dev/null)
check "source-add takes the split level"  "[[ '$SRC' =~ ^[0-9a-f]{6}$ ]] && $CLI source-list | jq -e '.[\"$SRC\"].depth == 2 and .[\"$SRC\"].share == \"media\"'"
check "same share twice refused"          "! $CLI source-add media"
check "own share refused"                 "mkdir -p /mnt/user/costrel; ! $CLI source-add costrel 1"
check "share name with slash refused"     "! $CLI source-add 'a/b' 1"
check "missing share refused"             "! $CLI source-add nosuchshare 1"
check "id recorded in used_ids"           "grep -x '$SRC' /boot/config/plugins/costrel/used_ids"
check "no id of digits only (PHP makes it an int key)" "j 'array_filter(array_map(fn(\$i) => costrel_new_id(), range(1, 400)), \"ctype_digit\")' | jq -e '. == []'"

sec "inventory: scan, generations, copies"
mkf() { mkdir -p "$(dirname "$1")"; head -c "$2" /dev/zero > "$1"; }
for n in 1 2 3 4; do mkdir -p "/mnt/disk$n/media"; done
mkf "/mnt/disk1/media/Filme/Alien Filmreihe/Alien (1979)/Alien (1979).mkv" 3000
mkf "/mnt/disk1/media/Filme/Alien Filmreihe/Alien³ (1992)/Alien³ (1992).mkv" 2000
mkf "/mnt/disk1/media/Filme/[REC] Filmreihe/[REC] (2007)/[REC] (2007).mkv" 1000
mkf "/mnt/disk2/media/Filme/„Das Boot“ (1981)/„Das Boot“ (1981).mkv" 4000
mkf "/mnt/disk2/media/Filme/-Dash am Anfang (2019)/-Dash.mkv" 10
mkf "/mnt/disk2/media/Filme/\$9.99 (2008)/\$9.99 (2008).mkv" 10
mkf "/mnt/disk2/media/Filme/Ocean's Filmreihe/Ocean's Eleven (2001)/Ocean's Eleven (2001).mkv" 10
mkf "/mnt/disk2/media/Filme/Liesmich – lose Datei.txt" 5
mkf "/mnt/disk3/media/Serien/Dark/Season 1/Dark - S01E01.mkv" 5000
mkf "/mnt/disk4/media/Serien/Dark/Season 4/Dark - S04E01.mkv" 5000
mkf "/mnt/disk4/media/Serien/Wall·E/a"$'\t'"b"$'\n'"c.mkv" 7
mkf "/mnt/disk4/media/root-file.txt" 1
mkf "/mnt/disk4/other/not-a-source.mkv" 1
export FAKE_EMCMD_OFF=1   # the share costrel cannot be created until the share checks below
check "first scan of every running disk"  "$P/scripts/costrel-inventory --all"
FL=/boot/config/plugins/costrel/inventory/array
check "one generation on the flash"       "[ \$(ls $FL | wc -l) = 1 ]"
check "latest: 4 slots with their disk ids" "$CLI inventory-latest | jq -e '(.slots|keys) == [\"disk1\",\"disk2\",\"disk3\",\"disk4\"] and .slots.disk3.id == \"QEMU_HARDDISK_STAVEDISK3\" and .slots.disk1.files == 3 and .slots.disk4.files == 3'"
check "only source shares are listed"     "! zcat $FL/* | grep not-a-source"
check "units with hostile names"          "$CLI inventory-units media | jq -e '.media | has(\"Filme/[REC] Filmreihe\") and has(\"Filme/„Das Boot“ (1981)\") and has(\"Filme/-Dash am Anfang (2019)\") and has(\"Filme/\$9.99 (2008)\") and has(\"Filme/Ocean'\"'\"'s Filmreihe\")'"
check "loose files: own units"            "$CLI inventory-units | jq -e '.media[\"Filme/\"].files == 1 and .media[\"/\"].files == 1'"
check "unit on two disks is visible"      "$CLI inventory-units | jq -e '.media[\"Serien/Dark\"].slots == {\"disk3\":1,\"disk4\":1}'"
check "unit slots for the order of a run: one disk, two disks" "j 'costrel_inv_unit_slots(\"media\", 2)' | jq -e '.[\"Serien/Dark\"] == [\"disk3\",\"disk4\"] and .[\"Filme/Alien Filmreihe\"] == [\"disk1\"] and .[\"Filme/\"] == [\"disk2\"]'"
check "order by slot: disk by disk (natural order), then several disks, then unknown; by name inside" "j 'costrel_order_by_slot(array_map(fn(\$u) => [\"unit\" => \$u], [\"Filme/a\", \"Filme/b\", \"Filme/c\", \"Serien/Dark\", \"X\", \"2012\"]), [\"Serien/Dark\" => [\"disk3\",\"disk4\"], \"Filme/b\" => [\"disk10\"], \"Filme/c\" => [\"disk2\"], \"Filme/a\" => [\"disk2\"], \"2012\" => [\"disk10\"]])' | jq -e '[.[0][].unit] == [\"Filme/a\",\"Filme/c\",\"2012\",\"Filme/b\",\"Serien/Dark\",\"X\"] and .[1] == [{\"slot\":\"disk2\",\"units\":2},{\"slot\":\"disk10\",\"units\":2},{\"slot\":\"+\",\"units\":1},{\"slot\":\"\",\"units\":1}]'"
check "  without slots: name order, one group" "j 'costrel_order_by_slot([[\"unit\" => \"b\"], [\"unit\" => \"a\"]], [])' | jq -e '[.[0][].unit] == [\"a\",\"b\"] and .[1] == [{\"slot\":\"\",\"units\":2}]'"
check "tab and newline in a name survive" "j 'in_array([\"media\",\"Serien/Wall·E/a\tb\nc.mkv\",7], array_map(fn(\$r)=>array_slice(\$r,0,3), costrel_inv_latest()[0][\"rows\"][\"disk4\"]), true)' | grep -x true"
check "sizes: apparent and used"          "$CLI inventory-units | jq -e '.media[\"Filme/Alien Filmreihe\"].size == 5000 and .media[\"Filme/Alien Filmreihe\"].used >= 0'"
G1=$(ls $FL)
check "unchanged rescan writes nothing"   "$P/scripts/costrel-inventory --all && [ \"\$(ls $FL)\" = '$G1' ]"
# the button (--report): an unchanged array keeps its generation, so "inventory 4 days ago" stayed
# after every press and it seemed to do nothing; the WebUI shows when it was read and the result
R=/var/local/costrel/inventory-last.json; sleep 1
check "the button's inventory reports what it read (--report): every disk, unchanged" "rm -f $R; $P/scripts/costrel-inventory --all --report && jq -e '.finished > 0 and .rc == 0 and .read == [\"disk1\",\"disk2\",\"disk3\",\"disk4\"] and .changed == [] and .failed == [] and (.refused | not)' $R"
check "  status: not running; read = the oldest disk's scan, newer than the unchanged generation" "j 'costrel_status()[\"inventory\"]' | jq -e '(.last.running | not) and .last.read == [\"disk1\",\"disk2\",\"disk3\",\"disk4\"] and .scanned == ([.scans[]] | min) and .scanned > .created'"
check "  without --report (cron, a job): no report" "rm -f $R; $P/scripts/costrel-inventory --all; [ ! -e $R ]"
check "  a report whose process lives and has not finished: running" "( exec -a costrel-inventory sleep 3 ) & sp=\$!; sleep 0.2; printf '{\"pid\":%d,\"started\":1,\"finished\":0}' \$sp > $R; j 'costrel_status()[\"inventory\"][\"last\"]' | jq -e '.running'; r=\$?; kill \$sp; wait \$sp 2>/dev/null; [ \$r = 0 ]"
check "  its process gone without a result: not running, finished 0" "printf '{\"pid\":999999,\"started\":1,\"finished\":0}' > $R; j 'costrel_status()[\"inventory\"][\"last\"]' | jq -e '(.running | not) and .finished == 0'"
rm -f $R
check "nothing due right after a scan"    "[ -z \"\$($CLI inventory-plan)\" ]"
check "--all lists every running disk"    "[ \"\$($CLI inventory-plan --all | cut -f1 | tr '\n' ' ')\" = 'disk1 disk2 disk3 disk4 ' ]"
sed -i '/^\["disk2"\]/,/^\[/ s/^spundown="0"/spundown="1"/' /var/local/emhttp/disks.ini
check "a sleeping disk is not scanned"    "[ \"\$($CLI inventory-plan --all | cut -f1 | tr '\n' ' ')\" = 'disk1 disk3 disk4 ' ]"
check "--force includes it"               "$CLI inventory-plan --force | cut -f1 | grep -x disk2"
check "only the named slot"               "[ \"\$($CLI inventory-plan --all disk3 | cut -f1)\" = disk3 ]"
mkf "/mnt/disk1/media/Filme/Inception (2010)/Inception (2010).mkv" 100; sleep 1
check "change: new generation"            "$P/scripts/costrel-inventory --all --report disk1 && [ \$(ls $FL | wc -l) = 2 ]"
check "  the report names the changed disk" "jq -e '.read == [\"disk1\"] and .changed == [\"disk1\"]' $R"
check "new generation keeps the other slots" "$CLI inventory-latest | jq -e '.slots.disk1.files == 4 and .slots.disk4.files == 3'"
for i in 1 2; do mkf "/mnt/disk1/media/Filme/Neu $i/x.mkv" 1; sleep 1; $P/scripts/costrel-inventory --all disk1 >/dev/null 2>&1; done
check "flash keeps the newest 3"          "[ \$(ls $FL | wc -l) = 3 ]"
check "no copies without the share costrel" "[ ! -e /mnt/disk1/costrel ]"
unset FAKE_EMCMD_OFF
check "share: created through emhttpd"    "$P/scripts/costrel-share && grep -E '^cmdEditShare=Add%20Share&shareName=costrel&' /tmp/emcmd.log"
check "share: SMB and NFS export off"     "grep -x 'shareExport=\"-\"' /boot/config/shares/costrel.cfg && grep -x 'shareExportNFS=\"-\"' /boot/config/shares/costrel.cfg && [ \$($CLI share-status) = ok ]"
check "share: nothing to do when ok"      ": > /tmp/emcmd.log; $P/scripts/costrel-share && [ ! -s /tmp/emcmd.log ]"
check "copies on the running disks"       "$CLI inventory-copies | jq -e '.written == [\"disk1\",\"disk3\",\"disk4\"]'"
check "disk copy named by slot, same bytes" "cmp /mnt/disk3/costrel/inventory/\$(ls $FL | sort | tail -1 | sed 's/\.tsv\.gz/-disk3.tsv.gz/') $FL/\$(ls $FL | sort | tail -1)"
check "sleeping disk gets no copy"        "[ ! -e /mnt/disk2/costrel ]"
check "copies are not rewritten"          "$CLI inventory-copies | jq -e '.written == []'"
sed -i '/^\["disk2"\]/,/^\[/ s/^spundown="1"/spundown="0"/' /var/local/emhttp/disks.ini
check "woken disk catches up"             "$CLI inventory-copies | jq -e '.written == [\"disk2\"]'"
NEWEST=$(ls $FL | sort | tail -1)
gzip -c /dev/null > /tmp/broken.gz; cp /tmp/broken.gz "$FL/array-29991231T000000Z.tsv.gz"
check "share exported again: no copies"   "sed -i 's/^shareExport=.*/shareExport=\"e\"/' /boot/config/shares/costrel.cfg && $CLI inventory-copies; [ \$? = 1 ]"
check "inventory turns the export off"    "$P/scripts/costrel-inventory && [ \$($CLI share-status) = ok ]"
check "a broken newest file is skipped"   "$CLI inventory-latest | jq -e '.source == \"$FL/$NEWEST\"'"
rm -f "$FL/array-29991231T000000Z.tsv.gz"
# the last source is gone: costrel-share --remove empties the share and deletes it like the WebUI
MJ=/boot/config/plugins/costrel/disks.json; cp $MJ /tmp/disks.json.keep
check "share --remove: nothing while a source exists" ": > /tmp/emcmd.log; $P/scripts/costrel-share --remove && [ -d /mnt/disk1/costrel/inventory ] && [ ! -s /tmp/emcmd.log ]"
jq '.sources = {}' /tmp/disks.json.keep > $MJ
mkdir -p /mnt/disk3/costrel/mine; echo x > /mnt/disk3/costrel/mine/f
check "share --remove: foreign files keep the share, the inventory copies go" "! $P/scripts/costrel-share --remove && [ -z \"\$(ls -A /mnt/disk1/costrel)\" ] && [ ! -e /mnt/disk3/costrel/inventory ] && [ -f /mnt/disk3/costrel/mine/f ] && [ \$($CLI share-status) = ok ] && [ ! -s /tmp/emcmd.log ]"
rm -rf /mnt/disk3/costrel/mine
check "share --remove: emptied, then deleted through emhttpd; the flash keeps the inventory" "$P/scripts/costrel-share --remove && grep -x 'cmdEditShare=Delete&shareName=costrel&shareNameOrig=costrel&confirmDelete=on' /tmp/emcmd.log && [ \$($CLI share-status) = missing ] && [ -z \"\$($CLI share-dirs)\" ] && [ ! -e /mnt/disk3/costrel ] && [ -n \"\$(ls $FL)\" ]"
check "share --remove: nothing left to do" ": > /tmp/emcmd.log; $P/scripts/costrel-share --remove && [ ! -s /tmp/emcmd.log ]"
check "share --remove: settings without a folder (emhttpd: does not exist) are removed by Costrel" "printf 'shareExport=\"-\"\n' > /boot/config/shares/costrel.cfg && $P/scripts/costrel-share --remove && [ \$($CLI share-status) = missing ] && [ ! -s /tmp/emcmd.log ]"
check "share-forget: not while a folder exists" "mkdir /mnt/disk2/costrel && printf 'x=1\n' > /boot/config/shares/costrel.cfg && ! $CLI share-forget && [ -f /boot/config/shares/costrel.cfg ] && rmdir /mnt/disk2/costrel && rm /boot/config/shares/costrel.cfg"
cp /tmp/disks.json.keep $MJ; $P/scripts/costrel-share >/dev/null 2>&1; $CLI inventory-copies >/dev/null 2>&1
check "a source again: the share and its copies are back" "[ \$($CLI share-status) = ok ] && [ -d /mnt/disk1/costrel/inventory ] && [ -d /mnt/disk2/costrel/inventory ]"
mv "$FL" /tmp/flash-inv
check "without the flash: a disk copy"    "$CLI inventory-latest | jq -e '(.source | startswith(\"/mnt/disk\")) and .slots.disk1.files == 6'"
mv /tmp/flash-inv "$FL"

sec "inventory: refused while a disk is in doubt"
G3=$(ls $FL | tr '\n' ' ')
cp "$U/6-newconfig-formatted/"*.ini /var/local/emhttp/
# pipefail is on (the preflight library sets it): array-check's exit 1 would fail a pipe into jq
check "replaced disk3: array-check fails" "o=\$($CLI array-check); [ \$? = 1 ] && jq -e '.stage == \"replaced\" and .slots == [\"disk3\"]' <<<\"\$o\""
check "inventory refused (exit 3), names why" "$P/scripts/costrel-inventory --all 2>/tmp/inv.err; [ \$? = 3 ] && grep 'inventory refused: disk3 holds a different disk than in the inventory' /tmp/inv.err"
check "inventory-update refused too"      ": > /tmp/empty.nul; ! $CLI inventory-update disk3 /tmp/empty.nul"
check "no copies onto a disk in doubt"    "$CLI inventory-copies | jq -e '.written == []'"
check "flash generations untouched"       "[ \"\$(ls $FL | tr '\n' ' ')\" = '$G3' ]"
cp "$U/2-disk3-missing/"*.ini /var/local/emhttp/
check "array stopped: inventory from the flash" "$CLI inventory-latest | jq -e '(.source | startswith(\"/boot/\")) and .slots.disk3.id == \"QEMU_HARDDISK_STAVEDISK3\"'"
check "missing disk3: refused"            "$P/scripts/costrel-inventory --all --report; [ \$? = 3 ] && jq -e '.refused and .rc == 3 and .read == []' $R"
cp "$U/1-normal/"*.ini /var/local/emhttp/
check "unmounted mount point is not listed" "FAKE_UNMOUNTED=/mnt/disk3 $P/scripts/costrel-inventory --all disk3; [ \$? = 1 ] && [ \"\$(ls $FL | tr '\n' ' ')\" = '$G3' ]"
check "read error: nothing recorded"      "mkf /mnt/disk3/media/Serien/Neu/x.mkv 1; FAKE_FIND_FAIL=1 $P/scripts/costrel-inventory --all; [ \$? = 1 ] && [ \"\$(ls $FL | tr '\\n' ' ')\" = '$G3' ]"
check "one unreadable disk: the others are recorded" "FAKE_UNMOUNTED=/mnt/disk2 $P/scripts/costrel-inventory --all; [ \$? = 1 ] && $CLI inventory-latest | jq -e '.slots.disk3.files == 2 and .slots.disk2.files == 5'"

sec "assign: rules (costrel_assign_source, disks of 1000 bytes: line 925, hard 980)"
AC=$(php "$HERE/assign-cases.php")
ak() { jq -e "$1" <<<"$AC"; }
check "first-fit in sorted order, below the line" "ak '.firstfit.t == {\"a\":\"aaaaaa\",\"b\":\"aaaaaa\",\"c\":\"bbbbbb\"}'"
check "existing assignments stay"         "ak '.stable.t.b == \"bbbbbb\" and .stable.t.a == \"aaaaaa\"'"
check "disk ids of digits only"           "ak '.digit_ids.moves == [{\"unit\":\"a\",\"from\":\"111111\",\"to\":\"222222\"}] and .digit_ids.t.c == \"222222\"'"
check "growth may use the buffer"         "ak '.growth.t.a == \"aaaaaa\" and .growth.moves == []'"
check "but new units may not"             "ak '.growth.t.c == \"bbbbbb\"'"
check "over the hard limit: most grown moves" "ak '.overflow.moves == [{\"unit\":\"a\",\"from\":\"aaaaaa\",\"to\":\"bbbbbb\"}] and .overflow.t.a == \"bbbbbb<aaaaaa\"'"
check "old copy counts until the handover" "ak '.overflow.disks[0].held == 600 and .overflow.disks[0].assigned == 400'"
check "from a planned disk: no old copy"  "ak '.overflow_planned.t.a == \"bbbbbb\"'"
check "no room: unprotected, needs a disk" "ak '.full.t.b == \"\" and .full.unprotected == [\"b\"] and .full.need_disk'"
check "larger than any disk: split hint"  "ak '.toobig.unprotected == [\"x\"] and (.toobig.warnings[0] | test(\"split it\"))'"
check "empty set: warned"                 "ak '.nodisks.warnings == [\"the set has no disks yet\"] and .nodisks.need_disk'"
check "vanished unit keeps its space"     "ak '.gone.t.a == \"aaaaaa gone\" and .gone.gone == [\"a\"] and .gone.t.b == \"bbbbbb\"'"
check "vanished, never written: dropped"  "ak '.gone.t | has(\"p\") | not'"
check "disk left the set: placed again"   "ak '.leftset.t.a == \"aaaaaa\" and .leftset.placed == [{\"unit\":\"a\",\"disk\":\"aaaaaa\"}]'"
check "split: parts stay on the disk"     "ak '.split.t == {\"S/X/s1\":\"aaaaaa\",\"S/X/s2\":\"aaaaaa\"} and .split.moves == []'"
check "split, no room: part moves, data held" "ak '.split_move.t[\"S/X/s2\"] == \"bbbbbb<aaaaaa\" and .split_move.t[\"S/X/s1\"] == \"aaaaaa\"'"
check "join: disk with most of the parts" "ak '.join.t == {\"S/X\":\"bbbbbb\"}'"
check "half of the buffer used: hint"     "ak '.hint.hints == [\"A: half of its buffer is used\"]'"
check "numeric unit names stay keys"      "ak '.numeric.placed | map(.unit) == [\"9\",\"10\",\"2012\"]'"
check "split unit_of: one level deeper"   "j 'costrel_unit_of(\"Serien/X/Season 1/e.mkv\", 2, [\"Serien/X\"=>true])' | grep -x '\"Serien/X/Season 1\"'"
check "split unit_of: own loose files"    "j 'costrel_unit_of(\"Serien/X/poster.jpg\", 2, [\"Serien/X\"=>true])' | grep -x '\"Serien/X/\"'"
check "parent of a split part"            "j '[costrel_unit_parent(\"S/X/s1\"), costrel_unit_parent(\"S/X/\"), costrel_unit_parent(\"/\")]' | jq -e '. == [\"S/X\",\"S/X\",\"\"]'"

sec "assign: disks and sizes"
check "8TB is decimal"                    "j 'costrel_size_parse(\"8TB\")' | grep -x 8000000000000"
check "TiB binary, comma decimal"         "j '[costrel_size_parse(\"8 TiB\"), costrel_size_parse(\"7,5T\"), costrel_size_parse(\"500G\")]' | jq -e '. == [8796093022208, 7500000000000, 500000000000]'"
check "nonsense size is 0"                "j '[costrel_size_parse(\"8X\"), costrel_size_parse(\"\"), costrel_size_parse(\"T\")]' | jq -e '. == [0,0,0]'"
# measured in the VM: 8 TiB raw, lts_5.15, df avail 8732609372160
check "XFS capacity matches the VM measurement" "j 'abs(costrel_xfs_capacity(8796093022208) - 8732609372160) < 8796093022208/10000' | grep -x true"
check "plan a disk"                       "$CLI disk-plan media media1 8TB | grep -E '^[0-9a-f]{6}$'"
check "label taken"                       "! $CLI disk-plan media media1 8TB"
check "label too long / bad characters"   "! $CLI disk-plan media media1234567890 8TB && ! $CLI disk-plan media 'a b' 8TB && ! $CLI disk-plan media '../x' 8TB"
check "unknown source"                    "! $CLI disk-plan nosuch media9 8TB"
$CLI disk-plan media media2 8TB >/dev/null; $CLI disk-plan "$SRC" media3 1TB >/dev/null
check "set order = planning order"        "$CLI disk-list | jq -e '[to_entries[] | .value] | sort_by(.order) | map(.label) == [\"media1\",\"media2\",\"media3\"]'"
check "planned capacity from the formula" "$CLI disk-list | jq -e '[.[] | select(.label==\"media3\")][0] | .size == 1000000000000 and .capacity < .size and .capacity > 990000000000'"
M3=$($CLI disk-list | jq -r 'to_entries[] | select(.value.label=="media3") | .key')
check "unplan a planned disk"             "$CLI disk-unplan media3 && ! $CLI disk-list | jq -e 'has(\"$M3\")'"

sec "assign: from the inventory"
# the inventory runs above already assigned (no disks then: everything unprotected)
check "before any disk: all unprotected"  "$CLI assign-show | cut -f4 | sort -u | grep -x unprotected"
check "dry run writes nothing"            "a=\$(md5sum < /boot/config/plugins/costrel/assign.json); $CLI assign --dry-run | jq -e '.[\"$SRC\"].placed | length > 0' && [ \"\$a\" = \"\$(md5sum < /boot/config/plugins/costrel/assign.json)\" ]"
check "assign: every unit on media1"      "$P/scripts/costrel-assign >/dev/null && [ \"\$($CLI assign-show media | cut -f2 | sort -u)\" = media1 ]"
# ids of digits only, as handed out before the generator refused them (the check above failed 1 in 17)
NB=$(mktemp -d); cp -a /boot/config/plugins/costrel/. "$NB/"
M1=$($CLI disk-list | jq -r 'to_entries[] | select(.value.label=="media1") | .key')
sed -i "s/\"$SRC\"/\"234185\"/g; s/\"$M1\"/\"123456\"/g" /boot/config/plugins/costrel/disks.json /boot/config/plugins/costrel/assign.json
check "source and disk ids of digits only" "[ \"\$($CLI assign-show 234185 | cut -f2 | sort -u)\" = media1 ] && [ \"\$($CLI assign-show media | cut -f2 | sort -u)\" = media1 ] && $CLI assign-set 234185 'Serien/Dark' media2 && $CLI assign-set media 'Serien/Dark' 123456 && $CLI assign-show media | grep -P '^Serien/Dark\tmedia1\t' && $P/scripts/costrel-assign | jq -e '.[\"234185\"].share == \"media\"' && [ \"\$($CLI assign-show media | cut -f2 | sort -u)\" = media1 ]"
rm -rf /boot/config/plugins/costrel; cp -a "$NB" /boot/config/plugins/costrel; rm -rf "$NB"
check "assign-show: names as they are"   "$CLI assign-show | cut -f1 | grep -xF 'Filme/[REC] Filmreihe' && $CLI assign-show | cut -f1 | grep -xF 'Filme/„Das Boot“ (1981)'"
check "unchanged inventory: no rewrite"   "a=\$(md5sum < /boot/config/plugins/costrel/assign.json); sleep 1; $P/scripts/costrel-assign >/dev/null; [ \"\$a\" = \"\$(md5sum < /boot/config/plugins/costrel/assign.json)\" ]"
check "move by hand"                      "$CLI assign-set media 'Filme/Inception (2010)' media2 && $CLI assign-show | grep -P '^Filme/Inception \\(2010\\)\tmedia2\t\\d+\tok\$'"
check "unknown unit refused"              "! $CLI assign-set media 'Filme/Nope' media2"
check "disk outside the set refused"      "! $CLI assign-set media 'Filme/Inception (2010)' nosuch"
check "split a unit"                      "$CLI assign-split media 'Serien/Dark' && $P/scripts/costrel-assign >/dev/null && $CLI assign-show | cut -f1 | grep -x 'Serien/Dark/Season 1' && ! $CLI assign-show | cut -f1 | grep -x 'Serien/Dark'"
check "loose files cannot be split"       "! $CLI assign-split media 'Filme/'"
check "join it again"                     "$CLI assign-join media 'Serien/Dark' && $P/scripts/costrel-assign >/dev/null && $CLI assign-show | cut -f1 | grep -x 'Serien/Dark'"
mkf "/mnt/disk2/media/Filme/Neuer Film (2026)/Neuer Film (2026).mkv" 50
check "new unit gets its disk with the inventory" "$P/scripts/costrel-inventory --all disk2 && $CLI assign-show | grep -P '^Filme/Neuer Film \\(2026\\)\tmedia1\t'"
rm -rf "/mnt/disk2/media/Filme/Neuer Film (2026)"
check "vanished unit on a planned disk is dropped" "$P/scripts/costrel-inventory --all disk2 && ! $CLI assign-show | grep -F 'Neuer Film'"
mkf "/mnt/disk2/media/Filme/Caf"$'\xe9'" Latin-1 (1999)/x.mkv" 20
check "costrel_json throws on invalid UTF-8"   "j '(function () { try { costrel_json([\"a\\xe9\"]); return \"no\"; } catch (JsonException \$e) { return \"threw\"; } })()' | grep -x '\"threw\"'"
check "a unit name that is not UTF-8: left out, reported, the table intact" "$P/scripts/costrel-inventory --all disk2 && jq -e '.sources[\"$SRC\"].units | has(\"Filme/[REC] Filmreihe\") and (keys | length > 5)' /boot/config/plugins/costrel/assign.json && $CLI assign --dry-run | jq -e '.[\"$SRC\"].invalid | length == 1' && $CLI assign --dry-run | jq -r '.[\"$SRC\"].warnings[]' | grep -F 'not valid UTF-8'"
check "  and it cannot be split"            "! $CLI assign-split media 'Filme/Caf'$'\xe9'' Latin-1 (1999)'"
check "  nor become a run item"             "j 'costrel_run_safe_unit(\"Filme/Caf\\xe9\")' | grep -x false"
rm -rf "/mnt/disk2/media/Filme/Caf"$'\xe9'" Latin-1 (1999)"; $P/scripts/costrel-inventory --all disk2 >/dev/null 2>&1

sec "plan: restore plan"
PD=/var/local/costrel/plan
D3=$($CLI inventory-latest | jq .slots.disk3.files)
check "probe disk3: provisional, all from the inventory" "$P/scripts/costrel-plan --probe disk3 >/tmp/plan.json && jq -e '.mode == \"slots\" and .provisional and .slots == [\"disk3\"] and ([.sources[].lost.files] | add) == $D3' /tmp/plan.json"
check "no cold inventory: nothing in the backup" "jq -e '.sources[].none.files == $D3 and .sources[].cold == [] and (.sources[].none.units | map(.assigned) | unique) == [\"media1\"]' /tmp/plan.json"
check "re-acquire list written"           "grep -xF 'media/Serien/Neu/x.mkv' $PD/none.txt"
check "healthy array, no probe: exit 3"   "$P/scripts/costrel-plan; [ \$? = 3 ]"
check "probe of an unknown slot refused"  "! $P/scripts/costrel-plan --probe disk9"
check "register media1 (set up)"          "$CLI disk-register media1 SERIAL0001 0b1e5c2a-1111-4222-8333-944445555666 990000000 && $CLI disk-list | jq -e '[.[] | select(.label==\"media1\")][0] | .state == \"active\" and .capacity == 990000000'"
check "register refuses a second time"    "! $CLI disk-register media1 SERIAL0001 0b1e5c2a-1111-4222-8333-944445555666 990000000"
check "serial of another disk refused"    "! $CLI disk-register media2 SERIAL0001 0b1e5c2a-1111-4222-8333-944445555777 990000000"
# a cold disk holding everything, except: one file in another version, one file missing
CD=/mnt/addons/costrel/media1
mkdir -p "$CD/media"; for n in 1 2 3 4; do cp -a "/mnt/disk$n/media/." "$CD/media/"; done
head -c 77 /dev/zero > "$CD/media/Serien/Dark/Season 1/Dark - S01E01.mkv"
rm -f "$CD/media/Serien/Neu/x.mkv"
find "$CD/media" -type f -printf '%H\t%s\t%T@\t%b\t%P\0' > /tmp/cold.nul
check "cold inventory recorded"           "$CLI cold-record media1 /tmp/cold.nul && zcat /boot/config/plugins/costrel/inventory/cold/*.tsv.gz | head -3 | grep -P '^#disk\t[0-9a-f]{6}\tmedia1\t'"
check "cold-record: planned disk refused" "! $CLI cold-record media2 /tmp/cold.nul"
check "probe disk3 with the cold inventory" "$P/scripts/costrel-plan --probe disk3 >/tmp/plan.json && jq -e '.sources[] | .cold[0].label == \"media1\" and .cold[0].files == 1 and .cold[0].changed == 1 and .none.files == 1 and .none.units[0].unit == \"Serien/Neu\"' /tmp/plan.json"
check "probe disk4: all on media1, unchanged" "$P/scripts/costrel-plan --probe disk4 >/tmp/plan.json && jq -e '.sources[] | .cold[0].files == 3 and .cold[0].changed == 0 and .none.files == 0' /tmp/plan.json"
check "units listed per cold disk"        "jq -e '[.sources[].cold[0].units[].unit] == [\"/\",\"Serien/Dark\",\"Serien/Wall·E\"]' /tmp/plan.json"
check "one plan at a time: a plan waits for the one that runs (locks/plan)" "( flock /var/local/costrel/locks/plan sleep 2 ) & lp=\$!; sleep 0.3; t0=\$(date +%s%N); $P/scripts/costrel-plan --probe disk4 >/dev/null; r=\$?; t1=\$(date +%s%N); wait \$lp; [ \$r = 0 ] && [ \$(( (t1 - t0) / 1000000 )) -ge 1500 ]"
M1=$($CLI disk-list | jq -r 'to_entries[] | select(.value.label=="media1") | .key')
check "restore list: NUL-separated, from the cold root" "tr '\0' '\n' < $PD/$M1.files0 | grep -xF 'media/root-file.txt'"
rm -rf /tmp/restore; mkdir -p /tmp/restore
check "rsync restores a name with tab and newline" "rsync -a --from0 --files-from=$PD/$M1.files0 $CD/ /tmp/restore/ && [ -f \"/tmp/restore/media/Serien/Wall·E/a\"$'\t'\"b\"$'\n'\"c.mkv\" ] && [ \$(find /tmp/restore -type f -printf x | wc -c) = 3 ]"
cp "$U/2-disk3-missing/"*.ini /var/local/emhttp/
check "disk3 missing: provisional plan"   "$P/scripts/costrel-plan >/tmp/plan.json && jq -e '.mode == \"slots\" and .slots == [\"disk3\"]' /tmp/plan.json"
# disk3 replaced and formatted: the user share shows what the other disks hold
cp "$U/6-newconfig-formatted/"*.ini /var/local/emhttp/
rm -rf /mnt/user/media; mkdir -p /mnt/user/media
for n in 1 2 4; do cp -a "/mnt/disk$n/media/." /mnt/user/media/; done
check "replaced disk3: plan against /mnt/user" "$P/scripts/costrel-plan >/tmp/plan.json && jq -e '.mode == \"present\" and (.provisional|not) and .slots == [\"disk3\"] and ([.sources[].lost.files]|add) == 2 and .sources[].unclear.files == 0' /tmp/plan.json"
check "  plan mode: /mnt/user only once Unraid has started the array completely (one rule)" "j '[costrel_plan_mode([\"md_state\" => \"STARTED\", \"fs_state\" => \"Started\"]), costrel_plan_mode([\"md_state\" => \"STARTED\", \"fs_state\" => \"Formatting\"]), costrel_plan_mode([\"md_state\" => \"STOPPED\", \"fs_state\" => \"Stopped\"])]' | jq -e '. == [\"present\", \"slots\", \"slots\"]' && [ \"\$($CLI plan-mode)\" = present ]"
check "a unit moved onto the dead disk is not missed" "jq -e '.sources[].cold[0].units | map(.unit) == [\"Serien/Dark\"]' /tmp/plan.json"
rm -f "/mnt/user/media/Filme/Inception (2010)/Inception (2010).mkv"
check "gone from an intact disk: unclear, not restored" "$P/scripts/costrel-plan >/tmp/plan.json && jq -e '.sources[].unclear.files == 1 and .sources[].unclear.units[0].slots == [\"disk1\"]' /tmp/plan.json && ! tr '\0' '\n' < $PD/$M1.files0 | grep -F Inception"
cp "$U/1-normal/"*.ini /var/local/emhttp/

sec "setup: which disk may become a cold disk"
# one blank USB disk, then variations; facts as costrel-setup collects them
fd() { jq -nc --arg n "${1:-sdz}" --arg ss "${2-NEWDISK01}" --arg s "${3-QEMU_QEMU_HARDDISK_NEWDISK01-0:0}" --argjson usb "${4:-true}" \
        --argjson z "${5:-4000000000}" --arg pt "${6:-}" --argjson sigs "${7:-[]}" --argjson m "${8:-false}" --argjson h "${9:-false}" \
        '{name:$n, size:$z, serial_short:$ss, serial:$s, usb:$usb, byid:"usb-X", pttype:$pt, sigs:$sigs, mounted:$m, holders:$h}'; }
sv() { jq -nc --arg boot "${BOOT:-sda}" --argjson d "$1" --argjson swap "${SWAP:-[]}" '{boot:$boot, swap:$swap, devices:[$d]}' | $CLI setup-check; }
vr() { sv "$1" | jq -r '.[] | if .ok then "ok:" + .content else .reason end'; }
check "blank USB disk: ok"                "[ \"\$(vr \"\$(fd)\")\" = ok:blank ]"
check "internal disk: never"              "[ \"\$(vr \"\$(fd sdz NEWDISK01 X false)\")\" = 'not attached through USB' ]"
check "boot device: never"                "[ \"\$(BOOT=sdz vr \"\$(fd)\")\" = 'the Unraid boot device' ]"
mkdir -p /boot/config/plugins/shive/rdx
printf 'ENABLED="no"\nDOCK_SERIAL="Tandberg_RDX_000123-0:0"\nDOCK_BYID="usb-Tandberg_RDX_000123-0:0"\n' > /boot/config/plugins/shive/rdx/rdx.cfg
check "Shive's RDX dock (by serial): never, even with RDX off" "[ \"\$(vr \"\$(fd sdq 000123 Tandberg_RDX_000123-0:0)\")\" = 'the RDX dock registered in Shive' ]"
check "Shive's RDX dock (by-id only): never" "sv \"\$(fd sdq 000123 X | jq -c '.byid = \"usb-Tandberg_RDX_000123-0:0\"')\" | jq -e '.sdq.reason == \"the RDX dock registered in Shive\"'"
check "another USB disk next to the dock: ok" "[ \"\$(vr \"\$(fd)\")\" = ok:blank ]"
rm -rf /boot/config/plugins/shive
check "no Shive: nothing excluded"        "[ \"\$(vr \"\$(fd sdq 000123 Tandberg_RDX_000123-0:0)\")\" = ok:blank ]"
check "array device name: never"          "vr \"\$(fd sdc)\" | grep -x 'assigned in Unraid (array, pool or flash)'"
check "array disk id on another name: never" "vr \"\$(fd sdq '' QEMU_HARDDISK_STAVEDISK3)\" | grep -x 'assigned in Unraid (array, pool or flash)'"
check "flash id with -0:0: never"         "vr \"\$(fd sdq 0000000000STAVEFLASH SanDisk_Cruzer_Pop_0000000000STAVEFLASH-0:0)\" | grep -x 'assigned in Unraid (array, pool or flash)'"
check "mounted: no"                       "[ \"\$(vr \"\$(fd sdz NEWDISK01 X true 4000000000 '' '[]' true)\")\" = mounted ]"
check "held (LUKS/md/dm): no"             "vr \"\$(fd sdz NEWDISK01 X true 4000000000 '' '[]' false true)\" | grep '^in use'"
check "partition used as swap: no"        "SWAP='[\"/dev/sdz1\"]' vr \"\$(fd sdz NEWDISK01 X true 4000000000 gpt '[{\"dev\":\"/dev/sdz1\",\"type\":\"swap\"}]')\" | grep '^in use'"
check "no serial: no"                     "[ \"\$(vr \"\$(fd sdz '' '')\")\" = 'no serial number' ]"
check "serial from ID_SERIAL without -N:N" "sv \"\$(fd sdz '' USB_DISK_ABC-0:0)\" | jq -e '.sdz.serial == \"USB_DISK_ABC\" and .sdz.ok'"
check "smaller than 1 GB: no"             "[ \"\$(vr \"\$(fd sdz NEWDISK01 X true 900000000)\")\" = 'smaller than 1 GB' ]"
check "foreign content: refused"          "vr \"\$(fd sdz NEWDISK01 X true 4000000000 gpt '[{\"dev\":\"/dev/sdz1\",\"type\":\"xfs\",\"label\":\"media1\"}]')\" | grep '^it holds data'"
check "file system on the whole disk: refused" "vr \"\$(fd sdz NEWDISK01 X true 4000000000 '' '[{\"dev\":\"/dev/sdz\",\"type\":\"ext4\"}]')\" | grep '^it holds data'"
check "a partition the kernel sees, without a type blkid names: refused" "vr \"\$(fd sdz NEWDISK01 X true 4000000000 '' '[{\"dev\":\"/dev/sdz\",\"type\":\"\"},{\"dev\":\"/dev/sdz1\",\"type\":\"\"}]')\" | grep '^it holds data'"
# blkid prints nothing for several signatures (VM: ext4 with a FAT boot sector, exit 2); wipefs counts them
check "signatures blkid does not name (wipefs counts them): refused" "vr \"\$(fd sdz NEWDISK01 X true 4000000000 '' '[{\"dev\":\"/dev/sdz\",\"type\":\"\"}]' | jq -c '.signatures = 4')\" | grep '^it holds data'"
check "a probe that failed: refused" "vr \"\$(fd sdz NEWDISK01 X true 4000000000 '' '[{\"dev\":\"/dev/sdz\",\"type\":\"\"}]' | jq -c '.unclear = true')\" | grep '^it holds data'"
check "  the whole disk alone, probed clear, no signature: still blank" "[ \"\$(vr \"\$(fd sdz NEWDISK01 X true 4000000000 '' '[{\"dev\":\"/dev/sdz\",\"type\":\"\"}]' | jq -c '.unclear = false | .signatures = 0')\")\" = ok:blank ]"
check "active cold disk: never again"     "[ \"\$(vr \"\$(fd sdz SERIAL0001 X true 4000000000 gpt '[{\"dev\":\"/dev/sdz1\",\"type\":\"xfs\"}]')\")\" = 'it is the cold disk media1' ]"
php "$HERE/t.php" 'costrel_model_update(function($m){ $m["disks"]["abcdef"]=["label"=>"old1","source"=>array_key_first($m["sources"]),"state"=>"retired","capacity"=>1,"order"=>9,"serial"=>"OLDSERIAL"]; return $m; })' >/dev/null
check "retired disk: its id comes with the verdict" "sv \"\$(fd sdz OLDSERIAL X true 4000000000 gpt '[{\"dev\":\"/dev/sdz1\",\"type\":\"xfs\"}]')\" | jq -e '.sdz.disk_id == \"abcdef\" and .sdz.disk == \"old1\"'"
mkdir -p /boot/config/plugins/costrel/inventory/cold; echo x > /boot/config/plugins/costrel/inventory/cold/abcdef.tsv.gz
check "cold-drop: only a retired disk"   "! $CLI cold-drop \"\$($CLI disk-list | jq -r 'to_entries[] | select(.value.label==\"media1\") | .key')\" && $CLI cold-drop abcdef && [ ! -e /boot/config/plugins/costrel/inventory/cold/abcdef.tsv.gz ]"
check "own retired disk: ok, even with data" "[ \"\$(vr \"\$(fd sdz OLDSERIAL X true 4000000000 gpt '[{\"dev\":\"/dev/sdz1\",\"type\":\"xfs\"}]')\")\" = ok:retired ]"
check "target: planned disk"              "$CLI setup-target --disk media2 | jq -e '.label == \"media2\" and .share == \"media\" and (.id|test(\"^[0-9a-f]{6}$\"))'"
check "target: an active disk is no target" "! $CLI setup-target --disk media1"
check "target: new disk needs a free label" "! $CLI setup-target --source media --label media2 && $CLI setup-target --source media --label media4 | jq -e '.id == \"\" and .label == \"media4\"'"
check "target: a retired label is free again" "$CLI setup-target --source media --label old1 | jq -e '.label == \"old1\"'"
check "marker: identity readable without Costrel" "$CLI setup-marker media2 SER123 0b1e5c2a-1111-4222-8333-944445555777 | jq -e '.label == \"media2\" and .serial == \"SER123\" and .share == \"media\" and .set_position == 2 and .costrel == 1'"
check "LIESMICH names label and share"    "$CLI setup-readme media2 | grep -F 'sudo mount -o ro' && $CLI setup-readme media2 | grep -F '„media2“' && $CLI setup-readme media2 | grep -F '/mnt/media/'"
check "serial with odd characters: no"    "[ \"\$(vr \"\$(fd sdz 'AB CD' X)\")\" = 'serial number with unusual characters' ]"
check "register: bad size refused"        "! $CLI disk-register media2 S2 0b1e5c2a-1111-4222-8333-944445555777 5 x"
check "register: serial with ':' refused" "! $CLI disk-register media2 'S:2' 0b1e5c2a-1111-4222-8333-944445555777 5"
check "setup: label must be confirmed"    "$P/scripts/costrel-setup disk --serial NEWDISK01 --disk media2 --confirm media3 2>&1 | grep -F 'must repeat the label media2'; [ \${PIPESTATUS[0]} = 1 ]"
check "setup: serial required"            "$P/scripts/costrel-setup disk --disk media2 --confirm media2 2>&1 | grep -F \"serial <serial> from 'costrel-setup list' required\"; [ \${PIPESTATUS[0]} = 1 ]"
check "  and a serial with characters no disk has" "$P/scripts/costrel-setup disk --serial 'a b' --disk media2 --confirm media2 2>&1 | grep -F \"serial <serial> from 'costrel-setup list' required\"; [ \${PIPESTATUS[0]} = 1 ]"
check "setup: --disk and --label exclude each other" "! $P/scripts/costrel-setup disk --serial X --disk media2 --label y --confirm media2"
check "setup: unknown planned disk"       "! $P/scripts/costrel-setup disk --serial X --disk nosuch --confirm nosuch"
check "setup: nothing written by refusals" "$CLI disk-list | jq -e '[.[] | select(.label==\"media2\")][0].state == \"planned\"'"
check "not probed (internal or Unraid disk): content unknown, never blank" "sv \"\$(fd sdc NEWDISK01 X true | jq -c '.probed = false')\" | jq -e '.sdc.content == \"unknown\" and (.sdc.ok | not)'"
check "  a cold disk is still known by its serial" "sv \"\$(fd sdz SERIAL0001 X false | jq -c '.probed = false')\" | jq -e '.sdz.content == \"active\" and .sdz.disk == \"media1\"'"
check "unraid-names: the devices assigned in Unraid" "$CLI unraid-names | grep -x sdc && ! $CLI unraid-names | grep -x sdz"
check "list answers JSON (no disks here)" "$P/scripts/costrel-setup list | jq -e 'type == \"object\"'"

check "register: the real size replaces the planned one" "$CLI disk-plan media media9 2TB >/dev/null && $CLI disk-register media9 SER9 0b1e5c2a-1111-4222-8333-944445555999 1980000000000 2000398934016 && $CLI disk-list | jq -e '[.[] | select(.label==\"media9\")][0] | .size == 2000398934016 and .capacity == 1980000000000 and .state == \"active\"'"

sec "run: plan, brake, commit (include/run.php, pure)"
RC=$(php "$HERE/run-cases.php")
rk() { jq -e "$1" <<<"$RC"; }
check "copy: this disk's present units; new and incoming ones exempt" "rk '.plan_copy == [\"F/\",\"F/a\",\"F/in:exempt\",\"F/new:first:exempt\"]'"
check "delete: grace over, and moves whose new copy is ready" "rk '.plan_delete == [\"F/old:gone\",\"F/out:moved\"]'"
check "keep: within the grace period, move not complete" "rk '.plan_keep == [\"F/wait:moving\",\"F/young:gone\"]'"
check "unknown files are reported, not planned" "rk '.plan_unknown == [{\"unit\":\"X/stray\",\"files\":1,\"bytes\":7}]'"
check "a unit that cannot be a path is skipped" "rk '.plan_unsafe == [\"F/..\"]'"
check "loose files: folder mode without subfolders" "rk '.plan_dirs[0] == [\"loose\",\"F\"] and .plan_dirs[1] == [\"dir\",\"F/a\"]'"
check "rsync output: newline decoded"     "rk '.parse_newline == {\"op\":\"new\",\"size\":1,\"path\":\"a\\nb.mkv\"}'"
check "rsync output: UTF-8 and a literal backslash" "rk '.parse_utf8.path == \"Amélie \\\\#012 [REC] ·.mkv\"'"
check "rsync output: deletion, change, folder" "rk '.parse_del.op == \"del\" and .parse_del.path == \"Season 1/x.mkv\" and .parse_chg.op == \"chg\" and .parse_dir.op == \"other\"'"
check "brake: 2.0 % of the files passes"  "rk '.brake_under.verdict == \"ok\" and .brake_under.files_pct == 2'"
check "brake: 2.1 % stops"                "rk '.brake_over.verdict == \"stop\" and (.brake_over.reasons | length) == 1 and .brake_over.top[0].unit == \"A\"'"
check "brake: exempt units do not count"  "rk '.brake_exempt.verdict == \"ok\" and .brake_exempt.lost_files == 0'"
check "brake: a disk without files is never braked" "rk '.brake_first.verdict == \"ok\" and .brake_first.first_run'"
check "brake: overwrites count like deletions" "rk '.brake_overwrite.verdict == \"stop\" and .brake_overwrite.changed_files == 30'"
check "brake: 6 % of the data stops"      "rk '.brake_bytes.verdict == \"stop\" and .brake_bytes.bytes_pct == 6'"
check "brake: released once"              "rk '.brake_release.verdict == \"released\"'"
check "space need at the peak: new + growth + the biggest changed file - deleted" "rk '.brake_need == [90,0]'"
check "idle: a dry run with nothing to do (not a failed one, not a folder time)" "rk '.brake_idle == [{\"1\":true},[]]'"
check "  a changed file of the same size needs its full size (its new copy next to the old one)" "rk '.brake_need_same == [500,0]'"
check "commit: complete copy makes a move ready" "rk '.commit[\"F/in\"] == \"dddddd<eeeeee ready\"'"
check "commit: deleted old copy ends the move" "rk '.commit[\"F/out\"] == \"eeeeee\"'"
check "commit: a deleted vanished unit leaves the table" "rk '(.commit | has(\"F/old\") | not) and .commit[\"F/young\"] == \"dddddd gone\"'"
check "commit: failed items change nothing" "rk '.commit_failed'"
check "status from the results"           "rk '.status == {\"ok\":\"ok\",\"warning\":\"warning\",\"brake\":\"brake\",\"error\":\"error\",\"nospace\":\"nospace\",\"stopped\":\"stopped\",\"lost\":\"interrupted\"}'"

sec "run: backup runs into a directory (scripts/lib/run.sh)"
# a fresh state of its own: source rt (depth 2), cold disks rt1 and rt2 as plain directories
rm -rf /boot/config/plugins/costrel /var/local/costrel /mnt/user/rt /tmp/cold1 /tmp/cold2
mkdir -p /mnt/user/rt /tmp/cold1 /tmp/cold2
mk() { mkdir -p "$(dirname "/mnt/user/rt/$1")" && printf '%s' "${2:-x}" > "/mnt/user/rt/$1"; }
mk "Filme/Amélie (2001)/Amélie.mkv" aaaa
mk "Filme/[REC] Filmreihe/[REC] 1.mkv" rrr
mk "Filme/-Dash am Anfang (2019)/d.mkv" d
mk $'Filme/Zeile\nUmbruch (2020)/z\tb.mkv' z
mk "Filme/It's \$9.99 · „x“/f.mkv" f
mk "Filme/lose.nfo" n
for k in $(seq 1 60); do mk "Serien/Big/e$k.mkv" "$k"; done
mk "Serien/Other/o.mkv" o
RS=$($CLI source-add rt 2)
$CLI disk-plan rt rt1 2GB >/dev/null && $CLI disk-register rt1 RTSERIAL1 0b1e5c2a-1111-4222-8333-000000000001 1900000000
$CLI disk-plan rt rt2 2GB >/dev/null && $CLI disk-register rt2 RTSERIAL2 0b1e5c2a-1111-4222-8333-000000000002 1900000000
D1=$($CLI disk-list | jq -r 'to_entries[] | select(.value.label=="rt1") | .key')
D2=$($CLI disk-list | jq -r 'to_entries[] | select(.value.label=="rt2") | .key')
php "$HERE/run-setup.php" "$RS" "$D1" "$D2" "Serien/Other" >/dev/null
# run_disk <disk id> <dir>: the summary as JSON
# shellcheck disable=SC1091,SC2034  # installed copies; LOG_FILE is read by log()
rr() { ( source "$P/scripts/lib/common.sh"; source "$P/scripts/lib/run.sh"; LOG_FILE=/tmp/run-test.log; run_disk "$1" "$2" 2>>/tmp/run-test.err || exit 1; printf '%s\n' "$RUN_SUMMARY" ) }
asg() { jq -r --arg s "$RS" --arg u "$1" '.sources[$s].units[$u] | "\(.disk)<\(.from) ready=\(.ready > 0) gone=\(.gone > 0)"' /boot/config/plugins/costrel/assign.json; }
# notes every rsync of a run in order: "dry|copy <source>"
mkdir -p /tmp/rsseq; printf '#!/bin/bash\nk=copy; case " $* " in *" --dry-run "*) k=dry ;; esac; printf "%%s %%s\\n" "$k" "${@: -2:1}" >> /tmp/rsync.seq\nexec /usr/bin/rsync "$@"\n' > /tmp/rsseq/rsync; chmod +x /tmp/rsseq/rsync
check "first run: every unit of rt1 copied, ok" "rm -f /tmp/rsync.seq; PATH=/tmp/rsseq:\$PATH rr $D1 /tmp/cold1 > /tmp/r1.json && jq -e '.status == \"ok\" and .copied == 7 and .units == 7 and .files == 66' /tmp/r1.json"
check "  no dry run up front: each unit's right before its copy (array disks wake one by one)" "[ \"\$(grep -oE '^(dry|copy) /mnt/user/' /tmp/rsync.seq | cut -d' ' -f1 | paste -sd' ')\" = \"\$(printf 'dry copy %.0s' 1 2 3 4 5 6 7 | sed 's/ \$//')\" ]"
check "  brake.json: nothing deferred left, the bytes of every unit from its dry run" "jq -e '(.deferred | length) == 0 and (.xfer | length) == 7 and ([.xfer[]] | add) == .xfer_bytes and (.need | length) == 7' /var/local/costrel/run/$D1/brake.json"
check "the copy equals the source (special names)" "diff -r /mnt/user/rt/Filme /tmp/cold1/rt/Filme && diff -r /mnt/user/rt/Serien/Big /tmp/cold1/rt/Serien/Big"
check "newline and tab in names survive"  "[ \"\$(cat \$'/tmp/cold1/rt/Filme/Zeile\nUmbruch (2020)/z\tb.mkv')\" = z ]"
check "units of other disks stay away"    "[ ! -e /tmp/cold1/rt/Serien/Other ]"
check "cold inventory on the flash and as manifest on the disk" "cmp /boot/config/plugins/costrel/inventory/cold/$D1.tsv.gz /tmp/cold1/.costrel/manifest.tsv.gz && zcat /tmp/cold1/.costrel/manifest.tsv.gz | grep -c '^rt' | grep -x 66"
check "files on the disk are readable for everyone" "[ \"\$(stat -c %a /tmp/cold1/.costrel/manifest.tsv.gz /tmp/cold1/COSTREL-INHALT.txt | sort -u)\" = 644 ]"
check "COSTREL-INHALT.txt lists the units" "grep -F 'Filme/Amélie (2001)' /tmp/cold1/COSTREL-INHALT.txt && grep -F 'Filme/(Dateien)' /tmp/cold1/COSTREL-INHALT.txt && grep -F 'Zeile\\nUmbruch' /tmp/cold1/COSTREL-INHALT.txt"
check "the last run is noted in the model" "$CLI disk-list | jq -e --arg d $D1 '.[\$d].last_run.status == \"ok\" and .[\$d].last_run.files == 66'"
# counts the copies (rsync without --dry-run) of a run
mkdir -p /tmp/rsbin; printf '#!/bin/bash\ncase " $* " in *" --dry-run "*) ;; *) echo x >> /tmp/rsync.count ;; esac\nexec /usr/bin/rsync "$@"\n' > /tmp/rsbin/rsync; chmod +x /tmp/rsbin/rsync
check "the run after the first one only sets the time of the loose files' folder (new units in it changed it)" ": > /tmp/rsync.count; PATH=/tmp/rsbin:\$PATH rr $D1 /tmp/cold1 | jq -e '.status == \"ok\"' && [ \$(wc -l < /tmp/rsync.count) -le 1 ] && [ \"\$(stat -c %Y /tmp/cold1/rt/Filme)\" = \"\$(stat -c %Y /mnt/user/rt/Filme)\" ]"
check "a run without changes leaves the disk alone (no rsync, no partial dir in idle units)" "t0=\$(stat -c %Y '/tmp/cold1/rt/Filme/Amélie (2001)'); sleep 1.1; rm -f /tmp/rsync.count; PATH=/tmp/rsbin:\$PATH rr $D1 /tmp/cold1 | jq -e '.status == \"ok\" and .copied == 7' && [ ! -e /tmp/rsync.count ] && [ \"\$(stat -c %Y '/tmp/cold1/rt/Filme/Amélie (2001)')\" = \"\$t0\" ]"
check "  the wrapper counts real copies" "printf x2 > '/mnt/user/rt/Filme/Amélie (2001)/neu.nfo'; rm -f /tmp/rsync.count; PATH=/tmp/rsbin:\$PATH rr $D1 /tmp/cold1 | jq -e '.status == \"ok\"' && [ \$(wc -l < /tmp/rsync.count) = 1 ] && [ \"\$(stat -c %Y '/tmp/cold1/rt/Filme/Amélie (2001)')\" = \"\$(stat -c %Y '/mnt/user/rt/Filme/Amélie (2001)')\" ]; r=\$?; rm -f '/mnt/user/rt/Filme/Amélie (2001)/neu.nfo'; [ \$r = 0 ]"
check "  and gone again (66 files on the disk as before)" "rr $D1 /tmp/cold1 | jq -e '.status == \"ok\" and .files == 66' && [ ! -e '/tmp/cold1/rt/Filme/Amélie (2001)/neu.nfo' ]"
rm -f "/mnt/user/rt/Serien/Big/e1.mkv"; printf changed > "/mnt/user/rt/Filme/Amélie (2001)/Amélie.mkv"
check "1 deleted + 1 changed of 66 (3 %): braked, nothing written" "rr $D1 /tmp/cold1 > /tmp/r2.json; jq -e '.status == \"brake\" and .copied == 0' /tmp/r2.json && [ -e /tmp/cold1/rt/Serien/Big/e1.mkv ] && [ \"\$(cat '/tmp/cold1/rt/Filme/Amélie (2001)/Amélie.mkv')\" = aaaa ]"
printf 'BRAKE_FILES_PCT=\x2710\x27\n' > /boot/config/plugins/costrel/costrel.cfg
check "under the limit: the deletion and the change are mirrored" "rr $D1 /tmp/cold1 > /tmp/r3.json && jq -e '.status == \"ok\"' /tmp/r3.json && [ ! -e /tmp/cold1/rt/Serien/Big/e1.mkv ] && [ \"\$(cat '/tmp/cold1/rt/Filme/Amélie (2001)/Amélie.mkv')\" = changed ]"
rm -f /mnt/user/rt/Serien/Big/e{2..12}.mkv
check "11 of 65 deleted: braked"          "rr $D1 /tmp/cold1 > /tmp/r4.json; jq -e '.status == \"brake\"' /tmp/r4.json && [ -e /tmp/cold1/rt/Serien/Big/e2.mkv ]"
check "released once: passes, flag used up" "$CLI run-release rt1 && rr $D1 /tmp/cold1 > /tmp/r5.json && jq -e '.status == \"warning\" and .brake == \"released\"' /tmp/r5.json && [ ! -e /tmp/cold1/rt/Serien/Big/e2.mkv ] && [ ! -e /var/local/costrel/run/release-$D1 ]"
mkdir -p "/tmp/cold1/rt/Fremd/Ordner"; echo s > "/tmp/cold1/rt/Fremd/Ordner/s"
check "unknown folder: reported, left alone" "rr $D1 /tmp/cold1 > /tmp/r6.json && jq -e '.status == \"warning\" and .unknown == 1' /tmp/r6.json && [ -e /tmp/cold1/rt/Fremd/Ordner/s ]"
rm -rf /tmp/cold1/rt/Fremd
$CLI assign-set "$RS" "Filme/[REC] Filmreihe" "$D2"
check "move to rt2: rt1 keeps its copy until rt2 has one" "rr $D1 /tmp/cold1 > /tmp/r7.json && [ -e '/tmp/cold1/rt/Filme/[REC] Filmreihe/[REC] 1.mkv' ] && [ \"\$(asg 'Filme/[REC] Filmreihe')\" = '$D2<$D1 ready=false gone=false' ]"
check "rt2 copies it: the move is ready"  "rr $D2 /tmp/cold2 > /tmp/r8.json && [ -e '/tmp/cold2/rt/Filme/[REC] Filmreihe/[REC] 1.mkv' ] && [ \"\$(asg 'Filme/[REC] Filmreihe')\" = '$D2<$D1 ready=true gone=false' ]"
check "next rt1 run deletes its old copy, the move ends" "rr $D1 /tmp/cold1 > /tmp/r9.json && jq -e '.deleted == 1' /tmp/r9.json && [ ! -e '/tmp/cold1/rt/Filme/[REC] Filmreihe' ] && [ \"\$(asg 'Filme/[REC] Filmreihe')\" = '$D2< ready=false gone=false' ]"
rm -rf "/mnt/user/rt/Filme/-Dash am Anfang (2019)"
check "unit folder vanished before the inventory knows: copy kept" "rr $D1 /tmp/cold1 > /tmp/r10.json && jq -e '.vanished == 1 and .status == \"warning\"' /tmp/r10.json && [ -e '/tmp/cold1/rt/Filme/-Dash am Anfang (2019)/d.mkv' ]"
php "$HERE/t.php" 'costrel_assign_update(function($a){ foreach ($a["sources"] as &$s) $s["units"]["Filme/-Dash am Anfang (2019)"]["gone"] = time() - 2 * 86400; return [$a, null]; })' >/dev/null
check "vanished 2 days ago: kept (grace 30 days)" "rr $D1 /tmp/cold1 > /tmp/r11.json && [ -e '/tmp/cold1/rt/Filme/-Dash am Anfang (2019)/d.mkv' ] && grep -F 'kept until' /tmp/run-test.err"
php "$HERE/t.php" 'costrel_assign_update(function($a){ foreach ($a["sources"] as &$s) $s["units"]["Filme/-Dash am Anfang (2019)"]["gone"] = time() - 31 * 86400; return [$a, null]; })' >/dev/null
check "vanished 31 days ago: deleted, out of the table" "rr $D1 /tmp/cold1 > /tmp/r12.json && jq -e '.deleted == 1' /tmp/r12.json && [ ! -e '/tmp/cold1/rt/Filme/-Dash am Anfang (2019)' ] && [ \"\$(asg 'Filme/-Dash am Anfang (2019)')\" = 'null<null ready=false gone=false' ]"
check "partial transfers are not inventoried" "mkdir -p /tmp/cold1/rt/Serien/Big/.costrel-partial && echo p > /tmp/cold1/rt/Serien/Big/.costrel-partial/e40.mkv && rr $D1 /tmp/cold1 > /tmp/r13.json && ! zcat /tmp/cold1/.costrel/manifest.tsv.gz | grep -F costrel-partial"
mkdir -p "/tmp/cold1/rt/Serien/Big/.costrel-partial"; head -c 4000 /dev/zero > "/tmp/cold1/rt/Serien/Big/.costrel-partial/.e50.mkv.Ab12Cd"
printf neu > /mnt/user/rt/Serien/Big/e61.mkv
check "crash leftover in the partial dir: no brake, not inventoried, removed after the copy" "rr $D1 /tmp/cold1 > /tmp/r14.json && jq -e '.status == \"ok\" and .brake == \"ok\"' /tmp/r14.json && [ ! -e /tmp/cold1/rt/Serien/Big/.costrel-partial ] && ! zcat /tmp/cold1/.costrel/manifest.tsv.gz | grep -F Ab12Cd && [ -e /tmp/cold1/rt/Serien/Big/e61.mkv ]"
# progress for the GUI (include/progress.php): the run's last phase, the bytes per item, a job in flight
RD=/var/local/costrel/run/$D1; ACT=/var/local/costrel/run/active.json
check "progress: the run leaves its last phase; brake.json has the bytes each item sends" "[ \"\$(cut -f1 $RD/progress)\" = finish ] && jq -e '.xfer_bytes >= 3 and ([.xfer[]] | add) == .xfer_bytes' $RD/brake.json"
PI=$(jq -r '.copy | keys[0]' "$RD/plan.json"); PN=$(jq '.copy | length' "$RD/plan.json"); PU=$(jq -r '.copy[0].unit' "$RD/plan.json")
cp "$RD/brake.json" /tmp/brake.keep
jq --arg i "$PI" '.xfer = {($i): 2000} | .xfer_bytes = 4000' /tmp/brake.keep > "$RD/brake.json"
pjob() { printf '{"disk":"%s","label":"rt1","kind":"%s","pid":%d,"started":%d}' "$D1" "$1" "$2" "$3" > "$ACT"; }
pjob run $$ $(($(date +%s) - 5))
printf 'copy\t%s\t1000\t%d\n' "$PI" $(($(date +%s) - 10)) > "$RD/progress"
printf '\r     100  10%%  1.00kB/s  0:00:09\r     500  50%%  1.00kB/s  0:00:01' > "$RD/copy-$PI.out"
check "progress: a copy in flight - unit, step, bytes so far, rate, time left" "j 'costrel_progress()' | jq -e --arg u \"$PU\" --argjson n $PN '.kind == \"run\" and .phase == \"copy\" and .item == \$u and .step == [1, \$n] and .done == 1500 and .total == 4000 and .pct == 37.5 and .rate > 0 and .eta > 0'"
check "  rsync's bytes are capped at what the item sends" "printf '\r 99999 100%%  1.00kB/s  0:00:00' > $RD/copy-$PI.out; j 'costrel_progress()' | jq -e '.done == 3000'"
check "  a progress line older than the job is not shown" "touch -d '2020-01-01' $RD/progress; j 'costrel_progress()' | jq -e '.phase == \"start\" and .item == null and .pct == null'"
check "  no job when its process is gone or the kind is unknown" "pjob run 999999 0; j 'costrel_progress()' | grep -x null && pjob bogus $$ 0; j 'costrel_progress()' | grep -x null && rm -f $ACT; j 'costrel_progress()' | grep -x null"
check "run without an inventory of its share: name order, no order line" "jq -e '(.order | length) == 1 and .order[0].slot == \"\" and ([.copy[].unit] | . == (. | sort_by(ascii_downcase)))' $RD/plan.json && ! grep -F 'order by array disk' /tmp/run-test.err"
rm -f "$ACT" "$RD/copy-$PI.out"; cp /tmp/brake.keep "$RD/brake.json"
check "no temp file next to the copies"   "[ -z \"\$(find /tmp/cold1/rt -name '.*' ! -name '.costrel-partial')\" ]"
pt() { ( source "$P/scripts/lib/common.sh"; source "$P/scripts/lib/run.sh"; "$@" ) }
mkdir -p /tmp/pt/u/sub/.costrel-partial /tmp/pt/u/.costrel-partial; printf 12345 > /tmp/pt/u/sub/.costrel-partial/a; printf 123 > /tmp/pt/u/.costrel-partial/b
check "partial bytes: whole unit folder"  "[ \"\$(pt run_partial_bytes dir /tmp/pt/u)\" = 8 ]"
check "partial bytes: loose unit, its own folder only" "[ \"\$(pt run_partial_bytes loose /tmp/pt/u)\" = 3 ] && [ \"\$(pt run_partial_bytes dir /tmp/pt/missing)\" = 0 ]"
check "partial files dropped, nothing else" "pt run_partial_drop dir /tmp/pt/u && [ \"\$(pt run_partial_bytes dir /tmp/pt/u)\" = 0 ] && [ -d /tmp/pt/u/sub ]"
check "the cold inventory knows the files on rt1" "zcat /boot/config/plugins/costrel/inventory/cold/$D1.tsv.gz | grep -F 'Big/e60.mkv'"

sec "verify: a directory as the cold disk (scripts/lib/verify.sh)"
# rt1 (/tmp/cold1) is in step with the source after the last run: 5 units, 53 files
# vv <disk> <dir> [--restart]: the summary; VSTOP=n: stop at the n-th unit, VFAIL=n: rsync fails there
# shellcheck disable=SC1091,SC2034
vv() { ( source "$P/scripts/lib/common.sh"; source "$P/scripts/lib/run.sh"; source "$P/scripts/lib/verify.sh"; LOG_FILE=/tmp/verify-test.log
         eval "orig_$(declare -f run_rsync)"; VN=0
         run_rsync() { VN=$((VN + 1)); [ "$VN" = "${VSTOP:-0}" ] && { RUN_STOP=1; return 20; }; [ "$VN" = "${VFAIL:-0}" ] && { echo boom > "$2"; return 12; }; orig_run_rsync "$@"; }
         verify_disk "$@" 2>>/tmp/verify-test.err || exit 1; printf '%s\n' "$VERIFY_SUMMARY" ) }
VS=/boot/config/plugins/costrel/verify/$D1.json
check "a copy in step verifies clean"     "vv $D1 /tmp/cold1 > /tmp/v1.json && jq -e '.status == \"ok\" and .complete and .differs == 0 and .pending == 0 and .files == 53 and .units == 5 and .done == 5' /tmp/v1.json"
check "the complete verify is noted in the model" "$CLI disk-list | jq -e --arg d $D1 '.[\$d].last_verify.status == \"ok\" and .[\$d].last_verify.files == 53 and .[\$d].last_verify.units == 5'"
check "its state is on the flash"         "jq -e '.cycle == 0 and .complete.files == 53' $VS"
check "the verify wrote nothing to the disk" "[ -z \"\$(find /tmp/cold1 -newer $VS ! -path /tmp/cold1)\" ]"
# bit rot on the cold side: other content, same size and mtime
printf XY > /tmp/cold1/rt/Serien/Big/e20.mkv; touch -r /mnt/user/rt/Serien/Big/e20.mkv /tmp/cold1/rt/Serien/Big/e20.mkv
printf Z > $'/tmp/cold1/rt/Filme/Zeile\nUmbruch (2020)/z\tb.mkv'; touch -r $'/mnt/user/rt/Filme/Zeile\nUmbruch (2020)/z\tb.mkv' $'/tmp/cold1/rt/Filme/Zeile\nUmbruch (2020)/z\tb.mkv'
# not backed up yet: changed, new, deleted on the array; only the time changed: does not count
printf nn > /mnt/user/rt/Filme/lose.nfo; printf 62 > /mnt/user/rt/Serien/Big/e62.mkv; rm /mnt/user/rt/Serien/Big/e13.mkv
touch -d '2001-01-01 12:00' "/mnt/user/rt/Filme/Amélie (2001)/Amélie.mkv"
check "bit rot: 2 differ, 3 not backed up yet" "vv $D1 /tmp/cold1 > /tmp/v2.json; jq -e '.status == \"differs\" and .differs == 2 and .pending == 3 and .complete' /tmp/v2.json"
check "  listed with size and time of both sides" "$CLI verify-show rt1 | jq -e '[.differs[].differs[]] | map(.path) | sort == [\"e20.mkv\", \"z\tb.mkv\"]' && $CLI verify-show rt1 | jq -e '[.differs[].differs[] | select(.path == \"e20.mkv\")][0] | .array.size == 2 and .cold.size == 2 and .array.mtime == .cold.mtime'"
check "  the unit with a newline in its name, exactly" "$CLI verify-show rt1 | jq -e '[.differs[].unit] | index(\"Filme/Zeile\nUmbruch (2020)\") != null'"
check "  logged one line each (escaped)"  "grep -F 'DIFFERS: Filme/Zeile\nUmbruch (2020)/z\tb.mkv - array 1 bytes' /tmp/verify-test.log && grep -F 'DIFFERS: Serien/Big/e20.mkv' /tmp/verify-test.log"
check "  nothing repaired"                "[ \"\$(cat /tmp/cold1/rt/Serien/Big/e20.mkv)\" = XY ]"
check "  the model has the result"        "$CLI disk-list | jq -e --arg d $D1 '.[\$d].last_verify.status == \"differs\" and .[\$d].last_verify.differs == 2'"
check "stopped at the 3rd unit: 2 done, stopped" "VSTOP=3 vv $D1 /tmp/cold1 > /tmp/v3.json; jq -e '.status == \"stopped\" and (.complete | not) and .done == 2 and .units == 5' /tmp/v3.json"
check "  the flash knows the open cycle"  "jq -e '.cycle > 0' $VS"
check "  the next verify continues with the other 3" "vv $D1 /tmp/cold1 > /tmp/v4.json; jq -e '.status == \"differs\" and .complete and .done == 5 and .checked == 3 and .differs == 2' /tmp/v4.json && grep -F '3 of 5 units to verify (continuing' /tmp/verify-test.err"
check "rsync fails on a unit: error, it stays open" "VFAIL=2 vv $D1 /tmp/cold1 > /tmp/v5.json; jq -e '.status == \"error\" and .done == 4 and (.complete | not)' /tmp/v5.json"
check "  the next verify checks only that one" "vv $D1 /tmp/cold1 > /tmp/v6.json; jq -e '.checked == 1 and .complete' /tmp/v6.json"
# discard an open verify (Overview: "Discard the verify")
VO() { j "costrel_verify_open('$D1')"; }
VSTOP=3 vv $D1 /tmp/cold1 >/dev/null
check "discard: the status knows the open cycle" "[ \$(VO) -gt 0 ] && j 'costrel_status()' | jq -e --arg d $D1 '.disks[] | select(.id == \$d) | .verify_open > 0'"
check "  discarded: no open cycle, the last complete verify and the differences stay" "$P/scripts/costrel-verify discard rt1 && [ \$(VO) = 0 ] && jq -e '.cycle == 0 and .complete.units == 5 and .complete.differs == 2' $VS && $CLI verify-show rt1 | jq -e '(.differs | length) == 2' && $CLI disk-list | jq -e --arg d $D1 '.[\$d].last_verify.differs == 2' && grep -F 'open verify of rt1 was discarded' /var/log/costrel/verify.log"
check "  the next verify starts from the beginning" "vv $D1 /tmp/cold1 > /tmp/v6b.json; jq -e '.checked == 5 and .complete' /tmp/v6b.json"
check "  nothing open: nothing to do" "$P/scripts/costrel-verify discard rt1 && grep -F 'rt1 has no open verify' /var/log/costrel/verify.log && $CLI verify-discard rt1 | jq -e '.discarded == false'"
VSTOP=3 vv $D1 /tmp/cold1 >/dev/null
check "  through the API (nothing runs: at once)" "php $HERE/apitest.php POST 'op=verify_discard&disk=$D1' 2>/dev/null | jq -e '.ok and .discarded and (.later | not)' && [ \$(VO) = 0 ]"
VSTOP=3 vv $D1 /tmp/cold1 >/dev/null
bash -c 'exec -a costrel-verify sleep 60' & VPID=$!
printf '{"disk":"%s","label":"rt1","kind":"verify","pid":%d,"started":%d}' "$D1" $VPID "$(date +%s)" > /var/local/costrel/run/active.json
check "  a verify that runs is stopped and waited for, then discarded" "$P/scripts/costrel-verify discard rt1 && ! kill -0 $VPID 2>/dev/null && [ \$(VO) = 0 ]"
rm -f /var/local/costrel/run/active.json; wait $VPID 2>/dev/null
cp -p /mnt/user/rt/Serien/Big/e20.mkv /tmp/cold1/rt/Serien/Big/e20.mkv; cp -p $'/mnt/user/rt/Filme/Zeile\nUmbruch (2020)/z\tb.mkv' $'/tmp/cold1/rt/Filme/Zeile\nUmbruch (2020)/z\tb.mkv'
check "--restart: every unit again; repaired by hand: ok" "vv $D1 /tmp/cold1 --restart > /tmp/v7.json && jq -e '.status == \"ok\" and .checked == 5 and .differs == 0 and .pending == 3' /tmp/v7.json && $CLI verify-show rt1 | jq -e '.differs == []'"
rm -f /var/local/costrel/verify/$D1.json
check "after a reboot: the state from the flash" "$CLI verify-show rt1 | jq -e '.complete.units == 5 and .complete.differs == 0'"
mv "/mnt/user/rt/Filme/It's \$9.99 · „x“" /tmp/vanished-unit
check "a unit folder gone from the array: vanished, not an error" "vv $D1 /tmp/cold1 > /tmp/v8.json && jq -e '.status == \"ok\" and .done == 5' /tmp/v8.json && grep -F 'unit vanished from the array' /tmp/verify-test.err"
mv /tmp/vanished-unit "/mnt/user/rt/Filme/It's \$9.99 · „x“"
check "rsync --stats: regular files and bytes" "j 'costrel_verify_stats([\"Number of files: 3 (reg: 2, dir: 1)\", \"Total file size: 1234 bytes\"])' | grep -x '\[2,1234\]' && j 'costrel_verify_stats([\"Number of files: 0\"])' | grep -x '\[0,0\]'"
check "a unit moving away or vanished is not verified here" "j 'array_column(costrel_verify_units(\"aaaaaa\", [\"A/B\" => [\"disk\" => \"aaaaaa\", \"gone\" => 0], \"A/C\" => [\"disk\" => \"bbbbbb\", \"gone\" => 0], \"A/D\" => [\"disk\" => \"aaaaaa\", \"gone\" => 5], \"A/\" => [\"disk\" => \"aaaaaa\", \"gone\" => 0]]), \"mode\", \"unit\")' | grep -xF '{\"A/\":\"loose\",\"A/B\":\"dir\"}'"
check "verify: units disk by disk like a run" "j 'array_column(costrel_verify_units(\"aaaaaa\", [\"A/B\" => [\"disk\" => \"aaaaaa\", \"gone\" => 0], \"A/C\" => [\"disk\" => \"aaaaaa\", \"gone\" => 0], \"A/D\" => [\"disk\" => \"aaaaaa\", \"gone\" => 0]], [\"A/B\" => [\"disk2\"], \"A/C\" => [\"disk1\"], \"A/D\" => [\"disk2\"]]), \"unit\")' | grep -xF '[\"A/C\",\"A/B\",\"A/D\"]'"
printf '#!/bin/bash\ndate +%%s >> /tmp/notify.times\n' > /tmp/fake-notify; chmod +x /tmp/fake-notify
# shellcheck disable=SC1091,SC2034
nt() { ( source "$P/scripts/lib/common.sh"; source "$P/scripts/lib/attach.sh"; costrel_dirs; CD_NOTIFY=/tmp/fake-notify; for k in 1 2 3; do cd_notify normal "s$k" d; done ) }
check "notifications never share a second (Unraid drops the second one)" "rm -f /tmp/notify.times; nt && [ \$(wc -l < /tmp/notify.times) = 3 ] && [ \$(sort -u /tmp/notify.times | wc -l) = 3 ]"
check "forgotten with the disk (cold-drop)" "j 'costrel_verify_forget(\"$D1\")' | grep -x '\[\]' && [ ! -e $VS ] && [ ! -e /var/local/costrel/verify/$D1 ]"

sec "restore: back from directories as the cold disks (scripts/lib/restore.sh)"
# a fresh state of its own: source rs (depth 2) on the four array disks, cold disks rs1 and rs2 as
# plain directories, backed up by real runs; then disk3 is replaced (the fixture of a real
# replacement: new id, formatted, empty) and its files come back
rm -rf /boot/config/plugins/costrel /var/local/costrel /mnt/disk[1-4]/costrel /mnt/disk[1-4]/rs /mnt/user/rs /tmp/rc1 /tmp/rc2 /tmp/old3
cp "$U/1-normal/"*.ini /var/local/emhttp/
ma() { mkdir -p "$(dirname "/mnt/$1/rs/$2")" && printf '%s' "$3" > "/mnt/$1/rs/$2"; }
ma disk1 "Filme/Beta (2002)/beta.mkv" b
ma disk1 "Serien/Big/e6.mkv" 6
ma disk2 "Filme/Gamma (2003)/g.mkv" g
ma disk3 "Filme/Alpha (2001)/alpha.mkv" alpha
ma disk3 "Filme/[REC] Film/rec.mkv" rec
ma disk3 "Filme/lose.nfo" n
ma disk3 "Filme/It's \$9.99 · „x“/f.mkv" f
ma disk3 "Filme/-Dash (2019)/d.mkv" d
ma disk3 $'Serien/Zeile\nUmbruch/s\tb.mkv' z
for k in 1 2 3 4 5; do ma disk3 "Serien/Big/e$k.mkv" "$k"; done
ma disk3 "Serien/Andere/o.mkv" o
userrs() { rm -rf /mnt/user/rs; mkdir -p /mnt/user/rs; for n in "$@"; do [ ! -d "/mnt/disk$n/rs" ] || cp -a "/mnt/disk$n/rs/." /mnt/user/rs/; done; }
userrs 1 2 3 4
RSD=$($CLI source-add rs 2)
$CLI disk-plan rs rs1 2GB >/dev/null && $CLI disk-register rs1 RSSERIAL1 0b1e5c2a-1111-4222-8333-000000000011 1900000000
$CLI disk-plan rs rs2 2GB >/dev/null && $CLI disk-register rs2 RSSERIAL2 0b1e5c2a-1111-4222-8333-000000000012 1900000000
R1=$($CLI disk-list | jq -r 'to_entries[] | select(.value.label=="rs1") | .key')
R2=$($CLI disk-list | jq -r 'to_entries[] | select(.value.label=="rs2") | .key')
check "the array inventory knows disk3"   "$P/scripts/costrel-inventory --all && $CLI inventory-latest | jq -e '.slots.disk3.files == 12 and .slots.disk1.files == 2'"
check "inventory: another one runs -> exit 75; --wait waits for it (the finish of a restore)" "( flock /var/local/costrel/locks/inventory sleep 2 ) & lp=\$!; sleep 0.3; $P/scripts/costrel-inventory --all 2>/dev/null; a=\$?; $P/scripts/costrel-inventory --wait --all; b=\$?; wait \$lp; [ \$a = 75 ] && [ \$b = 0 ]"
# a run, verify or restore has the array to itself (attach.sh cd_lock): the owner's box lost its
# USB array in a run (08.12.2026); the old scripts had one stream at a time
# shellcheck disable=SC1091,SC2034  # installed copies; CD_WHAT and LOG_FILE are read by the library
jl() { ( source "$P/scripts/lib/common.sh"; source "$P/scripts/lib/attach.sh"; CD_WHAT=run; LOG_FILE=/tmp/jl.log; cd_lock 1; "$@" ) }
check "a job holds the inventory: the cron inventory stays away (75), the job's own one scans" "jl bash -c 'COSTREL_INV_HELD= $P/scripts/costrel-inventory --all; a=\$?; $P/scripts/costrel-inventory --all; b=\$?; [ \$a = 75 ] && [ \$b = 0 ]'"
check "  a job waits for an inventory that runs, and says so" "rm -f /tmp/jl.log; ( flock /var/local/costrel/locks/inventory sleep 1.5 ) & lp=\$!; sleep 0.3; t0=\$(date +%s%N); jl true; t1=\$(date +%s%N); wait \$lp; [ \$(( (t1 - t0) / 1000000 )) -ge 900 ] && grep -F 'run: waiting for the inventory of the array disks to end' /tmp/jl.log"
check "  after the job the inventory runs again" "$P/scripts/costrel-inventory --all"
php "$HERE/run-setup.php" "$RSD" "$R1" "$R2" "Serien/Andere" >/dev/null
check "backed up: rs2 holds Serien/Andere, rs1 the rest" "rr $R1 /tmp/rc1 | jq -e '.status == \"ok\"' && rr $R2 /tmp/rc2 | jq -e '.status == \"ok\"' && [ -e /tmp/rc2/rs/Serien/Andere/o.mkv ]"
check "no restore while the array is in order" "$CLI restore-check > /tmp/rck.json; [ \$? = 3 ] && jq -e '(.open | not) and (.why | test(\"nothing to restore\"))' /tmp/rck.json"
A() { php "$HERE/apitest.php" "$@" 2>/dev/null; }
check "Restore tab without a failed disk: no steps, the slots for \"what if\"" "A GET op=restore | jq -e '.ok and (.open | not) and .steps == [] and .plan == null and ([.slots[].slot] == [\"disk1\",\"disk2\",\"disk3\",\"disk4\"]) and (.slots[2].files == 12)'"
check "  what if disk3 fails: the probe plan, rs1 and rs2 named" "A POST 'op=restore_plan&probe=disk3' | jq -e '.ok' && A GET op=restore | jq -e '.plan.fits and .plan.mode == \"slots\" and .plan.slots == [\"disk3\"] and .plan.lost == 12 and ([.disks[] | select(.plan.files > 0) | .label] == [\"rs1\",\"rs2\"]) and ([.disks[0].plan.units[].unit] | index(\"rs/Filme/[REC] Film\") != null and index(\"rs/Serien/Andere\") == null) and .disks[1].plan.units[0].unit == \"rs/Serien/Andere\"'"
check "  a slot that is not one, or not in the inventory: refused" "A POST 'op=restore_plan&probe=../x' | jq -e '.error == \"unknown array disk\"' && A POST 'op=restore_plan&probe=disk9' | jq -e '.error == \"no plan: disk9 is not in the array inventory\"'"
check "  no failed disk: no plan without a probe, no restore, no finish" "A POST op=restore_plan | jq -e '.error == \"no failed disk: there is nothing to restore\"' && A POST op=restore_finish | jq -e '.ok == false' && A POST \"op=restore_run&disk=$R1\" | jq -e '.ok == false'"
# restore mode by hand: disk3 lost a file (xfs_repair, say), Unraid reports nothing
rm -f "/mnt/disk3/rs/Filme/[REC] Film/rec.mkv" "/mnt/user/rs/Filme/[REC] Film/rec.mkv"
check "by hand: restore mode for disk3, which Unraid calls fine" "A POST 'op=restore_mark&slot=disk3' > /tmp/mark.json; jq -e '.ok' /tmp/mark.json && c=\$($CLI array-check); jq -e '.stage == \"restoring\" and .slots == [\"disk3\"] and .restore' <<<\"\$c\" && $CLI restore-check | jq -e '.ready and .targets == {\"disk3\":\"/mnt/disk3\"} and .accept == [\"disk3\"]' && grep -F 'restore: disk3 is in restore mode, by hand: backup runs pause' /var/log/costrel/restore.log"
check "  the plan: only the lost file, from rs1" "A POST op=restore_plan | jq -e '.ok' && A GET op=restore | jq -e '.open and .plan.fits and .plan.mode == \"present\" and .plan.lost == 1 and ([.disks[] | select(.plan.files > 0) | {label, f: .plan.files}] == [{\"label\":\"rs1\",\"f\":1}]) and .disks[0].plan.units[0].unit == \"rs/Filme/[REC] Film\"'"
check "  refused: a second mark, a slot that is not one, a probe" "A POST 'op=restore_mark&slot=disk2' | jq -e '.error == \"a restore is open already\"' && A POST 'op=restore_mark&slot=../x' | jq -e '.error == \"unknown array disk\"' && A POST 'op=restore_plan&probe=disk1' | jq -e '.error == \"a restore is open: its plan is the one that counts\"'"
cp -p "/tmp/rc1/rs/Filme/[REC] Film/rec.mkv" "/mnt/disk3/rs/Filme/[REC] Film/"; userrs 1 2 3 4
check "  put back by hand: nothing lost, the finish ends restore mode" "$P/scripts/costrel-restore finish > /tmp/mfin.json 2>/dev/null && jq -e '.status == \"finished\" and .accept == [\"disk3\"] and .never_backed_up == 0 and .not_restored == 0' /tmp/mfin.json && $CLI array-check | jq -e '.ok' && [ ! -e /boot/config/plugins/costrel/restore/state.json ] && [ ! -e /var/local/costrel/restore/state.json ]"
rm -rf /boot/config/plugins/costrel/restore/done   # the checks below count one finished restore
check "  refused: the array not started, a slot not in the inventory" "j 'costrel_restore_mark(\"disk3\", [\"restore\" => false, \"ok\" => true, \"problems\" => []], [\"md_state\" => \"STOPPED\", \"disks\" => []], [\"slots\" => [\"disk3\" => []]])' | jq -e '. == [null, [\"the array is not started\"]]' && j 'costrel_restore_mark(\"disk9\", [\"restore\" => false, \"ok\" => true, \"problems\" => []], [\"md_state\" => \"STARTED\", \"disks\" => []], [\"slots\" => []])' | jq -e '. == [null, [\"disk9 is not in the array inventory\"]]' && [ ! -e /var/local/costrel/restore/state.json ]"
check "steps: each stage of Unraid's part names the step to do now" "j '[costrel_restore_steps(true, \"disk_missing\", \"STOPPED\", false), costrel_restore_steps(true, \"disk_wrong\", \"STOPPED\", false), costrel_restore_steps(true, \"new_config\", \"NEW_ARRAY\", false), costrel_restore_steps(true, \"replaced_unformatted\", \"STARTED\", false), costrel_restore_steps(true, \"replaced\", \"STARTED\", true), costrel_restore_steps(true, \"restoring\", \"STOPPED\", false), costrel_restore_steps(true, \"disk_error\", \"STARTED\", false), costrel_restore_steps(false, \"ok\", \"STARTED\", false)]' | jq -e '[.[] | map(select(.state == \"now\") | .step)[0]] == [\"assign\",\"new_config\",\"start\",\"format\",\"costrel\",\"start\",null,null] and (.[3] | map(.state)) == [\"done\",\"done\",\"done\",\"now\",\"todo\"] and .[7] == []'"
ma disk3 "Filme/Neu (2026)/neu.mkv" neu; userrs 1 2 3 4
$P/scripts/costrel-inventory --all >/dev/null 2>&1
chown 99:100 /tmp/rc1/rs; chmod 0777 /tmp/rc1/rs
# disk3 dies and is replaced; the user share shows what the other disks hold
mv /mnt/disk3/rs /tmp/old3; rm -rf /tmp/old3-costrel; mv /mnt/disk3/costrel /tmp/old3-costrel
cp "$U/6-newconfig-formatted/"*.ini /var/local/emhttp/
userrs 1 2 4
# rs <disk> <dir> [--user]: /mnt/user/rs as Unraid would show it (the container has no union of
# the disks), costrel-plan, then the restore from <dir>; the summary as JSON, the prepare summary
# in /tmp/rprep.json. RAVAIL: free bytes of every target. RCORRUPT=<unit folder>
# RCFILE=<name>: that file is damaged on the target right before the check (same size and time).
# RSTOPAFTER=<path>: stop right after the copy that holds it.
# shellcheck disable=SC1091,SC2034
rs() { userrs 1 2 3 4
       ( source "$P/scripts/lib/common.sh"; source "$P/scripts/lib/run.sh"; source "$P/scripts/lib/restore.sh"; LOG_FILE=/tmp/restore-test.log
         eval "orig_$(declare -f run_rsync)"
         run_avail() { echo "${RAVAIL:-100000000000}"; }
         run_rsync() {
           local a lst="" n=$# m=$(($# - 1)) rc
           for a in "$@"; do case "$a" in --files-from=*) lst="${a#--files-from=}" ;; esac; done
           if [ -n "${RCORRUPT:-}" ] && [[ " $* " == *" --checksum "* ]] && [[ "${!n}" == *"/$RCORRUPT/" ]]; then
             printf Z | dd of="${!n}$RCFILE" bs=1 count=1 conv=notrunc status=none; touch -r "${!m}$RCFILE" "${!n}$RCFILE"
           fi
           orig_run_rsync "$@"; rc=$?
           if [ -n "${RSTOPAFTER:-}" ] && [ -n "$lst" ] && tr '\0' '\n' < "$lst" | grep -xF "$RSTOPAFTER" >/dev/null; then RUN_STOP=1; return 20; fi
           return $rc
         }
         "$P/scripts/costrel-plan" >/dev/null 2>>/tmp/restore-test.err || exit 1
         restore_prepare "$@" 2>>/tmp/restore-test.err; rc=$?
         printf '%s\n' "$RESTORE_PREP" > /tmp/rprep.json
         [ $rc = 0 ] || exit $rc
         restore_disk "$1" "$2" 2>>/tmp/restore-test.err || exit 1; printf '%s\n' "$RESTORE_SUMMARY" ) }
RST=/var/local/costrel/restore/state.json
check "disk3 replaced and formatted: ready, disk3 the target" "$CLI restore-check | jq -e '.ready and .targets == {\"disk3\":\"/mnt/disk3\"} and .accept == [\"disk3\"]'"
check "Restore tab: disk3 failed, Unraid's part done, the probe plan does not count" "A GET op=restore | jq -e '.open and .ready and .failed == [\"disk3\"] and .steps[4] == {\"step\":\"costrel\",\"state\":\"now\"} and ([.steps[] | select(.state == \"done\")] | length) == 4 and (.plan.fits | not) and .blockers == null'"
check "  no probe while a restore is open" "A POST 'op=restore_plan&probe=disk1' | jq -e '.error == \"a restore is open: its plan is the one that counts\"'"
check "  the plan from the GUI: rs1 first with 11 files, rs2, one file never backed up" "userrs 1 2 4; A POST op=restore_plan | jq -e '.ok' && A GET op=restore | jq -e '.plan.fits and .plan.mode == \"present\" and ([.disks[] | {label, f: .plan.files}][0:2] == [{\"label\":\"rs1\",\"f\":11},{\"label\":\"rs2\",\"f\":1}]) and .plan.none == 1 and .plan.none_units.units[0].unit == \"rs/Filme/Neu (2026)\" and ([.disks[0].space[] | .slot] == [\"disk3\"]) and (.blockers | map(.label)) == [\"rs1\",\"rs2\"]'"
check "  the re-acquire list of the open restore, by id only" "A GET 'op=reacquire&id=current' | grep -Fx 'rs/Filme/Neu (2026)/neu.mkv' && A GET 'op=reacquire&id=../../etc/passwd' | jq -e '.error == \"there is no such list\"'"
check "  a cold disk that is not plugged in: no restore" "A POST \"op=restore_run&disk=$R1\" | jq -e '.error == \"plug in rs1 first\"'"
check "too little space on disk3: refused, nothing written" "RAVAIL=1000 rs $R1 /tmp/rc1; [ \$? = 3 ] && jq -e '.refused.space[0].target == \"disk3\" and .refused.space[0].avail == 1000' /tmp/rprep.json && [ ! -e /mnt/disk3/rs ] && [ ! -e /var/local/costrel/restore/$R1/items.json ] && [ ! -e $RST ]"
check "restore from rs1: ok, 11 files back on disk3" "rs $R1 /tmp/rc1 > /tmp/rr1.json && jq -e '.status == \"ok\" and .restored == 11 and .missing == 0 and .differs == 0' /tmp/rr1.json"
check "restore messages: sizes in the unit that fits, free rounded down, needed up" "( source $P/scripts/lib/common.sh; source $P/scripts/lib/run.sh; source $P/scripts/lib/restore.sh; jq -nc \"\$RESTORE_JQ_SIZE\"'[size(7347830000000; round), size(999999999; floor), size(1000000001; ceil), size(1500; floor), size(999; ceil)] | map(join(\" \"))' ) | jq -e '. == [\"7.35 TB\", \"999.99 MB\", \"1.01 GB\", \"1.5 kB\", \"999 B\"]'"
check "  the log: a name with a newline escaped once, the size in English" "grep -F 'restore: Serien/Zeile\nUmbruch -> disk3: 1 of 1 files restored (1 B)' /tmp/restore-test.log"
check "  equal to the old disk3, special names too" "diff -r --exclude=Andere --exclude='Neu (2026)' /tmp/old3 /mnt/disk3/rs"
check "  times kept"                      "[ \"\$(stat -c %Y '/mnt/disk3/rs/Filme/Alpha (2001)/alpha.mkv')\" = \"\$(stat -c %Y '/tmp/old3/Filme/Alpha (2001)/alpha.mkv')\" ]"
check "  the share folder like on the cold disk (owner, mode)" "[ \"\$(stat -c '%u:%g %a' /mnt/disk3/rs)\" = '99:100 777' ]"
check "  only what was lost: nothing of the intact disks" "[ ! -e '/mnt/disk3/rs/Filme/Beta (2002)' ] && [ ! -e /mnt/disk3/rs/Serien/Big/e6.mkv ]"
check "  nothing written to the cold disk" "[ -z \"\$(find /tmp/rc1 -newer /tmp/rprep.json)\" ]"
check "  what is left: rs2, and one file never backed up" "jq -e '.others == [{\"disk\":\"$R2\",\"label\":\"rs2\",\"files\":1,\"bytes\":1}] and .none == 1' /tmp/rr1.json"
check "  every unit checked, the state on the flash" "jq -e '[.disks[\"$R1\"].units[] | .status] | unique == [\"checked\"]' $RST && jq -e '.started > 0 and .slots == [\"disk3\"]' /boot/config/plugins/costrel/restore/state.json"
cp "$U/1-normal/"*.ini /var/local/emhttp/
check "  a restore that has begun stays open, also when disk3 looks normal again" "c=\$($CLI array-check); jq -e '(.ok | not) and .stage == \"restoring\" and .restore' <<<\"\$c\" && $CLI restore-check | jq -e '.ready and .accept == [\"disk3\"]' && ! $P/scripts/costrel-inventory --all"
cp "$U/6-newconfig-formatted/"*.ini /var/local/emhttp/
check "again: nothing left on rs1"        "rs $R1 /tmp/rc1; [ \$? = 2 ]"
rm -f /mnt/disk3/rs/Serien/Big/e2.mkv /mnt/disk3/rs/Serien/Big/e3.mkv
check "a bad copy: found by the check, read from the disk" "RCORRUPT=Serien/Big RCFILE=e2.mkv rs $R1 /tmp/rc1 > /tmp/rr2.json; jq -e '.status == \"differs\" and .differs == 1 and .restored == 2' /tmp/rr2.json"
check "  listed in restore-show and the log, not deleted" "$CLI restore-show | jq -e '[.disks[].differs[].differs[].path] == [\"e2.mkv\"]' && grep -F 'DIFFERS after the restore: Serien/Big/e2.mkv (disk3)' /tmp/restore-test.log && [ -e /mnt/disk3/rs/Serien/Big/e2.mkv ]"
rm -f /mnt/disk3/rs/Serien/Big/e2.mkv
check "  removed by hand: restored again, checked" "rs $R1 /tmp/rc1 > /tmp/rr2b.json && jq -e '.status == \"ok\" and .restored == 1' /tmp/rr2b.json && [ \"\$(cat /mnt/disk3/rs/Serien/Big/e2.mkv)\" = 2 ] && $CLI restore-show | jq -e '[.disks[].differs[]] == []'"
rm -f "/mnt/disk3/rs/Filme/[REC] Film/rec.mkv" "/tmp/rc1/rs/Filme/[REC] Film/rec.mkv"
check "a file the cold disk cannot give: partial, it stays lost" "rs $R1 /tmp/rc1 > /tmp/rr3.json; jq -e '.status == \"partial\" and .missing == 1 and .restored == 0' /tmp/rr3.json && $P/scripts/costrel-plan 2>/dev/null | jq -e '[.sources[].cold[] | select(.label == \"rs1\")][0].files == 1'"
cp -p "/tmp/old3/Filme/[REC] Film/rec.mkv" "/tmp/rc1/rs/Filme/[REC] Film/"
check "  readable again: the next restore takes it" "rs $R1 /tmp/rc1 > /tmp/rr3b.json && jq -e '.status == \"ok\" and .restored == 1' /tmp/rr3b.json"
rm -rf "/mnt/disk3/rs/Filme/Alpha (2001)"
A0=$(jq '.disks["'"$R1"'"].units["disk3/Filme/Alpha (2001)"].restored' $RST)
check "stopped after the copy, before the check" "RSTOPAFTER='Filme/Alpha (2001)/alpha.mkv' rs $R1 /tmp/rc1 > /tmp/rr4.json; jq -e '.status == \"stopped\"' /tmp/rr4.json && [ -e '/mnt/disk3/rs/Filme/Alpha (2001)/alpha.mkv' ] && jq -e '.disks[\"$R1\"].units[\"disk3/Filme/Alpha (2001)\"].status == \"copied\"' /boot/config/plugins/costrel/restore/state.json"
check "  what the stopped copy brought back is counted, not called checked" "jq -e '.disks[\"$R1\"].units[\"disk3/Filme/Alpha (2001)\"] | .status == \"copied\" and .restored == $A0 + 1 and .missing == 0' $RST && jq -e '.restored == 0 and .unchecked == 1' /tmp/rr4.json && grep -F 'Filme/Alpha (2001) -> disk3: 1 of 1 files restored before the stop' /tmp/restore-test.log"
check "  the next restore from rs1 checks it" "rs $R1 /tmp/rc1 > /tmp/rr5.json && jq -e '.status == \"ok\" and .units == 1 and .done == 1' /tmp/rr5.json && jq -e '.check == 1 and .copy == 0' /tmp/rprep.json && jq -e '.disks[\"$R1\"].units[\"disk3/Filme/Alpha (2001)\"].status == \"checked\"' $RST"
check "finish refused while rs2 still holds a lost file" "$P/scripts/costrel-restore finish 2>/tmp/fin.err; [ \$? = 3 ] && grep -F 'rs2: 1 file still to restore' /tmp/fin.err && [ -e $RST ]"
check "  the refusal in the history, and in the Restore tab with what is left" "j 'costrel_history_load()' | jq -e '.[-1] | .kind == \"finish\" and .status == \"refused\" and (.reason | startswith(\"rs2: 1 file still to restore (\"))' && A GET op=restore | jq -e '.finish.status == \"refused\" and .blockers == [{\"disk\":\"$R2\",\"label\":\"rs2\",\"files\":1,\"bytes\":1,\"unchecked\":0,\"differs\":0}] and ([.disks[] | select(.label == \"rs1\") | .state | .units > 0 and .checked == .units and .unchecked == 0 and .restored > 10][0])'"
check "--user: through /mnt/user/<share>" "rs $R2 /tmp/rc2 --user > /tmp/rr6.json && jq -e '.status == \"ok\" and .restored == 1' /tmp/rr6.json && [ -e /mnt/user/rs/Serien/Andere/o.mkv ] && [ ! -e /mnt/disk3/rs/Serien/Andere ]"
# emhttpd counts the restored files on disk3
sed -i '/^\["disk3"\]/,/^\[/ s/^fsEmpty="yes"/fsEmpty="no"/' /var/local/emhttp/disks.ini
# a file the cold disk lists but no longer has: still to restore
rm -f /mnt/disk3/rs/Serien/Big/e5.mkv /mnt/user/rs/Serien/Big/e5.mkv /tmp/rc1/rs/Serien/Big/e5.mkv
check "finish refused while rs1 still lists a lost file" "$P/scripts/costrel-restore finish 2>/tmp/fin.err; [ \$? = 3 ] && grep -F 'rs1: 1 file still to restore' /tmp/fin.err"
check "finish --force: the new disk3 taken; never backed up and not restored on the re-acquire list" "$P/scripts/costrel-restore finish --force > /tmp/fin.json 2>/tmp/fin.err && jq -e '.status == \"finished\" and .accept == [\"disk3\"] and .never_backed_up == 1 and .not_restored == 1 and (.open | length) == 1' /tmp/fin.json && [ \"\$(cat /boot/config/plugins/costrel/restore/done/*-none.txt)\" = \"\$(printf 'rs/Filme/Neu (2026)/neu.mkv\\nrs/Serien/Big/e5.mkv')\" ]"
check "  the history notes the finished restore" "j 'costrel_history_load()' | jq -e '.[-1] | .kind == \"finish\" and .status == \"finished\" and .disk == \"\" and .never_backed_up == 1 and .not_restored == 1'"
check "  the array check is ok again: backup runs may start" "$CLI array-check | jq -e '.ok' && $CLI inventory-latest | jq -e '.slots.disk3.id == \"QEMU_HARDDISK_STAVEDISK3R1\" and .slots.disk3.files == 10'"
check "  the new disk3 holds a copy of the inventory again" "ls /mnt/disk3/costrel/inventory/ | grep -E '^array-[0-9T]+Z-disk3\.tsv\.gz$'"
check "  the inventory log names the changed slot once" "grep -E 'inventory: new generation \\(disk3 changed\\)\$' /tmp/fin.err"
check "  the restore state is gone, the report kept" "[ ! -e $RST ] && [ ! -e /boot/config/plugins/costrel/restore/state.json ] && jq -e '.plan.mode == \"present\" and .forced and .not_restored == 1 and .slots == [\"disk3\"]' /boot/config/plugins/costrel/restore/done/*[0-9].json"
check "  no restore open any more"        "$CLI restore-check; a=\$?; $P/scripts/costrel-plan; b=\$?; [ \$a = 3 ] && [ \$b = 3 ]"
check "  the Restore tab: no failed disk, the finished restore with its list" "A GET op=restore > /tmp/rv.json; jq -e '(.open | not) and .steps == [] and (.plan.fits | not) and .finish == null and (.done | length) == 1 and .done[0].forced and .done[0].list and .done[0].never == 1 and .done[0].not_restored == 1 and .done[0].slots == [\"disk3\"]' /tmp/rv.json && A GET \"op=reacquire&id=\$(jq -r '.done[0].id' /tmp/rv.json)\" | grep -Fx 'rs/Serien/Big/e5.mkv'"
check "ready: a slot that left the array needs --user" "j 'costrel_restore_ready([\"restore\" => true, \"ok\" => false, \"stage\" => \"slot_gone\", \"problems\" => [[\"code\" => \"slot_gone\", \"slot\" => \"disk5\", \"msg\" => \"x\"]]], [\"md_state\" => \"STARTED\", \"disks\" => []])' | jq -e '.ready and .gone == [\"disk5\"] and .targets == [] and .accept == []'"
check "ready: not formatted yet"          "j 'costrel_restore_ready([\"restore\" => true, \"ok\" => false, \"stage\" => \"replaced_unformatted\", \"problems\" => [[\"code\" => \"replaced_unformatted\", \"slot\" => \"disk3\", \"msg\" => \"x\"]]], [\"md_state\" => \"STARTED\", \"disks\" => []])' | jq -e '(.ready | not) and (.why | test(\"not formatted\"))'"
check "ready: array not started: Unraid's part first" "j 'costrel_restore_ready([\"restore\" => true, \"ok\" => false, \"stage\" => \"disk_missing\", \"problems\" => [[\"code\" => \"disk_missing\", \"slot\" => \"disk3\", \"msg\" => \"x\"]]], [\"md_state\" => \"STOPPED\", \"disks\" => []])' | jq -e '(.ready | not) and (.why | test(\"New Config\"))'"
check "items: a file of a slot that is gone has no target" "j 'costrel_restore_items([\"share\" => \"s\", \"depth\" => 1, \"split\" => []], [\"s/A/a\", \"s/B/b\"], [\"A/a\" => \"disk3\", \"B/b\" => \"disk5\"], [\"disk3\" => \"/mnt/disk3\"], false, [\"A/a\" => 5], [])' | jq -e '(.[0] | keys) == [\"disk3/A\"] and .[1] == {\"disk3\": 5} and .[2] == {\"disk5\": 1}'"
check "  with --user every file goes through /mnt/user" "j 'costrel_restore_items([\"share\" => \"s\", \"depth\" => 1, \"split\" => []], [\"s/A/a\", \"s/B/b\"], [\"A/a\" => \"disk3\", \"B/b\" => \"disk5\"], [\"disk3\" => \"/mnt/disk3\"], true, [], [])' | jq -e '(.[0] | keys) == [\"user/A\", \"user/B\"] and .[2] == []'"
check "  a unit begun on a slot that is no target any more is not handed on" "j 'costrel_restore_items([\"share\" => \"s\", \"depth\" => 1, \"split\" => []], [], [], [\"disk3\" => \"/mnt/disk3\"], false, [], [\"disk3/A\" => [\"unit\" => \"A\", \"target\" => \"disk3\", \"status\" => \"copied\"], \"disk5/B\" => [\"unit\" => \"B\", \"target\" => \"disk5\", \"status\" => \"copying\"], \"user/C\" => [\"unit\" => \"C\", \"target\" => \"user\", \"status\" => \"copied\"]])' | jq -e '(.[0] | keys) == [\"disk3/A\", \"user/C\"]'"
check "logs: sizes and unit names in English (COSTREL-INHALT.txt stays German)" "j '[costrel_size_log(1500000000), costrel_size_log(2000000000000), costrel_size_log(999), costrel_unit_log(\"/\"), costrel_unit_log(\"Filme/\"), costrel_unit_log(\"A\nB\"), costrel_run_human(1500000000)]' | jq -e '. == [\"1.5 GB\", \"2 TB\", \"999 B\", \"(files in the share folder)\", \"Filme/(files)\", \"A\\\\nB\", \"1,50 GB\"]'"
check "space: the files plus 1 GiB must fit" "j '[costrel_restore_space([\"disk3\" => 100], [\"disk3\" => 1073741923]), costrel_restore_space([\"disk3\" => 100], [\"disk3\" => 1073741924]), costrel_restore_space([\"user\" => 1], [])]' | jq -e '.[0][0].need == 100 and .[1] == [] and .[2][0].avail == 0'"

sec "watch: the journal (include/journal.php, pure)"
JC=$(php "$HERE/journal-cases.php")
jc() { jq -e "$1" <<<"$JC"; }
check "format: tab, newline, backslash, not UTF-8 survive; damage refused" "jc '.roundtrip and .truncated and .badcount'"
check "events: a hard link (CREATE only) is written, then deleted" "jc '.events.files.m[\"A/h\"] == [\"d\",107,0,0]'"
check "  a new folder's files are listed (written before its watch)" "jc '.events.files.m[\"C/x\"] == [\"w\",103,3,9] and .events.files.m[\"C/s/y\"] == [\"w\",103,4,8]'"
check "  a renamed folder takes its files along, the move is kept" "jc '(.events.files.m | has(\"B/x\") | not) and .events.moves[0] == [103,\"m\",\"B\",\"C\",true]'"
check "  a renamed file keeps its entry under the new name" "jc '.events.files.m[\"A/b\"] == [\"w\",104,10,100] and (.events.files.m | has(\"A/a\") | not) and .events.moves[1] == [104,\"m\",\"A/a\",\"A/b\",false]'"
check "  renamed over a deleted name: not deleted any more" "jc '(.events.files.m | has(\"D/old\") | not) and .events.moves[2] == [106,\"m\",\"D/tmp\",\"D/old\",false]'"
check "  a folder moved out of the share: everything below it went" "jc '.events.moves[3] == [108,\"m\",\"E\",\"\",true]'"
check "  moved in from outside: written (stat)" "jc '.events.files.m[\"F/f\"] == [\"w\",109,30,300]'"
check "  moved to another source: gone here, written there" "jc '.events.files.m[\"G/g\"][0] == \"d\" and .events.files.n[\"G/g\"] == [\"w\",110,40,400]'"
check "  a MOVED_FROM without its pair: deleted; other shares ignored" "jc '.events.files.m[\"H/h\"][0] == \"d\" and (.events.hold | length) == 0 and (.events.files | has(\"other\") | not)'"
check "  queue overflow: complete only from then on" "jc '.events.since == 121 and .events.why == \"overflow\" and (.events.msgs | length) == 1'"
check "a new folder listed again: the final size, unchanged entries kept" "jc '.relist.changed == [true,false] and .relist.files[\"N/a\"] == [\"w\",50,5242880,9] and .relist.files[\"N/b\"] == [\"w\",5,3,8] and .relist.files[\"N/c\"] == [\"w\",50,1,1]'"
check "resolve: moves after the scan, deletion, moved out" "jc '.resolve[0][0] == \"New/b\" and .resolve[0][2] == false and .resolve[1][2] and .resolve[2][2] and .resolve[3] == [\"Early/e\",null,false] and .resolve[4] == [\"New/d\",null,false] and .resolve[5] == [\"Old/a\",null,false]'"
check "prune: old entries and shares that are no sources go" "jc '.prune.files == {\"m\":{\"b\":[\"d\",30,0,0]}} and .prune.moves == [[30,\"m\",\"y\",\"z\",true]]'"
check "  kept from the oldest of: every scan, every complete run (never-run and retired disks do not hold it)" "jc '.keep_after == 3000'"
check "units only the journal knows, sizes in 4 KiB blocks" "jc '.units == {\"Filme/Neu\":{\"used\":12288,\"last\":9}}'"
check "pending: after the last complete run, per assigned disk" "jc '.pending.disks[0] | .new == 1 and .changed == 3 and .bytes == 710 and .busy == 1 and .complete and ([.units[].unit] == [\"A\",\"M\",\"Q\",\"R\",\"S\"]) and .units[0].moved == 1'"
check "  a unit placed after the run is new, with its whole size" "jc '.pending.disks[0].units[1] | .kind == \"new\" and .bytes == 700'"
check "  still being written: busy, not counted" "jc '.pending.disks[0].units[2] | .busy and .unit == \"Q\"'"
check "  never run: everything; complete only with the watcher since before the run" "jc '.pending.disks[1].never and (.pending.disks[1].complete | not) and (.pending_late | not) and (.pending_off | not)'"
check "  unassigned and planned units listed apart" "jc '[.pending.unassigned[] | [.unit, .planned]] == [[\"N\",\"\"],[\"P\",\"m3\"]]'"
check "plan: moved and present, deleted, changed after the scan, came after the scan" "jc '.plan.rep | .lost.files == 5 and .deleted == 1 and .after == {\"files\":1,\"bytes\":4} and .unclear.files == 1 and .none.files == 0'"
check "  restored from the cold disk under the names it has" "jc '.plan.lists == {\"kkkkkk\":{\"m/Keep/k\":\"disk3\",\"m/Neu/n\":\"\",\"m/R/r\":\"disk3\",\"m/X/x\":\"disk3\"}} and .plan.rep.cold[0].changed == 0 and .plan.journal.complete'"
check "  slots mode: what came after is only counted; re-acquire under the current name" "jc '.plan_slots.rep.after.files == 2 and .plan_slots.rep.deleted == 1 and .plan_slots.lists.none == {\"m/Moved/c\":\"\"}'"
check "  without the journal as before" "jc '.plan_nojournal.files == 6'"
check "restore: what came after goes to the only failed slot" "jc '(.restore_one[0] | keys) == [\"disk3/Neu\",\"disk3/X\"] and .restore_one[2] == []'"
check "  with two failed slots only through /mnt/user" "jc '.restore_two[0] == [] and .restore_two[2] == {\"\":1}'"

sec "renames: journal, assignment, run, plan (pure)"
NC=$(php "$HERE/rename-cases.php")
nk() { jq -e "$1" <<<"$NC"; }
check "forward: folder, file and parent moves in order" "nk '.fwd[0:3] == [\"Movies/B/y.mkv\",\"Movies/B/z.mkv\",\"Movies/B\"]'"
check "  out of the share: null; a prefix is not a folder; a file move never takes a folder" "nk '.fwd[3:] == [null,\"Filmeabc/q\",\"F/x\"]'"
check "  moves of one share from a time on (inclusive)" "nk '.moves_after == [7]'"
check "assignment: renames the journal shows (folder, parent, loose files)" "nk '.ren_journal == {\"Filme/A\":\"Movies/A\",\"Filme/\":\"Movies/\",\"Serien/S\":\"Serien/S2\"}'"
check "  not: moved deeper, moved out, still there, onto a unit with an entry" "nk '.ren_journal | (has(\"Serien/T\") or has(\"Serien/U\") or has(\"Serien/Hier\") or has(\"Serien/Z\")) | not'"
check "  without the journal: every file of the cold copy, same name, size, mtime" "nk '.ren_same == {\"Filme/Alt\":\"Filme/Neu\"} and .ren_same_taken == []'"
check "  a split unit stays split under its new name" "nk '.split_follow == [[\"Serien/Y\"],[\"Serien/X\"]]'"
check "the entry follows; each disk with a copy notes the old name" "nk '.follow.A2 == \"dddddd {\\\"dddddd\\\":\\\"A\\\"}\" and .follow.M2 == \"eeeeee<dddddd {\\\"eeeeee\\\":\\\"M\\\",\\\"dddddd\\\":\\\"M\\\"}\" and .follow.P2 == \"pppppp\"'"
check "  renamed twice: the old name on the disk stays; back to it: no mark" "nk '.follow.C2 == \"dddddd {\\\"dddddd\\\":\\\"C0\\\"}\" and .follow.R0 == \"dddddd\"'"
check "  a vanished unit renamed: present again; onto an entry: not" "nk '.follow.G2 == \"dddddd {\\\"dddddd\\\":\\\"G\\\"}\" and .follow.X == \"dddddd gone\" and .follow.Y == \"eeeeee\" and (.follow_report | map(.from) == [\"A\",\"M\",\"P\",\"C\",\"R\",\"G\"])'"
check "  a mark only while that disk holds the copy" "nk '.marks_kept.B == \"eeeeee {\\\"eeeeee\\\":\\\"B1\\\"}\"'"
check "run: renames by mark (folder, loose files) and by the journal (names with tab, newline, dash)" "nk '.run_ops == [[\"F/A/1.mkv\",\"F/A2/1.mkv\"],[\"F/A/s/2.mkv\",\"F/A2/s/2.mkv\"],[\"H/lose.nfo\",\"G/lose.nfo\"],[\"F/K/a\",\"F/K/b\"],[\"F/K/-x\\ty\",\"F/K/neu\\nz\"],[\"F/Older/o\",\"F/Old/o\"]]'"
check "  onto a taken name: a recognised move (exempt); to another disk: held; out of the share: neither" "nk '.run_exempt == [\"F/K/t2\"] and .run_away == {\"F/L/l\":\"F/Away/l\"}'"
check "  the plan sees the disk after the renames: a renamed unit is not new" "nk '.plan_copy == [\"F/:first\",\"F/A2\",\"F/K\",\"F/L\",\"G/\"] and .plan_unknown == [\"F/Gone\"]'"
check "  brake: recognised moves do not count" "nk '.brake_moved.lost_files == 1 and .brake_moved.moved_files == 2'"
check "  commit: the plan's marks go, one set meanwhile stays; nothing without the renames" "nk '.commit_marks == {\"F/A2\":null,\"G/\":null,\"F/L\":{\"dddddd\":\"F/L0\"},\"F/Old\":null} and .commit_kept'"
check "held: kept until the other disk has it (protected), then a recognised move; gone from the array: a deletion" "nk '.held_exempt == [\"F/K/a\"] and (.held | has(\"F/K/a\")) and (.held | has(\"F/K/c\") | not) and .held_count == 5'"
check "  held across runs, followed through later moves; moved back: no longer held" "nk '.held[\"F/K/d\"] == [\"F/Away/d\",5] and .held[\"F/K/keep\"] == [\"F/Away/old2b\",7] and (.held | has(\"F/K/back\") | not)'"
check "  rsync rules per item (wildcards escaped, loose units too); a unit holding one is not deleted" "nk '.held_protect == {\"F/K\":[\"[REC] *x?\\n\",\"d\",\"keep\"],\"F/\":[\"lose\"]} and .held_keep == [\"F/G:held\"] and .held_delete == [] and .held_rules == \"P /a\\u0000P /\\\\[REC] \\\\*x\\\\?\\u0000P /b\\\\c\\u0000\"'"
check "  the list survives the flash format (newline in a name)" "nk '.held_roundtrip == {\"F/K/a\":[\"F/Away/a\",8],\"F/K/x\\ny\":[\"F/Away/x\",9]}'"
check "  the plan finds it on the old disk under its old name" "nk '.plan_held == {\"kkkkkk\":{\"m/Alt/f\":\"disk3\"}}'"
check "fast run only with a complete journal, not after 4 fast runs (every 5th full), not when asked" "nk '.mode == [\"fast\",\"fast\",\"one run in 5 compares every unit\",\"full\",\"full\",\"no complete run yet\",\"requested\",\"full\"]'"
check "  touched: written, deleted, both ends of a move - after the last complete run, this share" "nk '.touched == [\"F/W\",\"F/D\",\"F/A\",\"F/B\"]'"
check "  compared: touched, new here, moving here, assigned after the last run, rename target and mark, a held file leaving; the rest left alone" "nk '.fast_mode == \"fast\" and .fast_copy == [\"F/H\",\"F/In\",\"F/Late\",\"F/Mk\",\"F/New\",\"F/R2\",\"F/W\"] and .fast_skipped == 1 and .full_copy == 8'"
check "plan: found under the old name the cold disk has, restored there" "nk '.plan_old_name == {\"lists\":{\"kkkkkk\":{\"m/Alt/a\":\"disk3\",\"m/Zwei/b\":\"disk3\"}},\"ok\":2,\"none\":0}'"
check "  restored under the old name: not lost any more" "nk '.plan_restored_old_name == 0'"

sec "watch: costrel-inotify (the event source)"
IN=/tmp/ino; rm -rf $IN /tmp/ino-out /tmp/ino2; mkdir -p $IN/a /tmp/ino-out /tmp/ino2/x
$P/scripts/costrel-inotify $IN > /tmp/ino.ev 2>/tmp/ino.err & IP=$!
for k in $(seq 1 40); do grep -F 'Watches established.' /tmp/ino.err >/dev/null && break; sleep 0.1; done
# the folders first: a file closed before its new folder is watched has no event of its own (the
# reader lists new folders again for that; this checks the raw events)
mkdir -p $IN/b/c; sleep 0.3; printf x > "$IN/b/c/f"$'\t'"g"
sleep 0.3; mv $IN/b $IN/B2; printf y > $IN/B2/c/h
sleep 0.3; mv $IN/B2/c /tmp/ino-out/c; sleep 1; printf z > /tmp/ino-out/c/i
mv /tmp/ino-out/c $IN/back; sleep 0.3; printf w > $IN/back/j; ln $IN/back/j $IN/back/k; rm $IN/a -r
sleep 0.5; kill $IP; wait $IP 2>/dev/null
ino() { tr '\0' '\n' < /tmp/ino.ev | paste - - - | grep -F -x -- "$1"; }
check "a new folder is watched with its subfolders" "ino \$'CLOSE_WRITE,CLOSE\t0\t$IN/b/c/f\tg'"
check "  a renamed folder: one cookie, events under the new name" "c=\$(tr '\0' '\n' < /tmp/ino.ev | paste - - - | awk -F'\t' '\$1 == \"MOVED_FROM,ISDIR\" && \$3 == \"$IN/b\" {print \$2}') && [ \"\$c\" != 0 ] && ino \"MOVED_TO,ISDIR	\$c	$IN/B2\" && ino \$'CLOSE_WRITE,CLOSE\t0\t$IN/B2/c/h'"
check "  moved out: no events from there any more" "! tr '\0' '\n' < /tmp/ino.ev | grep -F /tmp/ino-out && ! tr '\0' '\n' < /tmp/ino.ev | grep -E '/c/i\$'"
check "  moved in: watched again, a hard link is a CREATE" "tr '\0' '\n' < /tmp/ino.ev | paste - - - | grep -E -x \$'MOVED_TO,ISDIR\t[0-9]+\t$IN/back' && ino \$'CLOSE_WRITE,CLOSE\t0\t$IN/back/j' && ino \$'CREATE\t0\t$IN/back/k' && ino \$'DELETE,ISDIR\t0\t$IN/a'"
$P/scripts/costrel-inotify /tmp/ino2 > /dev/null 2>/tmp/ino2.err & IP=$!
for k in $(seq 1 40); do grep -F 'Watches established.' /tmp/ino2.err >/dev/null && break; sleep 0.1; done
rm -rf /tmp/ino2
check "  every watched folder gone (array stop): it ends with 0" "for k in \$(seq 1 30); do kill -0 $IP 2>/dev/null || break; sleep 0.1; done; ! kill -0 $IP 2>/dev/null && wait $IP"
check "  a folder that is not there: refused" "! $P/scripts/costrel-inotify /tmp/nicht-da 2>/dev/null"

sec "watch: inotify on /mnt/user/<share> (scripts/costrel-watch, scripts/costrel-inotify)"
# a fresh state: source wt (depth 2) on disk1, cold disk wt1 a plain directory backed up by a real run
rm -rf /boot/config/plugins/costrel /var/local/costrel /mnt/disk[1-4]/costrel /mnt/disk[1-4]/wt /mnt/user/wt /tmp/wc1 /tmp/wsrc
cp "$U/1-normal/"*.ini /var/local/emhttp/
mw() { mkdir -p "$(dirname "/mnt/disk1/wt/$1")" && printf '%s' "$2" > "/mnt/disk1/wt/$1"; }
mw "Filme/Alt (2001)/alt.mkv" alt
mw "Filme/Bleibt (2002)/b.mkv" bleibt
mw "Filme/Bleibt (2002)/weg.nfo" weg
cp -a /mnt/disk1/wt /mnt/user/wt
WSD=$($CLI source-add wt 2)
$CLI disk-plan wt wt1 2GB >/dev/null && $CLI disk-register wt1 WTSERIAL1 0b1e5c2a-1111-4222-8333-000000000021 1900000000
W1=$($CLI disk-list | jq -r 'to_entries[] | select(.value.label=="wt1") | .key')
check "the inventory knows wt"            "$P/scripts/costrel-inventory --all && $CLI inventory-latest | jq -e '.slots.disk1.files == 3'"
php "$HERE/run-setup.php" "$WSD" "$W1" "$W1" >/dev/null
check "a run of wt1 is the baseline of what is pending" "rr $W1 /tmp/wc1 | jq -e '.status == \"ok\"' && $CLI disk-list | jq -e --arg d $W1 '.[\$d].last_run.synced > 0 and .[\$d].last_run.synced == .[\$d].last_run.started'"
printf "WATCH_QUIET_MIN='0'\nBRAKE_FILES_PCT='100'\nBRAKE_BYTES_PCT='100'\n" > /boot/config/plugins/costrel/costrel.cfg
export COSTREL_WATCH_TICK=1
sed -i '/^\["disk1"\]/,/^\[/ s/^spundown="0"/spundown="1"/' /var/local/emhttp/disks.ini
check "not started while a disk with source files sleeps (A10)" "$P/scripts/costrel-watch start 2>/tmp/w.err; [ \$? = 3 ] && grep -F 'disk1 asleep' /tmp/w.err && [ ! -e /var/local/costrel/watch/daemon.pid ]"
check "  a disk without source files may sleep" "sed -i '/^\[\"disk1\"\]/,/^\[/ s/^spundown=\"1\"/spundown=\"0\"/; /^\[\"disk2\"\]/,/^\[/ s/^spundown=\"0\"/spundown=\"1\"/' /var/local/emhttp/disks.ini && $CLI watch-check | jq -e '.ok and .roots == {\"wt\":\"/mnt/user/wt\"} and .watches == 4'"
check "started: the watches are set, the journal complete from now" "$P/scripts/costrel-watch start > /tmp/ws.json 2>/tmp/w.err && jq -e '.running and .started > 0 and .since == .started' /tmp/ws.json"
check "  started twice: one watcher" "$P/scripts/costrel-watch start >/dev/null 2>&1 && [ \$(pgrep -c -f 'costrel-watch _daemon') = 1 ] && [ \$(pgrep -c -f 'scripts/costrel-inotify') = 1 ]"
check "  not complete for wt1: its run was before the watcher" "$CLI watch-status | jq -e '(.disks[0].complete | not) and .disks[0].never == false'"
sleep 1
WT=/mnt/user/wt
mkdir -p "$WT/Filme/Neu „x“ (2026)"; printf neu > "$WT/Filme/Neu „x“ (2026)/a"$'\t'"b \$x.mkv"
mkdir -p /tmp/wsrc/Kopie/sub; printf 1 > /tmp/wsrc/Kopie/k1.mkv; printf 22 > /tmp/wsrc/Kopie/sub/k2.mkv; cp -r /tmp/wsrc/Kopie "$WT/Filme/Kopie (2003)"
mv "$WT/Filme/Alt (2001)" "$WT/Filme/Alt neu (2001)"
rm "$WT/Filme/Bleibt (2002)/weg.nfo"
ln "$WT/Filme/Bleibt (2002)/b.mkv" "$WT/Filme/Bleibt (2002)/link.mkv"
for k in $(seq 1 40); do [ "$($CLI watch-status | jq '.paths')" -ge 5 ] && break; sleep 0.25; done
check "journal: new, copied, renamed, deleted, hard-linked" "\$CLI watch-status | jq -e '.paths == 5 and .moves == 1' && grep -F 'Filme/Neu „x“ (2026)/a\\tb \$x.mkv' /var/local/costrel/watch/journal.tsv && grep -F 'Filme/Kopie (2003)/sub/k2.mkv' /var/local/costrel/watch/journal.tsv && grep -P '^d\t[0-9]+\twt\tFilme/Bleibt \(2002\)/weg.nfo$' /var/local/costrel/watch/journal.tsv && grep -P '^m\t[0-9]+\twt\tFilme/Alt \(2001\)\tFilme/Alt neu \(2001\)\t1$' /var/local/costrel/watch/journal.tsv"

for k in $(seq 1 40); do jq -e --arg s "$WSD" '.sources[$s].units | has("Filme/Kopie (2003)") and has("Filme/Neu „x“ (2026)")' /boot/config/plugins/costrel/assign.json >/dev/null 2>&1 && break; sleep 0.25; done
check "new units get their cold disk at once" "jq -e --arg s $WSD --arg d $W1 '.sources[\$s].units[\"Filme/Kopie (2003)\"].disk == \$d and .sources[\$s].units[\"Filme/Neu „x“ (2026)\"].disk == \$d' /boot/config/plugins/costrel/assign.json && grep -F 'assign: wt: Filme/Kopie (2003) -> wt1' /var/log/costrel/watch.log"
check "pending on wt1: 2 new, 2 changed, the bytes of what was written" "$CLI watch-status | jq -e '.disks[0] | .new == 2 and .changed == 2 and .bytes == 12 and ([.units[] | select(.unit == \"Filme/Alt neu (2001)\") | .moved] == [1])'"
check "the renamed unit keeps its cold disk; wt1 still has the old name" "jq -e --arg s $WSD --arg d $W1 '.sources[\$s].units | (has(\"Filme/Alt (2001)\") | not) and .[\"Filme/Alt neu (2001)\"].disk == \$d and .[\"Filme/Alt neu (2001)\"].renamed[\$d] == \"Filme/Alt (2001)\"' /boot/config/plugins/costrel/assign.json && grep -F 'assign: wt: Filme/Alt (2001) renamed to Filme/Alt neu (2001) (journal)' /var/log/costrel/watch.log"
check "stopped: the journal on the flash, nothing left running" "$P/scripts/costrel-watch stop | jq -e '.status == \"stopped\"' && [ -s /boot/config/plugins/costrel/journal.gz ] && ! pgrep -f scripts/costrel-inotify && ! pgrep -f 'costrel-watch _daemon' && [ ! -e /var/local/costrel/watch/fifo ] && zcat /boot/config/plugins/costrel/journal.gz | grep -F 'Kopie (2003)/sub/k2.mkv'"
check "  status: not running, why stopped" "$CLI watch-status | jq -e '(.running | not) and .why == \"stopped\" and .stopped > 0 and (.disks[0].complete | not)'"
check "  after a reboot the journal comes from the flash" "rm -f /var/local/costrel/watch/journal.tsv && $CLI watch-status | jq -e '.paths == 5'"
S0=$(zcat /boot/config/plugins/costrel/journal.gz | sed -n '2s/^#meta //p' | jq .since)
sleep 1
check "started again: complete only from the new start" "$P/scripts/costrel-watch start > /tmp/ws2.json 2>/dev/null && jq -e --argjson s $S0 '.running and .since > \$s and .paths == 5' /tmp/ws2.json"
# the reader alone, fed by hand: a folder created, its file written on after inotify last
# reported anything (no CLOSE_WRITE) - listing the folder again finds the final size
check "  stop before the reader test"    "$P/scripts/costrel-watch stop >/dev/null"
mkdir -p "$WT/Serien/Race"; printf 1 > "$WT/Serien/Race/r.mkv"
rm -f /tmp/rf /tmp/rf.err; mkfifo /tmp/rf; echo 'Watches established.' > /tmp/rf.err
( printf '%s\0%s\0%s\0' CREATE,ISDIR 0 "$WT/Serien/Race"; sleep 1; printf 22222 >> "$WT/Serien/Race/r.mkv"; sleep 4 ) > /tmp/rf &
check "a new folder is listed again until it stays the same" "COSTREL_WATCH_TICK=1 $CLI watch-journal /tmp/rf.err < /tmp/rf 2>/dev/null && grep -P '^w\t[0-9]+\twt\tSerien/Race/r.mkv\t6\t' /var/local/costrel/watch/journal.tsv"
rm -f /tmp/rf /tmp/rf.err
# the reader writes the journal once a minute; a run or an assignment asks it to write at once
mkfifo /tmp/rf; echo 'Watches established.' > /tmp/rf.err
( sleep 2; printf '%s\0%s\0%s\0%s\0%s\0%s\0' MOVED_FROM,ISDIR 77 "$WT/Tmp/Fl1" MOVED_TO,ISDIR 77 "$WT/Tmp/Fl2"; sleep 5 ) > /tmp/rf &
COSTREL_WATCH_TICK=60 $CLI watch-journal /tmp/rf.err < /tmp/rf 2>/dev/null &
RJ=$!
check "asked, the reader writes the journal at once, not after its minute" "sleep 3.5; ! grep -F 'Tmp/Fl2' /var/local/costrel/watch/journal.tsv && t0=\$(date +%s) && $CLI watch-flush && [ \$((\$(date +%s) - t0)) -le 3 ] && grep -P '^m\t[0-9]+\twt\tTmp/Fl1\tTmp/Fl2\t1$' /var/local/costrel/watch/journal.tsv && [ ! -e /var/local/costrel/watch/flush.req ]"
check "  without a reader nothing to wait for" "wait $RJ; [ ! -e /var/local/costrel/watch/reader.pid ] && t0=\$(date +%s) && $CLI watch-flush && [ \$((\$(date +%s) - t0)) -le 1 ]"
rm -f /tmp/rf /tmp/rf.err
check "  started again"                  "$P/scripts/costrel-watch start >/dev/null 2>&1"
check "a run after the start renames on wt1 (no copy): up to date and complete" "rr $W1 /tmp/wc1 | jq -e '.status == \"ok\" and .renamed == 1 and .vanished == 0' && [ -e '/tmp/wc1/wt/Filme/Alt neu (2001)/alt.mkv' ] && [ ! -e '/tmp/wc1/wt/Filme/Alt (2001)' ] && $CLI watch-status | jq -e '.disks[0] | .complete and .new == 0 and .changed == 0 and .units == []'"
check "  the old name is gone from the assignment" "jq -e --arg s $WSD '.sources[\$s].units[\"Filme/Alt neu (2001)\"] | has(\"renamed\") | not' /boot/config/plugins/costrel/assign.json && $CLI disk-list | jq -e --arg d $W1 '.[\$d].last_run.renamed_at == .[\$d].last_run.started'"
# fast run: the journal is complete since wt1's last run - only the touched unit is compared
printf neu2 > "$WT/Filme/Bleibt (2002)/neu2.mkv"
check "fast run: only the unit the journal saw a change in is compared" "$CLI watch-flush && rr $W1 /tmp/wc1 > /tmp/wf.json; jq -e '.status == \"ok\" and .mode == \"fast\" and .units == 1 and .skipped >= 2' /tmp/wf.json && [ -e '/tmp/wc1/wt/Filme/Bleibt (2002)/neu2.mkv' ] && grep -F 'fast run: 1 units compared' /tmp/run-test.log && $CLI disk-list | jq -e --arg d $W1 '.[\$d].last_run.fast_runs == 1 and .[\$d].last_run.mode == \"fast\"'"
check "  nothing touched: nothing compared, still complete" "rr $W1 /tmp/wc1 | jq -e '.status == \"ok\" and .mode == \"fast\" and .units == 0' && $CLI watch-status | jq -e '.disks[0].complete'"
check "  --full compares every unit and starts the count again" "RUN_FULL=1 rr $W1 /tmp/wc1 | jq -e '.mode == \"full\" and .skipped == 0 and .units >= 3' && grep -F 'full run: every unit compared (requested)' /tmp/run-test.log && $CLI disk-list | jq -e --arg d $W1 '.[\$d].last_run.fast_runs == 0'"
check "  one run in RUN_FULL_EVERY is full" "printf \"RUN_FULL_EVERY='2'\nWATCH_QUIET_MIN='0'\nBRAKE_FILES_PCT='100'\nBRAKE_BYTES_PCT='100'\n\" > /boot/config/plugins/costrel/costrel.cfg && rr $W1 /tmp/wc1 | jq -e '.mode == \"fast\"' && rr $W1 /tmp/wc1 | jq -e '.mode == \"full\"' && grep -F 'one run in 2 compares every unit' /tmp/run-test.log"
printf "WATCH_QUIET_MIN='0'\nBRAKE_FILES_PCT='100'\nBRAKE_BYTES_PCT='100'\n" > /boot/config/plugins/costrel/costrel.cfg
sed -i 's/^mdState=.*/mdState="STOPPED"/' /var/local/emhttp/var.ini
check "the array stops: the watcher ends by itself, the journal on the flash" "for k in \$(seq 1 40); do pgrep -f 'costrel-watch _daemon' >/dev/null || break; sleep 0.25; done; ! pgrep -f scripts/costrel-inotify && ! pgrep -f 'costrel-watch _daemon' && $CLI watch-status | jq -e '(.running | not) and .why == \"array\"' && zcat /boot/config/plugins/costrel/journal.gz | sed -n 2p | grep -F '\"why\":\"array\"' && grep -F 'the array stops: the watcher ends' /var/log/costrel/watch.log"
check "  not started while the array is stopped" "$P/scripts/costrel-watch start 2>/tmp/w.err; [ \$? = 3 ] && grep -F 'the array is not started' /tmp/w.err"
cp "$U/1-normal/var.ini" /var/local/emhttp/
check "event disks_mounted: the watcher starts in the background" "$P/event/disks_mounted && for k in \$(seq 1 40); do $CLI watch-status | jq -e '.running and .started > 0' >/dev/null && break; sleep 0.25; done; $CLI watch-status | jq -e '.running and .why == \"start\"'"
check "event unmounting_disks: it stops (the journal to the flash)" "$P/event/unmounting_disks && ! pgrep -f scripts/costrel-inotify && ! pgrep -f 'costrel-watch _daemon' && $CLI watch-status | jq -e '.why == \"stopped\"'"
cp "$U/1-normal/disks.ini" /var/local/emhttp/
mkdir -p /mnt/disk2/costrel/inventory && printf x > /mnt/disk2/costrel/inventory/array-20991231T000000Z-disk2.tsv.gz
check "the inventory unasked (watcher): no sleeping disk is read, asked: every mounted one" "j 'count(costrel_inv_candidates(null, false))' > /tmp/c0 && sed -i '/^\\[\"disk2\"\\]/,/^\\[/ s/^spundown=.*/spundown=\"1\"/' /var/local/emhttp/disks.ini && [ \$(j 'count(costrel_inv_candidates(null, false))') -lt \$(cat /tmp/c0) ] && [ \$(j 'count(costrel_inv_candidates(null, true))') = \$(cat /tmp/c0) ]"
rm -f /mnt/disk2/costrel/inventory/array-20991231T000000Z-disk2.tsv.gz; cp "$U/1-normal/disks.ini" /var/local/emhttp/
check "  the mount id of /mnt/user from mountinfo" "printf '36 25 0:32 / /mnt/user rw - fuse.shfs shfs rw\\n' > /tmp/mi && j 'costrel_watch_mount(\"/tmp/mi\")' | jq -e '. == \"36\"'"
# a failed assignment of new units is tried again (the lock file a directory: "the assignment is locked")
PLG=/boot/config/plugins/costrel
rm -f $PLG/.assign.lock; mkdir $PLG/.assign.lock
mkdir -p "$WT/Filme/Später (2027)"; printf s > "$WT/Filme/Später (2027)/s.mkv"
rm -f /tmp/rf /tmp/rf.err; mkfifo /tmp/rf; echo 'Watches established.' > /tmp/rf.err
( printf '%s\0%s\0%s\0' CREATE,ISDIR 0 "$WT/Filme/Später (2027)"; sleep 3; rmdir $PLG/.assign.lock; sleep 5 ) > /tmp/rf &
check "the watcher tries a failed assignment of new units again" "COSTREL_WATCH_TICK=1 COSTREL_WATCH_ASSIGN_RETRY=2 $CLI watch-journal /tmp/rf.err < /tmp/rf 2>/tmp/wr.err; grep -F 'assignment: the assignment is locked' /tmp/wr.err && jq -e --arg s $WSD --arg d $W1 '.sources[\$s].units[\"Filme/Später (2027)\"].disk == \$d' $PLG/assign.json"
rm -f /tmp/rf /tmp/rf.err; rmdir $PLG/.assign.lock 2>/dev/null
unset COSTREL_WATCH_TICK
check "  a unit tried once is tried again once it was placed and comes back unplaced" "j '(function () { \$t = []; \$a = costrel_watch_due([\"s\\0A\" => true], \$t); \$t += \$a; \$b = costrel_watch_due([\"s\\0A\" => true], \$t); \$c = costrel_watch_due([], \$t); \$d = costrel_watch_due([\"s\\0A\" => true], \$t); return [count(\$a), count(\$b), count(\$t), count(\$d)]; })()' | jq -e '. == [1, 0, 0, 1]'"

sec "renames: real runs into directories (journal, assignment, brake)"
# a fresh state: source rn (depth 2) on disk1, cold disks rn1 and rn2 as plain directories
rm -rf /boot/config/plugins/costrel /var/local/costrel /mnt/disk[1-4]/costrel /mnt/disk[1-4]/rn /mnt/user/rn /tmp/rc1 /tmp/rc2
cp "$U/1-normal/"*.ini /var/local/emhttp/
mkdir -p /tmp/rc1 /tmp/rc2
# rn: on disk1 (the inventory) and in /mnt/user (the runs) alike
rnw() { for r in /mnt/disk1/rn /mnt/user/rn; do mkdir -p "$(dirname "$r/$1")" && printf '%s' "$2" > "$r/$1" && touch -d '2020-01-01 12:00' "$r/$1"; done; }
rnmv() { for r in /mnt/disk1/rn /mnt/user/rn; do mkdir -p "$(dirname "$r/$2")" && mv -T "$r/$1" "$r/$2"; done; }
rnw "Filme/Alt (2001)/alt.mkv" alt
rnw "Filme/Alt (2001)/sub/s.nfo" s
rnw $'Filme/-Dash\tTab (2002)/d.mkv' d
rnw "Filme/lose.nfo" n
for k in 01 02 03 04 05 06 07 08 09 10; do rnw "Serien/Show/S01E$k.mkv" "e$k"; done
rnw "Serien/Zwei/z.mkv" z
rnw $'Serien/Show/[REC] *x?\n.nfo' r
NS=$($CLI source-add rn 2)
$CLI disk-plan rn rn1 2GB >/dev/null && $CLI disk-register rn1 RNSERIAL1 0b1e5c2a-1111-4222-8333-000000000031 1900000000
$CLI disk-plan rn rn2 2GB >/dev/null && $CLI disk-register rn2 RNSERIAL2 0b1e5c2a-1111-4222-8333-000000000032 1900000000
N1=$($CLI disk-list | jq -r 'to_entries[] | select(.value.label=="rn1") | .key')
N2=$($CLI disk-list | jq -r 'to_entries[] | select(.value.label=="rn2") | .key')
$P/scripts/costrel-inventory --all >/dev/null 2>&1
php "$HERE/run-setup.php" "$NS" "$N1" "$N2" "Serien/Zwei" >/dev/null
printf "BRAKE_FILES_PCT='2'\nBRAKE_BYTES_PCT='5'\n" > /boot/config/plugins/costrel/costrel.cfg
nasg() { jq -c --arg s "$NS" --arg u "$1" '.sources[$s].units[$u] | {disk, renamed}' /boot/config/plugins/costrel/assign.json; }
ino() { stat -c %i -- "$1"; }
check "baseline: rn1 and rn2 backed up" "rr $N1 /tmp/rc1 | jq -e '.status == \"ok\" and .files == 15' && rr $N2 /tmp/rc2 | jq -e '.status == \"ok\" and .files == 1'"
I_ALT=$(ino "/tmp/rc1/rn/Filme/Alt (2001)/alt.mkv"); I_E1=$(ino /tmp/rc1/rn/Serien/Show/S01E01.mkv)
# the journal saw: a unit folder renamed, an episode renamed, one moved into a unit of rn2, a name with tab -> newline
rnmv "Filme/Alt (2001)" "Filme/Alt neu (2001)";            php "$HERE/journal-add.php" rn "Filme/Alt (2001)" "Filme/Alt neu (2001)" 1
rnmv "Serien/Show/S01E01.mkv" "Serien/Show/Show - S01E01.mkv"; php "$HERE/journal-add.php" rn "Serien/Show/S01E01.mkv" "Serien/Show/Show - S01E01.mkv" 0
rnmv "Serien/Show/S01E02.mkv" "Serien/Zwei/S01E02.mkv";       php "$HERE/journal-add.php" rn "Serien/Show/S01E02.mkv" "Serien/Zwei/S01E02.mkv" 0
rnmv $'Serien/Show/[REC] *x?\n.nfo' $'Serien/Zwei/[REC] *x?\n.nfo'; php "$HERE/journal-add.php" rn $'Serien/Show/[REC] *x?\n.nfo' $'Serien/Zwei/[REC] *x?\n.nfo' 0
rnmv $'Filme/-Dash\tTab (2002)/d.mkv' $'Filme/-Dash\tTab (2002)/d\nneu.mkv'; php "$HERE/journal-add.php" rn $'Filme/-Dash\tTab (2002)/d.mkv' $'Filme/-Dash\tTab (2002)/d\nneu.mkv' 0
check "the assignment follows the renamed unit at once (journal, no new inventory)" "$P/scripts/costrel-assign >/dev/null 2>&1; [ \"\$(nasg 'Filme/Alt neu (2001)')\" = '{\"disk\":\"$N1\",\"renamed\":{\"$N1\":\"Filme/Alt (2001)\"}}' ] && [ \"\$(nasg 'Filme/Alt (2001)')\" = '{\"disk\":null,\"renamed\":null}' ]"
check "rn1 renames instead of copying; what moved to rn2 stays here until rn2 has it" "rr $N1 /tmp/rc1 > /tmp/n1.json && jq -e '.status == \"ok\" and .renamed == 4 and .held == 2 and .moved == 0 and .brake == \"ok\"' /tmp/n1.json && [ -e /tmp/rc1/rn/Serien/Show/S01E02.mkv ] && [ -e \$'/tmp/rc1/rn/Serien/Show/[REC] *x?\\n.nfo' ] && grep -F '2 files moved to a unit of another disk are kept here until that disk has them' /tmp/run-test.log && [ \$(tr -cd '\\0' < /boot/config/plugins/costrel/inventory/cold/$N1.held0 | wc -c) = 6 ] && grep -F 'files on the disk, 4 to rename' /tmp/run-test.log && grep -F 'run: 4 files renamed on the disk instead of copied again' /tmp/run-test.log"
check "  the same files (inodes), under the new names" "[ \$(ino '/tmp/rc1/rn/Filme/Alt neu (2001)/alt.mkv') = $I_ALT ] && [ \$(ino '/tmp/rc1/rn/Serien/Show/Show - S01E01.mkv') = $I_E1 ] && [ ! -e '/tmp/rc1/rn/Filme/Alt (2001)' ]"
check "  the disk equals the source (tab, newline, dash), but for the held files" "diff -r /mnt/user/rn/Filme /tmp/rc1/rn/Filme && diff -r -x S01E02.mkv -x '\\[REC\\]*' /mnt/user/rn/Serien/Show /tmp/rc1/rn/Serien/Show"
check "  the verify counts no held file as pending" "vv $N1 /tmp/rc1 --restart | jq -e '.status == \"ok\" and .pending == 0 and .differs == 0'"
check "  the mark is gone, the renames are noted" "[ \"\$(nasg 'Filme/Alt neu (2001)')\" = '{\"disk\":\"$N1\",\"renamed\":null}' ] && $CLI disk-list | jq -e --arg d $N1 '.[\$d].last_run.renamed_at == .[\$d].last_run.started'"
check "  a second run renames nothing again, still holds both" "rr $N1 /tmp/rc1 | jq -e '.status == \"ok\" and .renamed == 0 and .held == 2' && [ -e /tmp/rc1/rn/Serien/Show/S01E02.mkv ]"
check "rn2 copies the moved episode"      "rr $N2 /tmp/rc2 | jq -e '.status == \"ok\"' && [ -e /tmp/rc2/rn/Serien/Zwei/S01E02.mkv ]"
# without the journal: a new inventory finds the renamed unit by its files
php "$HERE/journal-add.php" --clear
rnmv "Filme/Alt neu (2001)" "Filme/Alt 3 (2001)"
check "no journal: the new inventory finds the unit by identical files" "$P/scripts/costrel-inventory --all >/dev/null 2>&1; $P/scripts/costrel-assign >/dev/null 2>&1; [ \"\$(nasg 'Filme/Alt 3 (2001)')\" = '{\"disk\":\"$N1\",\"renamed\":{\"$N1\":\"Filme/Alt neu (2001)\"}}' ]"
check "  rn1 renames by the mark; rn2 has the moved files now: deleted here, not braked" "rr $N1 /tmp/rc1 | jq -e '.status == \"ok\" and .renamed == 2 and .held == 0 and .moved == 2' && [ ! -e /tmp/rc1/rn/Serien/Show/S01E02.mkv ] && [ ! -e /boot/config/plugins/costrel/inventory/cold/$N1.held0 ] && [ \$(ino '/tmp/rc1/rn/Filme/Alt 3 (2001)/alt.mkv') = $I_ALT ] && [ ! -e '/tmp/rc1/rn/Filme/Alt neu (2001)' ]"
# braked: the renames are undone, the mark stays for the next run
rnmv "Filme/Alt 3 (2001)" "Filme/Alt 4 (2001)"; php "$HERE/journal-add.php" rn "Filme/Alt 3 (2001)" "Filme/Alt 4 (2001)" 1
for k in 03 04; do rm "/mnt/disk1/rn/Serien/Show/S01E$k.mkv" "/mnt/user/rn/Serien/Show/S01E$k.mkv"; done
$P/scripts/costrel-assign >/dev/null 2>&1
check "braked (2 of 14 deleted): the renames are undone, the disk as it was" "rr $N1 /tmp/rc1 > /tmp/n2.json; jq -e '.status == \"brake\" and .renamed == 0' /tmp/n2.json && [ \$(ino '/tmp/rc1/rn/Filme/Alt 3 (2001)/alt.mkv') = $I_ALT ] && [ ! -e '/tmp/rc1/rn/Filme/Alt 4 (2001)' ] && [ -e /tmp/rc1/rn/Serien/Show/S01E03.mkv ] && grep -F 'renames undone (braked)' /tmp/run-test.log"
check "  the mark stays"                  "[ \"\$(nasg 'Filme/Alt 4 (2001)')\" = '{\"disk\":\"$N1\",\"renamed\":{\"$N1\":\"Filme/Alt 3 (2001)\"}}' ]"
check "plan for disk1 meanwhile: the renamed unit found on rn1 under the name it has there" "$P/scripts/costrel-plan --probe disk1 > /tmp/np.json 2>/dev/null && jq -e '([.sources[].none.files] | add) == 0 and ([.sources[].cold[].files] | add) == 16' /tmp/np.json && tr '\\0' '\\n' < /var/local/costrel/plan/$N1.files0 | grep -x 'rn/Filme/Alt 3 (2001)/alt.mkv'"
check "  released: renamed and mirrored"  "$CLI run-release rn1 && rr $N1 /tmp/rc1 | jq -e '.renamed == 2 and .brake == \"released\"' && [ \$(ino '/tmp/rc1/rn/Filme/Alt 4 (2001)/alt.mkv') = $I_ALT ] && [ ! -e /tmp/rc1/rn/Serien/Show/S01E03.mkv ] && diff -r /mnt/user/rn/Filme /tmp/rc1/rn/Filme"
# the hard limit: a run leaves (100 - ASSIGN_HARD_PCT) % of the capacity free (rn1: 1900000000 -> 38000000)
# shellcheck disable=SC1091,SC2034  # installed copies; LOG_FILE is read by log()
rra() { ( source "$P/scripts/lib/common.sh"; source "$P/scripts/lib/run.sh"; run_avail() { echo "$RAVAIL"; }; LOG_FILE=/tmp/run-test.log; run_disk "$1" "$2" 2>>/tmp/run-test.err; printf '%s\n' "$RUN_SUMMARY" ) }
rnw "Serien/Show/S01E99.mkv" "$(head -c 1000 /dev/zero | tr '\0' x)"
check "space: 1000 bytes do not fit into the last 2 % (98 % hard limit)" "php $HERE/t.php 'costrel_run_reserve(1000000, [\"ASSIGN_HARD_PCT\" => \"98\"])' | grep -x 20000 && RAVAIL=38000999 rra $N1 /tmp/rc1 | jq -e '.status == \"nospace\" and .nospace == 1' && [ ! -e /tmp/rc1/rn/Serien/Show/S01E99.mkv ] && grep -F '1000 bytes needed, 38000999 free' /tmp/run-test.log"
check "  above it they do"                "RAVAIL=38001000 rra $N1 /tmp/rc1 | jq -e '.status == \"ok\"' && [ -e /tmp/rc1/rn/Serien/Show/S01E99.mkv ]"
# ACLs and extended attributes travel (rsync -AX); the SELinux label of a foreign system does not
setfattr -n user.costrel -v ja /mnt/user/rn/Serien/Show/S01E05.mkv; setfacl -m u:nobody:r /mnt/user/rn/Serien/Show/S01E05.mkv; touch -d '2020-01-01 12:00' /mnt/user/rn/Serien/Show/S01E05.mkv
check "ACL and user xattr come onto the cold disk" "rr $N1 /tmp/rc1 | jq -e '.status == \"ok\"' && getfattr -n user.costrel --only-values /tmp/rc1/rn/Serien/Show/S01E05.mkv | grep -x ja && getfacl -c /tmp/rc1/rn/Serien/Show/S01E05.mkv 2>/dev/null | grep -x 'user:nobody:r--'"

sec "auto: plugging in, array stop, cron, reminders (include/auto.php, scripts/costrel-auto)"
AC=$(php "$HERE/auto-cases.php")
ak() { jq -e "$1" <<<"$AC"; }
check "which disk: ID_SERIAL_SHORT, else ID_SERIAL without -N:N; never a retired, unknown or odd serial" "ak '.match == [\"aaaaaa\",\"bbbbbb\",\"\",\"\",\"\",\"\"]'"
check "plugged in: run; a ready restore: restore; a restore not ready: nothing, with the reason" "ak '[.plan[0:3][] | .action] == [\"run\",\"restore\",\"wait\"] and (.plan[2].why | test(\"not formatted\"))'"
check "  verify after the run when the last is older than VERIFY_AUTO_DAYS, or never; 0 = never" "ak '[.plan[] | .verify] == [false,false,false,true,false,true] and .plan[5].why == \"never verified\"'"
check "udev rule always (AUTO_RUN off: the trigger notes the plug-in), for whole disks, written only on change" "ak '.udev[0] == .udev[1] and (.udev[1] | contains(\"ACTION==\\\"add\\\", SUBSYSTEM==\\\"block\\\", ENV{DEVTYPE}==\\\"disk\\\", RUN+=\\\"/usr/local/emhttp/plugins/costrel/scripts/costrel-trigger\\\"\")) and .udev[2:] == [true,false,false,true,false]'"
check "cron: every 15 min cron, once a day remind" "ak '(.cron | test(\"\\\\*/15 \\\\* \\\\* \\\\* \\\\* /usr/local/emhttp/plugins/costrel/scripts/costrel-auto cron\")) and (.cron | test(\"costrel-auto remind\"))'"
check "reminders: pending too long (busy units not), not plugged in, old inventory" "ak '.remind == [[\"pending:aaaaaa\",\"warning\",\"Costrel: plug in m1\"],[\"unseen:eeeeee\",\"normal\",\"Costrel: m4 not plugged in for 100 days\"],[\"inventory:disk1\",\"warning\",\"Costrel: the inventory of disk1 is 20 days old\"]] and .remind_text == \"2 units are waiting for it<br>the oldest change is 20 days old\"'"
check "  one unit, one day: the texts for 1" "ak '.remind_one == [\"1 unit is waiting for it<br>the oldest change is 1 day old\",\"Costrel: m4 not plugged in for 1 day\",\"Costrel: the inventory of disk2 is 1 day old\"]'"
check "  at most once a week; a key no longer due is dropped; 0 = off" "ak '.remind_again == [0,[\"inventory:disk1\",\"unseen:eeeeee\"]] and .remind_week == [\"unseen:eeeeee\",\"inventory:disk1\"] and .remind_off == [\"inventory:disk1\"]'"
check "  a plug-in in the history counts as plugged in" "ak '.remind_seen == []'"
# the trigger: udev's environment in, "at now" out (test/fakes/at records the job)
AD=$($CLI disk-list | jq -r '[to_entries[] | select(.value.state == "active")][0].key'); AS=$($CLI disk-list | jq -r --arg d "$AD" '.[$d].serial')
AL=$($CLI disk-list | jq -r --arg d "$AD" '.[$d].label')
export FAKE_AT_LOG=/tmp/at.log; rm -f /tmp/at.log /var/local/costrel/auto/*.trigger
check "trigger: an active cold disk is queued with at now" "ID_SERIAL_SHORT=$AS ID_SERIAL=X_$AS DEVNAME=/dev/sdx $P/scripts/costrel-trigger && grep -x '$P/scripts/costrel-auto $AD' /tmp/at.log && grep -F 'cold disk [$AD] plugged in (/dev/sdx) - queued' /var/log/costrel/auto.log"
check "  a second event within 10 s: merged" "ID_SERIAL_SHORT=$AS $P/scripts/costrel-trigger && [ \$(wc -l < /tmp/at.log) = 1 ]"
check "  unknown, odd or no serial: nothing" "rm -f /var/local/costrel/auto/*.trigger; ID_SERIAL_SHORT=NOSUCH $P/scripts/costrel-trigger; ID_SERIAL_SHORT='$AS;x' $P/scripts/costrel-trigger; $P/scripts/costrel-trigger; [ \$(wc -l < /tmp/at.log) = 1 ]"
check "  AUTO_RUN=no: only the plug-in for the history is queued" "printf \"AUTO_RUN='no'\n\" > /boot/config/plugins/costrel/costrel.cfg && rm -f /var/local/costrel/auto/*.trigger && ID_SERIAL_SHORT=$AS $P/scripts/costrel-trigger; [ \$(wc -l < /tmp/at.log) = 2 ] && tail -1 /tmp/at.log | grep -x '$P/scripts/costrel-auto seen $AD'"
rm -f /boot/config/plugins/costrel/costrel.cfg
check "  no atd: logged" "rm -f /var/local/costrel/auto/*.trigger /tmp/at.log; FAKE_AT_OFF=1 ID_SERIAL_SHORT=$AS $P/scripts/costrel-trigger; grep -F 'could not be queued (is atd running?)' /var/log/costrel/auto.log"
check "auto-plan: a run (no restore open)" "$CLI auto-plan $AL | jq -e '.action == \"run\" and .verify == false' && ! $CLI auto-plan nosuch"
check "costrel-auto: the disk is not attached (any more): nothing, quietly" "rm -f /var/local/costrel/array-stopping; $P/scripts/costrel-auto $AD && grep -F 'auto: $AL is not attached (any more) - nothing to do' /var/log/costrel/auto.log"
check "  the history notes the plug-in that ended before anything started" "j 'costrel_history_load()' | jq -e --arg d $AD '.[-1] | .kind == \"plug\" and .disk == \$d and .status == \"gone\"'"
check "costrel-auto seen (AUTO_RUN off): the plug-in in the history" "$P/scripts/costrel-auto seen $AD && j 'costrel_history_load()' | jq -e --arg d $AD '.[-1] | .kind == \"plug\" and .disk == \$d and .status == \"off\"' && grep -F 'auto: $AL plugged in - nothing started (AUTO_RUN is off)' /var/log/costrel/auto.log"
# array stop: a run, verify or restore is stopped and waited for; queued jobs end quietly
bash -c 'exec -a costrel-run sleep 30' & SP=$!
sleep 0.2; jq -nc --arg d "$AD" --argjson p $SP '{disk:$d, label:"x1", kind:"run", pid:$p}' > /var/local/costrel/run/active.json
check "array stop: the run is stopped and waited for" "$P/scripts/costrel-auto array-stop && ! kill -0 $SP 2>/dev/null && grep -F 'the array stops - stopping the run of x1' /var/log/costrel/auto.log && grep -F 'the run of x1 ended' /var/log/costrel/auto.log && [ -e /var/local/costrel/array-stopping ]"
wait $SP 2>/dev/null; rm -f /var/local/costrel/run/active.json
check "  a pid that is no run of Costrel is left alone" "sleep 30 & sp=\$!; jq -nc --argjson p \$sp '{pid:\$p}' > /var/local/costrel/run/active.json; $P/scripts/costrel-auto array-stop; kill -0 \$sp; r=\$?; kill \$sp; rm -f /var/local/costrel/run/active.json; [ \$r = 0 ]"
check "  a queued job ends quietly while the array stops" "$P/scripts/costrel-auto $AD && grep -F 'auto: $AL: the array is stopping - nothing started' /var/log/costrel/auto.log"
check "  and cron does nothing (the watcher is not started)" "$P/scripts/costrel-watch stop >/dev/null 2>&1; COSTREL_WATCH_TICK=1 $P/scripts/costrel-auto cron && $CLI watch-status | jq -e '.running | not'"
check "event disks_mounted ends the stop" "$P/event/disks_mounted; [ ! -e /var/local/costrel/array-stopping ]; r=\$?; for k in \$(seq 1 80); do pgrep -f 'costrel-inventory|costrel-watch start' >/dev/null || break; sleep 0.25; done; $P/scripts/costrel-watch stop >/dev/null 2>&1; [ \$r = 0 ]"
check "watch start --cron: a reason is logged once" "sed -i 's/^mdState=.*/mdState=\"STOPPED\"/' /var/local/emhttp/var.ini; : > /var/log/costrel/watch.log; $P/scripts/costrel-watch start --cron; $P/scripts/costrel-watch start --cron; [ \$(grep -c 'not started: the array is not started' /var/log/costrel/watch.log) = 1 ]"
check "  started by hand: logged every time" "$P/scripts/costrel-watch start 2>/dev/null; [ \$(grep -c 'not started: the array is not started' /var/log/costrel/watch.log) = 2 ]"
cp "$U/1-normal/var.ini" /var/local/emhttp/
check "watch update: none runs -> started" "COSTREL_WATCH_TICK=1 $P/scripts/costrel-watch update >/dev/null 2>&1; $CLI watch-status | jq -e '.running'"
check "  same code: it keeps running" "p0=\$(cat /var/local/costrel/watch/daemon.pid); $P/scripts/costrel-watch update >/dev/null 2>&1; [ \"\$(cat /var/local/costrel/watch/daemon.pid)\" = \"\$p0\" ] && grep -F 'its code is unchanged - it keeps running' /var/log/costrel/watch.log"
check "  changed code: restarted" "p0=\$(cat /var/local/costrel/watch/daemon.pid); cp $P/include/auto.php /tmp/auto.php.keep; echo '// changed' >> $P/include/auto.php; COSTREL_WATCH_TICK=1 $P/scripts/costrel-watch update >/dev/null 2>&1; cp /tmp/auto.php.keep $P/include/auto.php; grep -F 'its code changed - restarting it' /var/log/costrel/watch.log && $CLI watch-status | jq -e '.running' && [ \"\$(cat /var/local/costrel/watch/daemon.pid)\" != \"\$p0\" ]"
$P/scripts/costrel-watch stop >/dev/null 2>&1
check "cron with a passing array and spinning disks: the watcher is started again" "COSTREL_WATCH_TICK=1 $P/scripts/costrel-auto cron && $CLI watch-status | jq -e '.running'"
$P/scripts/costrel-watch stop >/dev/null 2>&1
check "remind: --dry-run records nothing, a real one does (flash only on change)" "rm -f /boot/config/plugins/costrel/reminded.json; $CLI remind --dry-run | jq -e 'type == \"array\"' && [ ! -e /boot/config/plugins/costrel/reminded.json ] && $CLI remind | jq -e 'type == \"array\"'"
check "cron-write: the file on the flash (update_cron missing here: not in cron)" "$CLI cron-write; [ \$? = 1 ] && grep -F 'costrel-auto cron' /boot/config/plugins/costrel/costrel.cron && grep -F 'costrel-auto cron' /boot/config/plugins/dynamix/costrel.cron"
rm -f /boot/config/plugins/dynamix/costrel.cron

sec "gui: settings, API, translation (include/api.php, gui.php, i18n.php)"
# durations and ages are rounded to whole minutes first: 7170 s read "1 h 60 min", 59.6 min "60 min ago"
cat > /tmp/durjs.js <<'JS'
var nop = function () {}, window = { addEventListener: nop }, document = {}, $ = function () { return { on: nop }; };
eval(require('fs').readFileSync(process.argv[2], 'utf8') + '; global.C = Costrel;');
var u = C.util, now = Date.now() / 1000;
console.log(JSON.stringify([u.dur(7170), u.dur(3590), u.dur(59.6), u.dur(3600), u.dur(5400), u.ago(now - 3580), u.ago(now - 86000), u.ago(now - 600)]));
JS
check "durations and ages: no \"1 h 60 min\", \"60 min\" or \"24 h ago\"" "node /tmp/durjs.js $P/js/costrel.js | jq -e '. == [\"2 h 0 min\", \"1 h 0 min\", \"1 min\", \"1 h 0 min\", \"1 h 30 min\", \"1 h ago\", \"1 day ago\", \"10 min ago\"]'"
# Shive's tile on the same dashboard fills every [data-prog-for]: it emptied our bar every 15 s
check "progress bars carry Costrel's own attribute (data-costrel-prog), no shared one" "! grep -rn 'data-prog-for=' $P/js/ && [ \$(grep -rho 'data-costrel-prog' $P/js/ | wc -l) -ge 4 ]"
# the tile's rows as in Unraid's own tiles: no dotted rules between them (they had one each)
check "dashboard tile: no dotted rules between its rows" "! grep -n 'dotted' $P/css/costrel-tile.css"
# the tile shows the Overview's status chips: one implementation (Costrel.util.statusChips); its two
# clickable chips open the Overview, there they act; a chip with a click is marked (is-act), in both styles
check "dashboard tile and Overview: the same status chips" "grep -F 'U.statusChips(S, { auto: go, inventory: go' $P/js/costrel-tile.js && grep -F 'U.statusChips(S, { auto:' $P/js/costrel-overview.js && ! grep -n 'function chip' $P/js/costrel-overview.js $P/js/costrel-tile.js"
check "  a chip with a click looks like one (is-act), in the tile and the Overview" "grep -F 'is-act' $P/js/costrel.js && grep -F 'costrel-chip-go' $P/js/costrel.js && grep -F '.costrel-chip.is-act{' $P/css/costrel.css && grep -F '.costrel-chip.is-act{' $P/css/costrel-tile.css"
A() { php "$HERE/apitest.php" "$@" 2>/dev/null; }
CFG=/boot/config/plugins/costrel/costrel.cfg; rm -f "$CFG"
check "settings form: every setting once, nothing else" "j 'array_merge(...array_map(fn(\$g) => array_keys(\$g[\"keys\"]), costrel_cfg_form()))' | jq -e --argjson s \"\$($CLI cfg | jq keys)\" 'sort == \$s and length == (unique | length)'"
check "API config: values, ranges, the form" "A GET op=config | jq -e '.ok and .config.AUTO_RUN == \"yes\" and .spec.AUTO_RUN.range == \"yes or no\" and (.form | length) == 5'"
check "API: POST without or with a wrong CSRF token is refused (403)" "A POST 'op=config_save&config={\"RUN_FULL_EVERY\":\"3\"}' nocsrf | jq -e '.ok == false and (.error | test(\"csrf\"))' && A POST 'op=config_save&config={\"RUN_FULL_EVERY\":\"3\"}' badcsrf | jq -e '.ok == false' && [ ! -e $CFG ]"
check "API: a change by GET is refused" "A GET 'op=config_save&config={\"RUN_FULL_EVERY\":\"3\"}' | jq -e '.error == \"this needs POST\"' && [ ! -e $CFG ]"
check "API: unknown op" "A GET op=bogus | jq -e '.error == \"unknown op\"'"
printf '#!/bin/bash\nfor i in $(seq 1 3000); do echo "2026-12-05 10:00:00 [1] assign: line $i of a script that logs a lot" >&2; done\necho out\n' > /tmp/noisy.sh; chmod +x /tmp/noisy.sh
check "a script that logs more than a pipe holds before its result does not hang the GUI (costrel_script)" "timeout 20 php $HERE/t.php 'costrel_script([\"/tmp/noisy.sh\"], \$o) + [2 => \$o]' | jq -e '. == [0, \"line 3000 of a script that logs a lot\", \"out\\n\"]'"
printf '%s' '{"aaaaaa":{"state":"active","label":"bbbbbb"},"bbbbbb":{"state":"active","label":"x1"},"cccccc":{"state":"retired","label":"x2"}}' > /tmp/dl.json
check "a disk named by id or label: the id first (a label may look like an id), one disk at most" "( source $P/scripts/lib/common.sh; source $P/scripts/lib/attach.sh; fakecli() { cat /tmp/dl.json; }; COSTREL_CLI=fakecli; [ \"\$(cd_disk_json bbbbbb | jq -r .label)\" = x1 ] && [ \"\$(cd_disk_json aaaaaa | jq -r .label)\" = bbbbbb ] && [ \"\$(cd_disk_json x1 | jq -r .id)\" = bbbbbb ] && [ -z \"\$(cd_disk_json x2)\" ] && [ -z \"\$(cd_disk_json cccccc)\" ] )"
check "settings: a bad value refuses the whole change, nothing written" "A POST 'op=config_save&config={\"RUN_FULL_EVERY\":\"3\",\"ASSIGN_HARD_PCT\":\"100\",\"NOPE\":\"1\"}' | jq -e '.errors == [\"ASSIGN_HARD_PCT: allowed is 50 to 99 %\",\"unknown setting NOPE\"]' && [ ! -e $CFG ]"
check "  a quote can never reach the file bash reads" "A POST 'op=config_save&config={\"AUTO_RUN\":\"yes'\''; touch /tmp/pwn; '\''\"}' | jq -e '.ok == false' && [ ! -e $CFG ] && [ ! -e /tmp/pwn ]"
check "settings: a good change is written, every key single-quoted" "A POST 'op=config_save&config={\"RUN_FULL_EVERY\":\"3\",\"ASSIGN_BUFFER_PCT\":\"10.5\"}' | jq -e '.changed == [\"ASSIGN_BUFFER_PCT\",\"RUN_FULL_EVERY\"] and .config.RUN_FULL_EVERY == \"3\"' && grep -x \"RUN_FULL_EVERY='3'\" $CFG && [ \$(grep -c \"^[A-Z_]*='[^']*'\$\" $CFG) = \$($CLI cfg | jq length) ] && [ \"\$(bash -c \"source $CFG; echo \\\$ASSIGN_BUFFER_PCT\")\" = 10.5 ]"
check "  the same values again: the flash is not written" "touch -d '2020-01-01' $CFG; A POST 'op=config_save&config={\"RUN_FULL_EVERY\":\"3\"}' | jq -e '.changed == []' && [ \"\$(stat -c %Y $CFG)\" = \"\$(date -d 2020-01-01 +%s)\" ]"
check "  AUTO_RUN off keeps the udev rule (the trigger notes the plug-in), on as well" "$CLI udev-write; [ -e /etc/udev/rules.d/99-costrel.rules ] && A POST 'op=config_save&config={\"AUTO_RUN\":\"no\"}' | jq -e '.udev == false' && [ -e /etc/udev/rules.d/99-costrel.rules ] && A POST 'op=config_save&config={\"AUTO_RUN\":\"yes\"}' | jq -e '.udev == false' && [ -e /etc/udev/rules.d/99-costrel.rules ]"
rm -f "$CFG" /etc/udev/rules.d/99-costrel.rules
# German: Unraid's locale de_* and the language pack installed (Shive's rule)
LANGDIR=/usr/local/emhttp/languages; DYN=/boot/config/plugins/dynamix/dynamix.cfg
mkdir -p "$(dirname "$DYN")"; rm -rf "$LANGDIR"
de() { printf '[display]\nlocale="%s"\n' "$1" > "$DYN"; }
check "catalog: complete, nothing stale, placeholders and tags intact, formats recognised" "php $HERE/i18n.php check"
check "no locale set -> English"                              "rm -f $DYN; [ \"\$($CLI lang)\" = en ]"
check "German locale, language pack not installed -> English" "de de_DE; [ \"\$($CLI lang)\" = en ]"
check "German locale and pack installed -> German"            "mkdir -p $LANGDIR/de_DE $LANGDIR/fr_FR; [ \"\$($CLI lang)\" = de ]"
check "any other language -> English"                         "de fr_FR; [ \"\$($CLI lang)\" = en ]"
de de_DE; T="$LANGDIR/de_DE/costrel.txt"
check "tab titles: costrel.txt written into the pack"         "[ \"\$($CLI titles-sync)\" = written ] && head -1 $T | grep -F 'generated by Costrel' && grep -Fx 'History Logs=Verlauf & Logs' $T && grep -Fx 'Overview=Übersicht' $T"
check "  unchanged catalog -> no write"                       "[ \"\$($CLI titles-sync)\" = current ]"
check "  a file the pack ships itself is never touched"       "printf 'Overview=Vue\n' > $LANGDIR/fr_FR/costrel.txt; de fr_FR; [ \"\$($CLI titles-sync)\" = 'pack has its own' ] && [ \"\$(cat $LANGDIR/fr_FR/costrel.txt)\" = 'Overview=Vue' ]"
check "  uninstall removes only Costrel's file"               "$CLI titles-remove && [ ! -e $T ] && [ -e $LANGDIR/fr_FR/costrel.txt ]"
de de_DE
check "API: refusals in German, the data untouched"           "A POST 'op=config_save&config={\"ASSIGN_HARD_PCT\":\"100\"}' | jq -e '.error == \"ASSIGN_HARD_PCT: erlaubt ist 50 bis 99 %\"' && A GET op=config | jq -e '.config.AUTO_RUN == \"yes\"'"
check "head.php: CSRF token, catalog and assets reach the page" "php -r 'require \"$P/include/head.php\";' | grep -F '\"Overview\":\"Übersicht\"' && php -r 'require \"$P/include/head.php\";' | grep -F 'window.COSTREL_CSRF = \"0000000000000000\"' && php -r 'require \"$P/include/head.php\";' | grep -E 'js/costrel.js\?v=[0-9a-f]{10}'"
check "tab titles are also translated in the browser (nav rendered before the pack file exists)" "grep -F 'TABS.indexOf(k) >= 0 && I18N[k]' $P/js/costrel.js"
rm -rf "$LANGDIR" "$DYN"
# the Overview and the tile (include/status.php): pure cases, then the API on the suite's state
SC=$(php "$HERE/status-cases.php")
check "status: the set in order, the retired disk left out" "jq -e '.disks == [\"m1\",\"m2\",\"m3\",\"m4\"]' <<<'$SC'"
check "status: lights per disk (overdue, brake, planned, never run and unseen)" "jq -e '.health == {m1: [\"err\", [[\"overdue\", 20]]], m2: [\"err\", [[\"run_brake\", null]]], m3: [\"off\", [[\"planned\", null]]], m4: [\"warn\", [[\"never_run\", null], [\"unseen\", 200]]]}' <<<'$SC'"
check "  fill, assigned units (a vanished one not), oldest pending (busy units left out)" "jq -e '.m1 == {fill: 75, units: 2, bytes: 150000000000, oldest: true, attached: true, missing: 8000000000} and .m4 == {waiting: true, missing: 20000000000} and .m2_brake == 6' <<<'$SC'"
check "status: not in the cold backup = pending + planned + never run + new + without disk" "jq -e '.not_backed == 66 and .unprotected == [1, \"Filme/F\"] and .new_units == [\"Serien/X\"]' <<<'$SC'"
check "status: overall red - units without a disk, a disk in trouble; old inventory warns" "jq -e '.overall == [\"err\", [[\"unprotected\", 1], [\"disk_err\", null], [\"inventory_stale\", \"disk2\"], [\"disk_warn\", null]]]' <<<'$SC'"
check "  restore mode first (it hides the array check), a failing check, the watcher off" "jq -e '.restore[0] == \"restore_mode\" and (.restore | index(\"array\") | not) and .array_fails == [[\"array\", \"disk_missing\"]] and .array_restore == [true, false] and .watch_off and .incomplete' <<<'$SC'"
check "  no source yet: that is said, not that the watcher is off" "jq -e '.no_source == [\"inventory_stale\", \"no_source\"]' <<<'$SC'"
check "status: an inventory that never read a mounted disk is partial - the slots, asleep or not; unmountable and empty slots are no such disk" "jq -e '.partial == [true, [{slot: \"disk2\", asleep: true}, {slot: \"disk3\", asleep: false}]] and .partial_pure == {disk3: {asleep: false}}' <<<'$SC'"
check "  complete: no warning; without a source: nothing to read" "jq -e '.partial_none == [true, []] and .partial_nosource == [false, []]' <<<'$SC'"
check "status: with no cold disk yet the units without one are no alarm (not 'the set is full'), but count as not backed up" "jq -e '.no_set == [false, 8, 1]' <<<'$SC'"
check "status: before a disk's first complete run the watcher is no warning (needed false); after one it is" "jq -e '.unbacked == [[], false, [\"watch_off\"], true]' <<<'$SC'"
check "API: setup verdicts in German, the status codes never translated" "de de_DE; mkdir -p $LANGDIR/de_DE; j 'costrel_tr_reply([\"reason\" => \"not attached through USB\"])' | jq -e '.reason == \"nicht über USB angeschlossen\"' && A GET op=status | jq -e '(.alerts | map(.[0]) | all(test(\"^[a-z_]+\$\")))'; r=\$?; rm -rf $LANGDIR $DYN; [ \$r = 0 ]"
check "  array stopped: no array or watcher complaint" "jq -e '.stopped == [\"unprotected\", \"disk_err\", \"inventory_stale\", \"disk_warn\"]' <<<'$SC'"
check "status: attached by /dev/disk/by-id - whole disks, exact serial, a bad serial ignored" "jq -e '.attached == {aaaaaa: true, ffffff: true}' <<<'$SC'"
check "progress: rsync progress2 parsed (plain bytes, separators, empty)" "jq -e '.rsync == [52428800, 1234567, 0]' <<<'$SC'"
check "API status: the suite's own state, every part present" "A GET op=status | jq -e '.ok and (.health | test(\"^(ok|warn|err)\$\")) and (.disks | length) > 0 and (.disks[0] | has(\"pending\") and has(\"notes\")) and has(\"not_backed\") and has(\"watch\") and .job == null'"
check "API progress: nothing runs" "A GET op=progress | jq -e '.ok and .job == null'"
GD=$($CLI disk-list | jq -r '[to_entries[] | select(.value.state == "active")][0].key')
GL=$($CLI disk-list | jq -r --arg d "$GD" '.[$d].label')
GS=$($CLI disk-list | jq -r --arg d "$GD" '.[$d].source')
check "API actions: GET refused, a disk only by its id" "A GET \"op=run&disk=$GD\" | jq -e '.error == \"this needs POST\"' && A POST \"op=run&disk=$GL\" | jq -e '.error == \"unknown cold disk\"' && A POST 'op=verify&disk=;id' | jq -e '.error == \"unknown cold disk\"'"
check "  a disk that is not plugged in is not started" "A POST \"op=run&disk=$GD\" | jq -e --arg l \"$GL\" '.error == \"plug in \" + \$l + \" first\"'"
check "  stop when nothing runs" "A POST \"op=stop&disk=$GD\" | jq -e --arg l \"$GL\" '.error == \"nothing runs on \" + \$l'"
check "  eject: GET refused, a disk that is not plugged in" "A GET \"op=eject&disk=$GD\" | jq -e '.error == \"this needs POST\"' && A POST \"op=eject&disk=$GD\" | jq -e --arg l \"$GL\" '.error == \$l + \" is not plugged in\"'"
check "  eject (script): refused while a job runs on the disk" "printf '{\"disk\":\"%s\",\"kind\":\"run\",\"pid\":%d}' $GD \$\$ > /var/local/costrel/run/active.json; o=\$($P/scripts/costrel-run eject $GD 2>&1); rc=\$?; rm -f /var/local/costrel/run/active.json; [ \$rc != 0 ] && grep -F \"a job runs on $GL\" <<<\"\$o\""
check "  eject (script): a disk that is not plugged in" "o=\$($P/scripts/costrel-run eject $GD 2>&1); [ \$? != 0 ] && grep -F \"$GL is not plugged in\" <<<\"\$o\""
check "  setup: a serial and the label are checked before any script" "A POST 'op=setup&serial=a b' | jq -e '.error == \"no disk chosen\"' && A POST \"op=setup&serial=X1&source=$GS&label=a;b\" | jq -e '.error | test(\"label\")' && A POST 'op=setup&serial=X1&disk=ffffff' | jq -e '.error == \"unknown planned disk\"'"
check "pages: Unraid's state classes are never used bare (Shive bug log)" "! grep -nE 'class=\"([^\"]* )?(green|red|orange|warn|warning|failed)[\" ]' $P/*.page $P/js/*.js"

sec "gui: the Assignment tab (api.php: assign, sources, planned disks, units)"
# a fresh state: source ga (depth 2) on disk1, the cold disk ga1 set up
rm -rf /boot/config/plugins/costrel /var/local/costrel /mnt/disk[1-4]/costrel /mnt/disk1/ga /mnt/user/ga
cp "$U/1-normal/"*.ini /var/local/emhttp/
mg() { mkdir -p "$(dirname "/mnt/disk1/ga/$1")" && printf '%s' "$2" > "/mnt/disk1/ga/$1"; }
mg "Filme/Alt (2001)/alt.mkv" alt; mg "Filme/Neu (2020)/neu.mkv" neu
mg "Serien/Teilbar/S1/e1.mkv" e1; mg "Serien/Teilbar/S2/e2.mkv" e2; mg "Serien/Teilbar/info.nfo" i
cp -a /mnt/disk1/ga /mnt/user/ga
GSD=$($CLI source-add ga 2)
$CLI disk-plan ga ga1 2GB >/dev/null && $CLI disk-register ga1 GASERIAL1 0b1e5c2a-1111-4222-8333-000000000041 1900000000
G1=$($CLI disk-list | jq -r 'to_entries[] | select(.value.label == "ga1") | .key')
$P/scripts/costrel-inventory --all >/dev/null 2>&1
AV() { A GET op=assign; }
AJ=/boot/config/plugins/costrel/assign.json
GSRC() { AV | jq -c '.sources[] | select(.share == "ga")'; }
check "API assign: the source ga, its set with the load of each disk, every unit" "AV | jq -e --arg d $G1 '.ok and (.sources | map(.share) | index(\"ga\")) != null and .job == null' && GSRC | jq -e --arg d $G1 '.depth == 2 and (.disks[0] | .id == \$d and .state == \"active\" and .own > 0 and .line < .hard and .hard < .capacity) and (.units | length) > 0'"
check "  the load of a disk is the assignment's rule: its units, vanished ones too" "[ \"\$(GSRC | jq '.disks[0].own')\" = \"\$(jq --arg d $G1 '[.sources[].units[] | select(.disk == \$d) | .size] | add // 0' $AJ)\" ]"
mkdir -p /boot/config/shares /mnt/disk1/fotos/2024 /mnt/user/fotos; printf 'shareSplitLevel="1"\n' > /boot/config/shares/fotos.cfg
printf jpg > /mnt/disk1/fotos/2024/a.jpg; cp -a /mnt/disk1/fotos/. /mnt/user/fotos/
check "  the shares a source can be made of: no source, not Costrel's own, with the split level" "AV | jq -e '([.shares[] | select(.name == \"fotos\")][0].depth == 1) and (.shares | map(.name) | (index(\"ga\") == null and index(\"costrel\") == null))'"
check "source_add: only a listed share, the depth 1 to 8, only by POST" "A POST 'op=source_add&share=nosuch' | jq -e '.error == \"choose one of the shares\"' && A POST 'op=source_add&share=ga' | jq -e '.error == \"choose one of the shares\"' && A POST 'op=source_add&share=fotos&depth=9' | jq -e '.error == \"the depth: 1 to 8\"' && A GET 'op=source_add&share=fotos' | jq -e '.error == \"this needs POST\"' && [ \"\$($CLI source-shares)\" = ga ]"
waitbg() { sleep 1; for k in $(seq 1 160); do pgrep -f 'costrel-inventory|costrel-watch (restart|start)|costrel-assign' >/dev/null || break; sleep 0.25; done; }
check "source_add: fotos at its split level; the watcher starts again on both shares, the inventory reads fotos" "A POST 'op=source_add&share=fotos' | jq -e '.ok and (.source | test(\"^[0-9a-f]{6}\$\"))' && $CLI source-list | jq -e '[.[] | select(.share == \"fotos\")][0].depth == 1' && waitbg && $CLI watch-status | jq -e '.running' && grep -F 'watch: starting on' /var/log/costrel/watch.log | tail -1 | grep -F /mnt/user/fotos && AV | jq -e '.sources[] | select(.share == \"fotos\") | .units | map(.unit) == [\"2024\"]'"
FS=$($CLI source-list | jq -r 'to_entries[] | select(.value.share == "fotos") | .key')
# a mounted array disk the inventory never read (disk5, asleep): no new cold disk until it is read
cp /var/local/emhttp/disks.ini /tmp/disks.keep
printf '\n["disk5"]\nidx="5"\nname="disk5"\ntype="Data"\nid="TESTDISK5"\nstatus="DISK_OK"\nfsStatus="Mounted"\nspundown="1"\n' >> /var/local/emhttp/disks.ini
check "planning waits for a complete array inventory (the slot named); so does a disk set up as new" "A POST \"op=disk_plan&source=$FS&label=gate1&size=1TB\" | jq -e '.error | test(\"inventory is incomplete: read disk5 first\")' && A POST \"op=setup&serial=GATE1&source=$FS&label=gate1&confirm=gate1\" | jq -e '.error | test(\"read disk5 first\")' && ! $CLI disk-list | jq -e 'to_entries[] | select(.value.label == \"gate1\")'"
check "  in German; the API op inventory: POST only" "de de_DE; mkdir -p $LANGDIR/de_DE; A POST \"op=disk_plan&source=$FS&label=gate1&size=1TB\" | jq -e '.error | test(\"Array-Inventar ist unvollständig\")' ; r=\$?; rm -rf $LANGDIR $DYN; [ \$r = 0 ] && A GET op=inventory | jq -e '.error == \"this needs POST\"'"
check "costrel_inv_missing from the state files: disk5 only" "j 'array_keys(costrel_inv_missing(costrel_array_read(), costrel_inv_latest(null, false)[0][\"slots\"]))' | jq -e '. == [\"disk5\"]'"
cp /tmp/disks.keep /var/local/emhttp/disks.ini
check "  with disk5 read, the gate is open (the next refusal is the size)" "A POST \"op=disk_plan&source=$FS&label=gate2&size=x\" | jq -e '.error | test(\"size\")'"
check "disk_plan: refusals (label taken or bad, size, source)" "A POST \"op=disk_plan&source=$FS&label=ga1&size=1TB\" | jq -e '.error | test(\"label ga1 is already used\")' && A POST \"op=disk_plan&source=$FS&label=a;b&size=1TB\" | jq -e '.error | test(\"^invalid label\")' && A POST \"op=disk_plan&source=$FS&label=f1&size=1X\" | jq -e '.error == \"invalid size\"' && A POST 'op=disk_plan&source=zzzzzz&label=f1&size=1TB' | jq -e '.error == \"unknown source\"'"
check "disk_plan: a planned disk; the units of the set are placed on it at once" "A POST \"op=disk_plan&source=$FS&label=f1&size=1TB\" | jq -e '.ok and .hint == null' && AV | jq -e '.sources[] | select(.share == \"fotos\") | .disks[0].label == \"f1\" and .disks[0].state == \"planned\" and .disks[0].size == 1000000000000 and all(.units[]; .disk != null) and .need_disk == false'"
F1=$($CLI disk-list | jq -r 'to_entries[] | select(.value.label == "f1") | .key')
check "disk_edit: label and size of a planned disk; a real disk is never changed" "A POST \"op=disk_edit&disk=$F1&label=f1b&size=2TB\" | jq -e '.ok' && $CLI disk-list | jq -e --arg d $F1 '.[\$d].label == \"f1b\" and .[\$d].size == 2000000000000 and .[\$d].capacity < 2000000000000' && A POST \"op=disk_edit&disk=$G1&label=x&size=1TB\" | jq -e '.error == \"unknown planned disk\"' && $CLI disk-edit f1b f1 1TB"
check "source_remove: not while the source has cold disks" "A POST \"op=source_remove&source=$FS\" | jq -e '.error == \"the source fotos still has cold disks\"' && A POST \"op=source_remove&source=$GSD\" | jq -e '.error == \"the source ga still has cold disks\"'"
check "disk_unplan: a planned disk only; its units are without a disk then (no disk at all: no \"needs another disk\")" "A POST \"op=disk_unplan&disk=$G1\" | jq -e '.error == \"unknown planned disk\"' && A POST \"op=disk_unplan&disk=$F1\" | jq -e '.ok' && AV | jq -e '.sources[] | select(.share == \"fotos\") | .disks == [] and .unprotected.n == 1 and (.need_disk | not)'"
check "source_remove: gone from the model and the assignment; the status no longer counts its units; the watcher starts again on ga" "A POST \"op=source_remove&source=$FS\" | jq -e '.ok and .share_removed == false' && ! $CLI source-list | jq -e 'has(\"$FS\")' && ! jq -e --arg s $FS '.sources | has(\$s)' $AJ && A GET op=status | jq -e --arg s $FS '[.unprotected[] | select(.source == \$s)] == []' && waitbg && grep -F 'watch: starting on' /var/log/costrel/watch.log | tail -1 | grep -vF /mnt/user/fotos"
check "source_add again: the inventory knows the share and is unchanged, the units are placed all the same" "A POST 'op=source_add&share=fotos' | jq -e '.ok' && waitbg && AV | jq -e '.sources[] | select(.share == \"fotos\") | .units | map(.unit) == [\"2024\"]' && A POST \"op=source_remove&source=\$($CLI source-list | jq -r 'to_entries[] | select(.value.share == \"fotos\") | .key')\" | jq -e '.ok' && waitbg"
$P/scripts/costrel-watch stop >/dev/null 2>&1
check "source-remove (CLI): an unknown source or one with disks is refused" "! $CLI source-remove nosuch && ! $CLI source-remove ga && $CLI source-list | jq -e 'has(\"$GSD\")'"
rm -rf /boot/config/shares/fotos.cfg /mnt/disk1/fotos /mnt/user/fotos
# units of ga: a move to a planned disk and back, the room on a disk, split and join
A POST "op=disk_plan&source=$GSD&label=ga2&size=1TB" >/dev/null; A POST "op=disk_plan&source=$GSD&label=ga3&size=1GB" >/dev/null
G2=$($CLI disk-list | jq -r 'to_entries[] | select(.value.label == "ga2") | .key'); G3=$($CLI disk-list | jq -r 'to_entries[] | select(.value.label == "ga3") | .key')
WU='Serien/Teilbar'
check "unit_move: to a planned disk, the copy on ga1 stays until the handover" "A POST \"op=unit_move&source=$GSD&unit=$WU&disk=$G2\" | jq -e '.ok' && GSRC | jq -e --arg u \"$WU\" --arg d $G2 --arg f $G1 '[.units[] | select(.unit == \$u)][0] | .disk == \$d and .from == \$f' && GSRC | jq -e '.moves >= 1'"
check "  moved back before the handover: the move is cancelled" "A POST \"op=unit_move&source=$GSD&unit=$WU&disk=$G1\" | jq -e '.ok' && GSRC | jq -e --arg u \"$WU\" --arg d $G1 '[.units[] | select(.unit == \$u)][0] | .disk == \$d and .from == \"\"'"
cp $AJ /tmp/assign.keep
check "  no room below the limit of the target: refused, nothing written" "jq --arg s $GSD --arg u \"$WU\" '.sources[\$s].units[\$u].size = 1000000000' /tmp/assign.keep > $AJ; cp $AJ /tmp/assign.big; A POST \"op=unit_move&source=$GSD&unit=$WU&disk=$G3\" | jq -e '.error == \"ga3 has no room for it below its limit\"' && cmp -s $AJ /tmp/assign.big"
check "  a vanished unit is not moved; an unknown unit or disk is refused" "jq --arg s $GSD --arg u \"$WU\" '.sources[\$s].units[\$u].gone = 5' /tmp/assign.keep > $AJ; A POST \"op=unit_move&source=$GSD&unit=$WU&disk=$G2\" | jq -e '.error == \"the unit is no longer on the array\"' && cp /tmp/assign.keep $AJ && A POST \"op=unit_move&source=$GSD&unit=Nope&disk=$G2\" | jq -e '.error == \"unknown unit\"' && A POST \"op=unit_move&source=$GSD&unit=$WU&disk=ga2\" | jq -e '.error == \"unknown cold disk\"'"
cp /tmp/assign.keep $AJ
check "unit_split: its folders and its loose files become units, they stay on its disk" "A POST \"op=unit_split&source=$GSD&unit=$WU\" | jq -e '.ok and .hint == null' && GSRC | jq -e --arg d $G1 '[.units[] | select(.parent == \"Serien/Teilbar\")] | map(.unit) == [\"Serien/Teilbar/\", \"Serien/Teilbar/S1\", \"Serien/Teilbar/S2\"] and all(.[]; .disk == \$d)' && GSRC | jq -e '.split == [\"Serien/Teilbar\"]'"
check "  loose files cannot be split; join needs a split unit" "A POST \"op=unit_split&source=$GSD&unit=Serien/Teilbar/\" | jq -e '.error == \"only a folder unit can be split\"' && A POST \"op=unit_join&source=$GSD&unit=Serien/Teilbar/S1\" | jq -e '.error == \"unknown unit\"'"
check "unit_join: one unit again" "A POST \"op=unit_join&source=$GSD&unit=$WU\" | jq -e '.ok' && GSRC | jq -e --arg u \"$WU\" '.split == [] and ([.units[] | select(.unit == \$u)] | length) == 1 and ([.units[] | select(.parent != \"\")] | length) == 0'"
check "a job runs: the tab shows it and every change waits for it (German refusal)" "jq -nc --arg d $G1 --argjson p \$\$ '{disk:\$d, label:\"ga1\", kind:\"run\", pid:\$p}' > /var/local/costrel/run/active.json; AV | jq -e '.job.label == \"ga1\"' && A POST \"op=disk_unplan&disk=$G3\" | jq -e '.error == \"wait until the job on ga1 has ended\"' && de de_DE && mkdir -p $LANGDIR/de_DE && A POST \"op=unit_move&source=$GSD&unit=$WU&disk=$G2\" | jq -e '.error == \"warte, bis der Auftrag auf ga1 fertig ist\"'; r=\$?; rm -rf /var/local/costrel/run/active.json $LANGDIR $DYN; [ \$r = 0 ] && $CLI disk-list | jq -e 'has(\"$G3\")'"
A POST "op=disk_unplan&disk=$G3" >/dev/null; A POST "op=disk_unplan&disk=$G2" >/dev/null
check "  the planned disks are gone again, every unit back on ga1" "GSRC | jq -e --arg d $G1 '(.disks | map(.id)) == [\$d] and all(.units[] | select(.gone == 0); .disk == \$d)'"

sec "exclude: patterns, assignment, watcher, run, verify, plan (include/exclude.php)"
check "the matcher decides like rsync with the rules the run writes (awkward names, every kind of pattern)" "bash $HERE/exclude-rsync.sh"
check "pattern check: refusals, one error each" "j 'costrel_excl_check([\"/a\", \"a\\\\b\", \"a/**\", \"a[\", \"a/../b\", \"a//b\", \"x\ty\", \"[x]]\", \"[]\"])' | jq -e '.[0] == [] and (.[1] | length) == 9'"
check "  blanks at the ends, empty lines and doubles dropped" "j 'costrel_excl_check([\"  *.partial \", \"*.partial\", \"\", \"Musik/Sortieren/\", \"Ü[a-z]?\"])' | jq -e '. == [[\"*.partial\", \"Musik/Sortieren/\", \"Ü[a-z]?\"], []]'"
check "  at most 64 patterns" "j 'costrel_excl_check(array_map(fn(\$i) => \"p\$i\", range(1, 65)))[1]' | jq -e '. == [\"at most 64 patterns\"]'"
check "a trailing / means folders: a file of that name stays, what is below the folder goes" "j '[costrel_excl_path(costrel_excl_compile([\"@eaDir/\"]), \"A/@eaDir\"), costrel_excl_path(costrel_excl_compile([\"@eaDir/\"]), \"A/@eaDir\", true), costrel_excl_path(costrel_excl_compile([\"@eaDir/\"]), \"A/@eaDir/t.jpg\")]' | jq -e '. == [false, true, true]'"
check "a path pattern starts at the share's root" "j '[costrel_excl_path(costrel_excl_compile([\"Musik/Sortieren/\"]), \"Musik/Sortieren/a.mp3\"), costrel_excl_path(costrel_excl_compile([\"Musik/Sortieren/\"]), \"X/Musik/Sortieren/a.mp3\")]' | jq -e '. == [true, false]'"
check "rules per unit: relative to its folder, none for a unit the pattern cannot reach, null for an excluded unit" "j '[costrel_excl_unit(costrel_excl_compile([\"Filme/*/Extras/\", \"*.partial\"]), \"Filme/Alt\"), costrel_excl_unit(costrel_excl_compile([\"Filme/*/Extras/\"]), \"Serien/X\"), costrel_excl_unit(costrel_excl_compile([\"Filme/*/Extras/\"]), \"Filme/Alt/Extras\"), costrel_excl_rules(costrel_excl_compile([\"Filme/*/Extras/\"]), \"Filme/Alt/Extras\")]' | jq -e '. == [[\"H *.partial\", \"H /Extras/\"], [], null, \"- *\\u0000\"]'"
check "changed exclusions make the next run a full one" "j '[costrel_run_mode([\"synced\" => 100, \"fast_runs\" => 0], [\"since\" => 50], true, costrel_cfg(), false, 100)[\"mode\"], costrel_run_mode([\"synced\" => 100, \"fast_runs\" => 0], [\"since\" => 50], true, costrel_cfg(), false, 99)[\"mode\"]]' | jq -e '. == [\"full\", \"fast\"]'"
check "journal: excluded paths are not touched, no new unit, a move only within excluded paths does not count" "j '[array_keys(costrel_journal_touched([\"files\" => [\"ga\" => [\"Filme/A/x.partial\" => [\"w\", 9, 1, 1], \"Filme/B/b.mkv\" => [\"w\", 9, 1, 1]]], \"moves\" => [[9, \"ga\", \"Filme/C/a.partial\", \"Filme/C/b.partial\", false], [9, \"ga\", \"Filme/D/a.partial\", \"Filme/D/a.mkv\", false]]], \"ga\", 2, [], 0, costrel_excl_compile([\"*.partial\"]))), array_keys(costrel_journal_units([\"files\" => [\"ga\" => [\"Filme/J/x.partial\" => [\"w\", 9, 1, 1]]]], \"ga\", 2, [], [], costrel_excl_compile([\"*.partial\"])))]' | jq -e '. == [[\"Filme/B\", \"Filme/D\"], []]'"
check "model: an invalid pattern written by hand is refused" "j 'costrel_model_errors([\"sources\" => [\"abcdef\" => [\"share\" => \"ga\", \"depth\" => 2, \"excludes\" => [\"/x\"]]], \"disks\" => [], \"retired_slots\" => []])' | jq -e '. == [\"source abcdef: invalid exclusion patterns\"]'"
# end to end on ga: an excluded file in a unit, a unit of only excluded files, an excluded folder
mg "Filme/Alt (2001)/dl.partial" partial; mg "Filme/Müll (2022)/only.partial" junk
cp -a /mnt/disk1/ga/. /mnt/user/ga/
$P/scripts/costrel-inventory --all >/dev/null 2>&1; $P/scripts/costrel-assign --no-wake >/dev/null 2>&1
rm -rf /tmp/coldga; mkdir -p /tmp/coldga
GU() { GSRC | jq -c --arg u "$1" '[.units[] | select(.unit == $u)][0]'; }
check "without exclusions: the first run of ga1 copies everything" "GU 'Filme/Müll (2022)' | jq -e '.gone == 0' && rr $G1 /tmp/coldga | jq -e '.status == \"ok\"' && [ -e '/tmp/coldga/ga/Filme/Alt (2001)/dl.partial' ] && [ -e /tmp/coldga/ga/Serien/Teilbar/S2/e2.mkv ]"
check "source-excludes (CLI): a bad pattern is refused, nothing changes" "! $CLI source-excludes ga '/abs' 2>/tmp/ex.err && grep -F '/abs: no leading /' /tmp/ex.err && $CLI source-list | jq -e --arg s $GSD '.[\$s].excludes == [] and (.[\$s] | has(\"excl_at\") | not)'"
check "API source_excludes: by POST, a known source, checked patterns" "A GET \"op=source_excludes&source=$GSD&excludes=x\" | jq -e '.error == \"this needs POST\"' && A POST 'op=source_excludes&source=zzzzzz&excludes=x' | jq -e '.error == \"unknown source\"' && A POST \"op=source_excludes&source=$GSD&excludes=a%0A..%2Fb\" | jq -e '.error == \"../b: no . or .. folder\"'"
check "  refused in German" "de de_DE && mkdir -p $LANGDIR/de_DE && A POST \"op=source_excludes&source=$GSD&excludes=%2Fx\" | jq -e '.error == \"/x: kein / am Anfang (ein Pfadmuster beginnt ohnehin an der Wurzel der Freigabe)\"'; r=\$?; rm -rf $LANGDIR $DYN; [ \$r = 0 ]"
check "API source_excludes: saved, its time noted, the units placed again" "A POST \"op=source_excludes&source=$GSD&excludes=*.partial%0D%0ASerien%2FTeilbar%2FS2%2F%0A\" | jq -e '.ok and .changed and .hint == null' && $CLI source-list | jq -e --arg s $GSD '.[\$s].excludes == [\"*.partial\", \"Serien/Teilbar/S2/\"] and .[\$s].excl_at > 0' && GSRC | jq -e '.excludes == [\"*.partial\", \"Serien/Teilbar/S2/\"]'"
check "  the same again: nothing changes" "printf '*.partial\nSerien/Teilbar/S2/\n' | $CLI source-excludes ga --stdin | jq -e '.changed == false'"
check "assignment: a unit of only excluded files vanishes (marked excluded), excluded files are not counted" "GU 'Filme/Müll (2022)' | jq -e '.gone > 0 and .excluded' && [ \"\$(GU 'Filme/Alt (2001)' | jq .size)\" = \"\$(GU 'Filme/Neu (2020)' | jq .size)\" ] && [ \"\$(GU 'Serien/Teilbar' | jq .size)\" = \"\$(GU 'Filme/Neu (2020)' | jq '.size * 2')\" ] && GU 'Filme/Neu (2020)' | jq -e '.excluded == false'"
check "  only that unit is marked excluded" "j 'costrel_assign_load()' | jq -e --arg s $GSD '[.sources[\$s].units[] | select(.excluded == 1)] | length == 1'"
check "the Overview says the next run compares everything" "A GET op=status | jq -e --arg d $G1 '.disks[] | select(.id == \$d) | .pending.excl'"
check "next run: full; deleting the excluded copies is braked like any deletion (2 of 7 files)" "rr $G1 /tmp/coldga > /tmp/ex2.json; jq -e '.status == \"brake\"' /tmp/ex2.json && jq -e '.mode == \"full\" and (.mode_why | test(\"exclusions changed\"))' /var/local/costrel/run/$G1/plan.json && [ -e '/tmp/coldga/ga/Filme/Alt (2001)/dl.partial' ]"
sleep 1.1   # a run that begins in the second of the change counts as before it (a full run again)
check "released: the excluded copies are gone, the excluded unit stays for its grace period" "$CLI run-release ga1 && rr $G1 /tmp/coldga | jq -e '.status == \"warning\" and .brake == \"released\"' && [ ! -e '/tmp/coldga/ga/Filme/Alt (2001)/dl.partial' ] && [ ! -e /tmp/coldga/ga/Serien/Teilbar/S2 ] && [ -e '/tmp/coldga/ga/Filme/Müll (2022)/only.partial' ] && [ -e /tmp/coldga/ga/Serien/Teilbar/S1/e1.mkv ] && ! zcat /tmp/coldga/.costrel/manifest.tsv.gz | grep -F dl.partial"
check "  after a complete run the Overview no longer says so" "A GET op=status | jq -e --arg d $G1 '.disks[] | select(.id == \$d) | .pending.excl == false'"
mg "Filme/Neu (2020)/neu2.partial" new; cp -a /mnt/disk1/ga/. /mnt/user/ga/
check "a new excluded file is not copied" "rr $G1 /tmp/coldga | jq -e '.status == \"ok\"' && [ ! -e '/tmp/coldga/ga/Filme/Neu (2020)/neu2.partial' ]"
check "verify: excluded files are no pending change" "vv $G1 /tmp/coldga | jq -e '.status == \"ok\" and .pending == 0 and .differs == 0'"
$P/scripts/costrel-inventory --all >/dev/null 2>&1
check "restore plan: what no cold disk has and is excluded is excluded on purpose, not lost; the rest from ga1" "$P/scripts/costrel-plan --probe disk1 > /tmp/explan.json 2>/tmp/explan.err && jq -e '.sources[] | select(.share == \"ga\") | .excluded.files == 3 and .none.files == 0 and .cold[0].files == 5' /tmp/explan.json && grep -F 'plan: ga:' /tmp/explan.err | grep -F 'excluded on purpose 3 files'"
check "  the list to re-acquire leaves them out" "! grep -rF '.partial' /var/local/costrel/plan/none* 2>/dev/null"
A POST "op=source_excludes&source=$GSD&excludes=" >/dev/null

sec "history and logs (include/history.php, the History & Logs tab)"
check "event: kind, disk, status checked; only the numbers of the kind; the reason one clean line" "j '[costrel_history_event(\"x\", \"$G1\", \"ok\", [], costrel_model(), 5)[1], costrel_history_event(\"run\", \"zzzzzz\", \"ok\", [], costrel_model(), 5)[1], costrel_history_event(\"run\", \"$G1\", \"OK!\", [], costrel_model(), 5)[1], costrel_history_event(\"finish\", \"$G1\", \"finished\", [], costrel_model(), 5)[1], costrel_history_event(\"run\", \"$G1\", \"refused\", [\"copied\" => 3, \"differs\" => 1, \"mode\" => \"fast\", \"label\" => \"evil\", \"detached\" => true, \"reason\" => \"a\\nb\\x01c\"], costrel_model(), 5)[0]]' | jq -e --arg d $G1 '.[0:4] == [\"unknown kind x\", \"unknown cold disk\", \"invalid status\", \"finish has no disk\"] and .[4] == {t: 5, kind: \"run\", disk: \$d, label: \"ga1\", status: \"refused\", copied: 3, mode: \"fast\", detached: true, reason: \"a b c\"}'"
check "  a reason that is not UTF-8 becomes valid text, at most 500 characters" "j 'costrel_history_event(\"run\", \"$G1\", \"error\", [\"reason\" => \"x\\xff\" . str_repeat(\"ä\", 600)], costrel_model(), 5)[0][\"reason\"]' | jq -e 'length == 500 and startswith(\"x\\ufffd\")'"
rm -f /boot/config/plugins/costrel/history.jsonl /var/local/costrel/seen.json
check "history-add (CLI): appended, the label as it is now; the time of the plug-in in RAM" "echo '{\"reason\":\"test\"}' | $CLI history-add plug ga1 wait && $CLI history-add run $G1 ok < /dev/null && [ \$(wc -l < /boot/config/plugins/costrel/history.jsonl) = 2 ] && jq -e --arg d $G1 '.[\$d] > 0' /var/local/costrel/seen.json && $CLI history ga1 | jq -e '[.events[] | .kind] == [\"run\", \"plug\"] and .events[1].reason == \"test\" and .events[1].label == \"ga1\"'"
check "  refusals: unknown kind or disk, no JSON on stdin" "! $CLI history-add nope ga1 ok </dev/null 2>/dev/null && ! $CLI history-add run nosuch ok </dev/null 2>/dev/null && ! echo '[1' | $CLI history-add run ga1 ok 2>/dev/null && [ \$(wc -l < /boot/config/plugins/costrel/history.jsonl) = 2 ]"
check "  a torn last line (power cut) is skipped" "printf '{\"t\":1,\"kind\":\"run\"' >> /boot/config/plugins/costrel/history.jsonl && j 'count(costrel_history_load())' | grep -x 2 && $CLI history-add verify ga1 ok </dev/null && j 'count(costrel_history_load())' | grep -x 3"
check "  seen.json lost (reboot): rebuilt from the history" "rm -f /var/local/costrel/seen.json && j 'costrel_history_seen()' | jq -e --arg d $G1 '.[\$d] > 0' && [ -s /var/local/costrel/seen.json ]"
check "the status takes the last plug-in as last plugged in" "php $HERE/t.php 'costrel_history_add(\"plug\", \"$G1\", \"off\", [], 2000000000)' >/dev/null && A GET op=status | jq -e --arg d $G1 '.disks[] | select(.id == \$d) | .seen == 2000000000'"
check "the file is cut to the newest 2000 lines beyond 3000" "for k in \$(seq 1 3000); do echo '{\"t\":'\$k',\"kind\":\"run\",\"disk\":\"$G1\",\"label\":\"ga1\",\"status\":\"ok\"}'; done > /boot/config/plugins/costrel/history.jsonl && $CLI history-add run ga1 ok </dev/null && [ \$(wc -l < /boot/config/plugins/costrel/history.jsonl) = 2000 ] && head -1 /boot/config/plugins/costrel/history.jsonl | jq -e '.t == 1002'"
rm -f /boot/config/plugins/costrel/history.jsonl /var/local/costrel/seen.json
check "costrel-run refused (the disk is not attached): the refusal with its reason in the history" "! $P/scripts/costrel-run ga1 >/dev/null 2>&1 && j 'costrel_history_load()' | jq -e --arg d $G1 '.[-1] | .kind == \"run\" and .disk == \$d and .status == \"refused\" and (.reason | test(\"attached disks have the serial GASERIAL1\"))'"
check "costrel-verify refused alike" "! $P/scripts/costrel-verify ga1 >/dev/null 2>&1 && j 'costrel_history_load()' | jq -e '.[-1] | .kind == \"verify\" and .status == \"refused\"'"
check "API history: events newest first, per disk the last of each kind" "A GET op=history | jq -e --arg d $G1 '.ok and ([.events[] | .kind] == [\"verify\", \"run\"]) and ([.disks[] | select(.id == \$d)][0].last | (.run.status == \"refused\" and .verify.status == \"refused\"))'"
mkdir -p /var/log/costrel; printf 'line 1\nline 2\n' > /var/log/costrel/setup.log
check "API logs: the log files there are; log by name only" "A GET op=logs | jq -e '.ok and ([.logs[] | .name] | index(\"setup\") != null and index(\"run\") != null)' && A GET 'op=log&name=setup' | jq -e '.content == \"line 1\\nline 2\\n\" and .cut == false' && A GET 'op=log&name=../../etc/passwd' | jq -e '.error == \"no such log\"' && A GET 'op=log&name=setup.2' | jq -e '.error == \"no such log\"' && A GET 'op=log&name=restore.1' | jq -e '.error == \"no such log\"'"
check "  a long log: its end, from a whole line on" "head -c 300000 /dev/zero | tr '\\0' 'x' | fold -w 99 > /var/log/costrel/setup.log && A GET 'op=log&name=setup' | jq -e '.cut and (.content | length) <= 262144 and (.content | startswith(\"x\")) and (.content | split(\"\\n\")[0] | length) == 99'"
# shellcheck disable=SC1091,SC2034
check "log rotation: beyond the limit copied to .1 and emptied, the next line in the fresh file" "rm -f /tmp/rot.log*; head -c 2000 /dev/zero > /tmp/rot.log; ( source $P/scripts/lib/common.sh; COSTREL_LOG_MAX=1000; LOG_FILE=/tmp/rot.log; log 'after the rotation' 2>/dev/null ) && [ \$(stat -c %s /tmp/rot.log.1) = 2000 ] && grep -c . /tmp/rot.log | grep -x 1 && grep -F 'after the rotation' /tmp/rot.log"
check "  under the limit: nothing rotated" "rm -f /tmp/rot.log*; ( source $P/scripts/lib/common.sh; LOG_FILE=/tmp/rot.log; log a 2>/dev/null; log b 2>/dev/null ) && [ ! -e /tmp/rot.log.1 ] && [ \$(wc -l < /tmp/rot.log) = 2 ]"
rm -f /tmp/rot.log* /var/log/costrel/setup.log

sec "notify: the end of a job in words (include/notify.php)"
NC=$(php "$HERE/note-cases.php")
nc() { jq -e "$1" <<<"$NC"; }
check "run ok: subject, one message per line, the log line" "nc '.run_ok == [\"normal\", \"Costrel: m1 done\", [\"85 files on the disk, 21/21 units copied, 0 deleted\", \"done in 3 min - it can be removed\"], \"run: m1 done in 3 min: 85 files on the disk, 21/21 units copied, 0 deleted - it can be removed\"]'"
check "  --keep: it stays attached" "nc '.run_ok_keep[2][1] == \"done in 3 min - it stays attached\"'"
check "  brake: an alert, no log line (the brake logged it)" "nc '.run_brake == [\"alert\", \"Costrel: m1 braked\", [\"nothing was written - see /var/log/costrel/run.log\"], \"\"]'"
check "  no status: error" "nc '.run_none == [\"alert\", \"Costrel: m1 failed\", [\"status error - see /var/log/costrel/run.log\"], \"run: m1 failed (error) - the disk stays attached\"]'"
check "verify ok: what waits for the next run on a line of its own" "nc '.verify_ok_pending[2] == [\"85 files (1.05 GB) in 21/21 units, no differences\", \"3 not backed up yet (the next run)\", \"done in 3 min - it can be removed\"] and .verify_ok_pending[3] == \"verify: m1 verified in 3 min: 85 files (1.05 GB) in 21/21 units, no differences; 3 not backed up yet (the next run) - it can be removed\"'"
check "verify differs, stopped before the end: singular, the stop on a line of its own" "nc '.verify_differs_part[1] == \"Costrel: m1 - 1 file differs\" and .verify_differs_part[2] == [\"same size and time, other content: bit rot on the array or on the disk\", \"stopped after 7/21 units; the next verify continues\", \"see costrel-verify show - nothing was changed; it can be removed\"]'"
check "verify ok of a big disk: the size in TB" "nc '.verify_ok_tb[2][0] == \"429 files (7.35 TB) in 185/185 units, no differences\"'"
check "restore ok: the other disks (1 file, 4 files), never backed up on a line of its own" "nc '.restore_ok[2] == [\"27 files (3.1 GB) restored and checked\", \"still to restore: m2 (1 file), m3 (4 files)\", \"2 files were never backed up (re-acquire list)\"]'"
check "restore partial: 1 file / 2 files not readable" "nc '.restore_partial1[1] == \"Costrel: m1 restored, 1 file not readable\" and .restore_partial1[2][0] == \"1 file (3.1 GB) restored and checked\" and .restore_partialN[1] == \"Costrel: m1 restored, 2 files not readable\"'"
check "job-note (CLI): the summary on stdin, JSON out" "echo '{\"label\":\"m1\",\"files\":2,\"copied\":1,\"units\":1,\"deleted\":0}' | $CLI job-note run ok 1 '5 s' | jq -e '.level == \"normal\" and .lines == [\"2 files on the disk, 1/1 units copied, 0 deleted\", \"done in 5 s - it stays attached\"]' && ! $CLI job-note copy ok 0 x </dev/null 2>/dev/null"

sec "German messages (notifications, script lines, every message the suite produced)"
LANGDIR=/usr/local/emhttp/languages; DYN=/boot/config/plugins/dynamix/dynamix.cfg
mkdir -p "$LANGDIR/de_DE" "$(dirname "$DYN")"; printf '[display]\nlocale="de_DE"\n' > "$DYN"
: > /tmp/notify.log; LOGT=/tmp/i18n-log.txt; : > "$LOGT"
# shellcheck disable=SC2034  # LOG_FILE, CD_NOTIFY: read by log() and cd_notify()
( source "$P/scripts/lib/common.sh"; source "$P/scripts/lib/attach.sh"; costrel_dirs; LOG_FILE=$LOGT
  log "run: m1 done in 3 min: 85 files on the disk, 21/21 units copied, 0 deleted - it can be removed"
  cd_notify normal "Costrel: m1 done" "85 files on the disk, 21/21 units copied, 0 deleted<br>done in 3 min - it can be removed" ) 2>/dev/null
check "a notification in German, one message per line" "grep -F -e \$'-s\tCostrel: m1 fertig\t-d\t85 Dateien auf der Sicherung, 21/21 Einheiten kopiert, 0 gelöscht<br>fertig in 3 Min. – sie kann abgezogen werden\t' /tmp/notify.log"
check "  the log stays English" "grep -F 'run: m1 done in 3 min' $LOGT && ! grep -F 'fertig' $LOGT"
check "a job's duration in hours, the notification in German (s, Min., Std.)" "( source $P/scripts/lib/common.sh; source $P/scripts/lib/attach.sh; [ \"\$(cd_duration 1000 1059)\" = '59 s' ] && [ \"\$(cd_duration 1000 4569)\" = '59 min' ] && [ \"\$(cd_duration 1000 4570)\" = '1 h 0 min' ] && [ \"\$(cd_duration 1000 83440)\" = '22 h 54 min' ] ) && j 'costrel_tr(\"done in 22 h 54 min - it can be removed\")' | jq -e '. == \"fertig in 22 Std. 54 Min. – sie kann abgezogen werden\"' && j 'costrel_tr(\"done in 5 s - it stays attached\")' | jq -e '. == \"fertig in 5 s – sie bleibt angeschlossen\"'"
: > /tmp/notify.log
( source "$P/scripts/lib/common.sh"; source "$P/scripts/lib/attach.sh"; costrel_dirs
  cd_notify alert "Costrel: m1 not backed up" "the source share /mnt/user/Tom & Jerry <2> is missing or empty" ) 2>/dev/null
check "  each line HTML-escaped after the translation (Unraid renders HTML)" "grep -F 'die Quell-Freigabe /mnt/user/Tom &amp; Jerry &lt;2&gt; fehlt oder ist leer' /tmp/notify.log"
check "a script's last line in the GUI: time, pid, FATAL and the script's prefix dropped" "j 'costrel_script([\"bash\", \"-c\", \"echo \\\"2026-12-04 10:00:00 [12] FATAL: setup: another setup is running\\\" >&2; exit 1\"])' | jq -e '. == [1, \"another setup is running\"]'"
check "  and translated in the reply" "A POST 'op=setup&serial=NOPE&source=zzzzzz&label=x&confirm=x' | jq -e '.error == \"unbekannte Quelle\"'"
check "the History tab: a refusal's reason in German, the status as it is" "php -r 'require \"$P/include/history.php\"; costrel_history_add(\"run\", \"$G1\", \"refused\", [\"reason\" => \"0 attached disks have the serial GASERIAL1 (expected 1)\"]);' && A GET op=history | jq -e '.events[0] | .reason == \"0 angeschlossene USB-Platten haben die Seriennummer GASERIAL1 (erwartet: 1)\" and .status == \"refused\"'"
# the end of every job, in every status and variant (test/note-cases.php)
php "$HERE/note-cases.php" lines > /tmp/note-lines.txt
php "$HERE/i18n.php" corpus-strict /tmp/note-lines.txt > /tmp/note-untranslated.txt
check "every subject and line at the end of a job has German ($(wc -l < /tmp/note-lines.txt) texts)" "[ ! -s /tmp/note-untranslated.txt ]"
[ -s /tmp/note-untranslated.txt ] && sed 's/^/        untranslated: /' /tmp/note-untranslated.txt | head -40
TRS() { printf '%s' "$1" | $CLI tr; }
check "  composed lines translate as a whole" "[ \"\$(TRS 'still to restore: m2 (1 file), m3 (4 files)')\" = 'noch wiederherzustellen: m2 (1 Datei), m3 (4 Dateien)' ] && [ \"\$(TRS '85 files (1.05 GB) in 21/21 units, no differences')\" = '85 Dateien (1,05 GB) in 21/21 Einheiten, keine Abweichungen' ] && [ \"\$(TRS '/mnt/user has 0.5 GB free, the files need 12 GB')\" = '/mnt/user hat 0,5 GB frei, die Dateien brauchen 12 GB' ] && [ \"\$(TRS 'disk3 has 980 GB free, the files need 1.2 TB - costrel-restore m1 --user writes them through /mnt/user')\" = 'disk3 hat 980 GB frei, die Dateien brauchen 1,2 TB – costrel-restore m1 --user schreibt sie über /mnt/user' ] && [ \"\$(TRS '429 files (7.35 TB) in 185/185 units, no differences')\" = '429 Dateien (7,35 TB) in 185/185 Einheiten, keine Abweichungen' ] && [ \"\$(TRS 'Costrel: m1 - 1 file differs')\" = 'Costrel: m1 – 1 Datei weicht ab' ] && [ \"\$(TRS 'status interrupted - see /var/log/costrel/run.log')\" = 'Status unterbrochen – siehe /var/log/costrel/run.log' ]"
check "  reminders: one message per line, a text of its own for 1" "[ \"\$(TRS '1 unit is waiting for it')\" = '1 Einheit wartet auf sie' ] && [ \"\$(TRS '2 units are waiting for it')\" = '2 Einheiten warten auf sie' ] && [ \"\$(TRS 'the oldest change is 1 day old')\" = 'die älteste Änderung ist 1 Tag alt' ] && [ \"\$(TRS 'the oldest change is 20 days old')\" = 'die älteste Änderung ist 20 Tage alt' ] && [ \"\$(TRS 'Costrel: m4 not plugged in for 1 day')\" = 'Costrel: m4 seit 1 Tag nicht eingesteckt' ] && [ \"\$(TRS 'Costrel: m4 not plugged in for 100 days')\" = 'Costrel: m4 seit 100 Tagen nicht eingesteckt' ] && [ \"\$(TRS 'Costrel: the inventory of disk2 is 1 day old')\" = 'Costrel: das Inventar von disk2 ist 1 Tag alt' ]"
# a run refused by the array check: its messages (each in the catalog), never its stage code
cp "$U/2-disk3-missing/"*.ini /var/local/emhttp/
check "a run refused by the array check: its messages, not its stage code" "! $P/scripts/costrel-run ga1 >/dev/null 2>&1 && j 'costrel_history_load()' | jq -e '.[-1].reason == \"array check: disk3 is missing; the array is not started (ERROR:TOO_MANY_MISSING_DISKS); a restore may be needed\"'"
check "  in German in the History tab" "A GET op=history | jq -e '.events[0].reason == \"Array-Prüfung: disk3 fehlt; das Array ist nicht gestartet (ERROR:TOO_MANY_MISSING_DISKS); vielleicht ist eine Wiederherstellung nötig\"'"
check "  why a restore cannot start yet, in German" "o=\$($CLI restore-check); w=\$(jq -r .why <<<\"\$o\"); [ \"\$(TRS \"\$w\")\" = 'das Array ist nicht gestartet (disk3 fehlt): zuerst Unraids Teil – die neue Disk zuweisen, Werkzeuge > Neue Konfiguration, das Array starten, die neue Disk formatieren' ]"
cp "$U/1-normal/"*.ini /var/local/emhttp/
# every message the suite produced: a script's last line loses its prefix as in api.php
{ sed -n -e 's/^NOTIFY: //p' -e 's/^REASON: //p' -e 's/^API: //p' "$COSTREL_TEST_CORPUS"
  sed -n -E 's/^FATAL: (run|verify|restore|setup|assign|share|inventory|plan|watch|auto|trigger): /FATAL: /; s/^FATAL: //p' "$COSTREL_TEST_CORPUS"
} | grep ' ' | sort -u > /tmp/i18n-corpus.txt
php "$HERE/i18n.php" corpus /tmp/i18n-corpus.txt > /tmp/i18n-untranslated.txt
check "every message the suite produced has German ($(wc -l < /tmp/i18n-corpus.txt) distinct)" "[ ! -s /tmp/i18n-untranslated.txt ]"
[ -s /tmp/i18n-untranslated.txt ] && sed 's/^/        untranslated: /' /tmp/i18n-untranslated.txt | head -60
# every message format in the code has German - also those the suite never produces
python3 "$HERE/i18n-formats.py" "$P"/scripts/costrel-* "$P"/scripts/lib/*.sh "$P"/event/* "$P"/include/*.php > /tmp/i18n-formats.txt
php "$HERE/i18n.php" formats /tmp/i18n-formats.txt > /tmp/i18n-noformat.txt
check "every message format in the scripts and PHP has German ($(wc -l < /tmp/i18n-formats.txt) formats)" "[ ! -s /tmp/i18n-noformat.txt ]"
[ -s /tmp/i18n-noformat.txt ] && sed 's/^/        no German: /' /tmp/i18n-noformat.txt | head -40
rm -rf "$LANGDIR" "$DYN" "$LOGT"
check "back to English" "[ \"\$($CLI lang)\" = en ]"

sec "release changelog: CHANGES.next.md into costrel.plg (.github/changes-next.sh)"
CN=$(mktemp -d); mkdir -p "$CN/.github"; cp "$REPO/costrel.plg" "$REPO/CHANGES.next.md" "$CN/"; cp "$REPO/.github/changes-next.sh" "$CN/.github/"
printf '<!-- a comment line -->\n\n- Fix: A & B <b> > c\n\n' > "$CN/CHANGES.next.md"
check "notes: comment and blank lines left out"            "[ \"\$($CN/.github/changes-next.sh notes)\" = '- Fix: A & B <b> > c' ]"
check "insert: ###version right after <CHANGES>, XML-escaped, still well-formed" "$CN/.github/changes-next.sh insert 2099.01.01 && [ \"\$(grep -A2 -x '<CHANGES>' $CN/costrel.plg | tr '\n' '|')\" = '<CHANGES>|###2099.01.01|- Fix: A &amp; B &lt;b&gt; &gt; c|' ] && xmllint --noout $CN/costrel.plg"
check "insert refuses an entry that exists already"         "! $CN/.github/changes-next.sh insert 2099.01.01"
check "reset keeps the comments, then there are no notes"   "$CN/.github/changes-next.sh reset && [ \"\$(cat $CN/CHANGES.next.md)\" = '<!-- a comment line -->' ] && ! $CN/.github/changes-next.sh notes"
rm -rf "$CN"
# CI installs the packages it reads from the Containerfile (ci.yml); the pattern must still find them
CIPKG=$(awk '/--no-install-recommends/ { f = 1; next } /^[[:space:]]*&&/ { f = 0 } f' "$REPO/dev/test-image/Containerfile" | tr -d '\\' | xargs)
check "ci.yml finds the Containerfile's package list"       "[[ ' $CIPKG ' == *' php-cli '* && ' $CIPKG ' == *' shellcheck '* && ' $CIPKG ' == *' ca-certificates '* ]]"
check "ci.yml still reads it that way"                      "[ \"\$(grep -c 'no-install-recommends/ { f = 1; next }' $REPO/.github/workflows/ci.yml)\" = 2 ]"
BIMG=$(sed -n 's/^ *BUILD_IMAGE: *//p' "$REPO/.github/workflows/release.yml")
check "README.md builds in the release's pinned image"      "[ -n '$BIMG' ] && grep -F -- '$BIMG' $REPO/README.md && grep -F -- '$BIMG' $REPO/README.de.md"
check "costrel.plg carries no locally built MD5 before the first release" "grep -x '###20[0-9.a-z]*' $REPO/costrel.plg || grep -F '<!ENTITY pkgMD5    \"00000000000000000000000000000000\">' $REPO/costrel.plg"

sec "environment"
check "perl in the test image"            "command -v perl"
check "mkfs.xfs in the test image"        "command -v mkfs.xfs"

echo; echo "PASS: $PASS  FAIL: $FAIL"
[ "$FAIL" = 0 ]
