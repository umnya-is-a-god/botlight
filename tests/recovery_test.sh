#!/bin/bash
# Inject failures without using the host daemon, Telegram or the live updater.
set -eu
cd "$(dirname "$0")/.."
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
sed -n '/^healthy() {/,/^}/p; /^start_checked() {/,/^}/p; /^start_report() {/,/^}/p
        /^tg_draft() {/,/^}/p; /^tg_result() {/,/^}/p; /^json_str() {/,/^}/p' scripts/update.sh > "$tmp/functions"
mkdir "$tmp"/{scripts,update,bin,config} "$tmp/data" "$tmp/data/templates"
cp scripts/migrate_data.sh "$tmp/scripts/"
cd "$tmp"
# shellcheck source=/dev/null
. ./functions

# These globals are consumed by the functions extracted above.
# shellcheck disable=SC2034
pwd=$tmp _chat_id=1 _msg_id=42 backup_note="" images="new: xr"
# shellcheck disable=SC2016
echo 'if [ "$1" = rollback ]; then touch rollback; test ! -f broken; fi' > scripts/images.sh
tg() { printf '%s %s\n' "$1" "$2" > message; }
sleep() { :; }
make() { [ "$attempt" != fail ] || [ -f rollback ]; }
docker() {
    case "$*" in
        'compose config --services') printf 'php\nxr\noc\n' ;;
        'compose ps -a '*)
            if [ -f rollback ]; then
                echo "$after"
            else
                echo "$snapshot"
                return "$rc"
            fi ;;
        *) return 1 ;;
    esac
}
ok=$'php running healthy\nxr running healthy\noc running'
rc=0 attempt=ok snapshot=$ok after=$ok
healthy
snapshot='php running healthy'
if healthy >/dev/null; then exit 1; fi
snapshot=''
if healthy >/dev/null; then exit 1; fi
snapshot=$ok rc=1
if healthy >/dev/null; then exit 1; fi
rc=0 snapshot=$'php running healthy\nxr running healthy'
mkdir update/oc.disabled
healthy
echo 'ok   compose errors, empty/missing services, disabled OC'
# shellcheck disable=SC2034
cmd=2 report=''
start_report
grep -Fxq 'editMessageText {"chat_id":1,"message_id":42,"text":"bot started"}' message
# shellcheck disable=SC2034
_msg_id=''
start_report
grep -Fxq 'sendMessage {"chat_id":1,"text":"bot started"}' message
echo 'ok   startup replaces progress or sends a report when no message ID exists'
# shellcheck disable=SC2034
_msg_id=42 attempt=fail
start_report
grep -Fxq 'editMessageText {"chat_id":1,"message_id":42,"text":"START FAILED: make start failed"}' message
if grep -q 'bot started' message; then exit 1; fi
# shellcheck disable=SC2034
cmd=1 attempt=ok snapshot=$'php running healthy\nxr running unhealthy'
start_report
grep -q 'START FAILED' message
# shellcheck disable=SC2034
cmd=3 after=$'php running healthy\nxr running starting'
start_report
grep -q 'START FAILED after image rollback' message
rm rollback
after=$ok
start_report
grep -q '^editMessageText .*bot started with previous images' message
grep -q 'new images failed' message
rm rollback
touch broken
start_report
grep -q 'image rollback failed' message
echo 'ok   failed restart, update and rollback cannot report success'

# Simulate a copy that returned success but differs from the original.
# shellcheck disable=SC2016
printf '%s\n' '#!/bin/sh' 'echo bad > "$3"' > bin/cp
chmod +x bin/cp
echo original > config/pac.json
echo test > data/config.php
touch data/templates/{sing,clash}.origin.json
if PATH="$tmp/bin:$PATH" sh scripts/migrate_data.sh >/dev/null 2>&1; then exit 1; fi
test ! -e data/pac.json
grep -qx original config/pac.json
sh scripts/migrate_data.sh >/dev/null
grep -qx original data/pac.json
echo 'ok   failed copy stays unpublished and a retry installs the original'
