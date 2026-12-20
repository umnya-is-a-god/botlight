#!/bin/bash
# scripts/update.sh with docker, git and curl stubs and a make wrapper
# that logs its calls: an unknown command must not stop the containers,
# a restart (2) must; an update (1) or images (3) with nothing new must not,
# and asks for no backup; an update with something new asks for one before
# the containers stop.
cd "$(dirname "$0")/.." || exit 1
tmp=$(mktemp -d)
trap 'kill "$bot" 2> /dev/null; pkill -f "$tmp/scripts/update.sh" 2> /dev/null; rm -rf "$tmp"' EXIT
mkdir -p "$tmp/scripts" "$tmp/update" "$tmp/bin"
cp scripts/update.sh scripts/images.sh "$tmp/scripts/"
for c in docker make git curl; do
    printf '#!/bin/sh\necho "%s $*" >> "%s/calls"\n' "$c" "$tmp" > "$tmp/bin/$c"
    chmod +x "$tmp/bin/$c"
done
# HEAD and the branch upstream are the same commit: nothing new to install
# shellcheck disable=SC2016 # $1 is the stub's argument
printf '[ "$1" = rev-parse ] && echo 0123abcd\n' >> "$tmp/bin/git"
cat >> "$tmp/bin/curl" <<'STUB'
while [ "$#" -gt 1 ] && [ "$1" != "-K" ]; do shift; done
[ "$1" = "-K" ] || exit 1
method=$(sed 's|.*/||;s/"$//' "$2")
printf '%s %s\n' "$method" "$(cat)" >> telegram
if [ "$method" = editMessageText ] && [ -f reject-edit ]; then
    echo '{"ok":false}'
else
    echo '{"ok":true,"result":{}}'
fi
STUB
cat >> "$tmp/bin/make" <<'STUB'
# Like GNU Make, fail if the updater leaves us a broken output stream.
echo "make $*" || exit 1
echo "make $*" >&2 || exit 1
if [ "$1" = start ]; then exec "$TEST_MAKE" start; fi
if [ "$1" = port-apply ] && [ -f fail-port ]; then exit 1; fi
STUB
cat >> "$tmp/bin/docker" <<'STUB'
case "$*" in
    "image inspect --format {{.Id}} "*) echo image1 ;;
    "compose config --services") printf 'php\nxr\n' ;;
    "compose ps -a "*) printf 'php running healthy\nxr running healthy\n' ;;
esac
STUB
: > "$tmp/calls"
failed=0
# check DESCRIPTION COMMAND...: ok when the command succeeds
check() {
    local what="$1"
    shift
    if "$@"; then echo "ok   $what"; else echo "FAIL $what"; failed=$((failed + 1)); fi
}
# shellcheck disable=SC2317,SC2329 # called through check
called() { grep -q "$1" "$tmp/calls"; }
# shellcheck disable=SC2317,SC2329
not_called() { ! called "$1"; }

# The old updater reads the new makefile once before re-executing itself.
# Make 4.3 decides whether to print directory banners before reading any
# makefile. Check recipe echoes here and exercise nested Make below.
TEST_MAKE=$(command -v make)
export TEST_MAKE
cp makefile VERSION "$tmp/"
mkdir "$tmp/config"
touch "$tmp/scripts/migrate_data.sh" "$tmp/scripts/ports.sh" "$tmp/update/restarting"
if ! (cd "$tmp" && PATH="$tmp/bin:$PATH" IMAGE_TAG=test IP=192.0.2.1 "$TEST_MAKE" start > /dev/full); then
    echo 'FAIL make start during upgrade'
    exit 1
fi
check 'upgrade from old updater: Compose ran' called 'docker compose .* up -d'
rm "$tmp/update/restarting"
: > "$tmp/calls"

# the bot's side of a backup (Bot::hostBackup): answers a request, logged
# among the calls
while :; do
    if [ "$(cat "$tmp/update/backup" 2> /dev/null)" = request ]; then
        echo "backup sent" >> "$tmp/calls"
        printf 'sent' > "$tmp/update/backup"
    fi
    sleep 0.2
done &
bot=$!

# Run the real nested "make start" after losing both SSH output streams.
PATH="$tmp/bin:$PATH" MAKELEVEL=1 IMAGE_TAG=test IP=192.0.2.1 bash "$tmp/scripts/update.sh" > /dev/full 2>&1 &
sleep 2
printf 'rm -rf /' > "$tmp/update/pipe"
sleep 3
check 'unknown command: containers not stopped' not_called 'docker compose down'
check 'unknown command: dropped from the pipe' test ! -s "$tmp/update/pipe"

port_request() {
    : > "$tmp/telegram"
    : > "$tmp/update/menu"
    printf '1:test' > "$tmp/update/key"
    printf '{"chat_id":1,"message_id":%s}' "$2" > "$tmp/update/curl"
    printf '%s' "$1" > "$tmp/update/pipe"
    for _ in {1..50}; do
        if [ -s "$tmp/update/menu" ]; then break; fi
        sleep 0.1
    done
    check "$1: back to ports" grep -qx '1:ports' "$tmp/update/menu"
}
port_request ad:1 41
check 'publish only AdGuard' called 'make port-apply S=ad OPEN=1'
check 'opening replaces progress' test "$(cat "$tmp/telegram")" = 'editMessageText {"chat_id":1,"message_id":41,"text":"ad: port published"}'
port_request ad:0 42
check 'closing replaces progress without a duplicate' test "$(cat "$tmp/telegram")" = 'editMessageText {"chat_id":1,"message_id":42,"text":"ad: port closed"}'
touch "$tmp/reject-edit"
port_request dnstt:0 43
check 'rejected edit sends the result separately' grep -Fxq 'sendMessage {"chat_id":1,"text":"dnstt: port closed"}' "$tmp/telegram"
touch "$tmp/fail-port"
port_request dnstt:1 null
check 'no message id: send only the failure' test "$(cat "$tmp/telegram")" = 'sendMessage {"chat_id":1,"text":"dnstt: port change failed, check service and bindings"}'
printf 'xr:1' > "$tmp/update/pipe"
sleep 2
check 'no arbitrary service' not_called 'make port-apply S=xr'
check 'no project restart for ports' not_called 'docker compose down'

printf '{"chat_id":1,"message_id":42}' > "$tmp/update/curl"
printf '4' > "$tmp/update/pipe"
sleep 2
check 'OC returns to original message' grep -qx '1:oc:42' "$tmp/update/menu"
check 'OC stopped' called 'docker compose stop oc'
check 'disabled state saved' test -d "$tmp/update/oc.disabled"
echo 'case "$*" in *"ps --status running --services oc") echo oc ;; esac' >> "$tmp/bin/docker"
printf '5' > "$tmp/update/pipe"
sleep 2
check 'OC started' called 'make oc-start'
check 'disabled state cleared' test ! -d "$tmp/update/oc.disabled"
check 'OC switch leaves other services running' not_called 'docker compose down'

rm "$tmp/reject-edit"
: > "$tmp/telegram"
printf '1:test' > "$tmp/update/key"
printf '{"chat_id":1,"message_id":44}' > "$tmp/update/curl"
printf '2' > "$tmp/update/pipe"
sleep 3
check 'restart (2): containers stopped' called 'docker compose down'
check 'restart (2): started again' called 'make start'
check 'restart (2): nested Make started Compose with closed output' called 'docker compose .* up -d'
check 'restart (2): no backup' not_called 'backup sent'
check 'restart (2): the bot told it starts for a host command' test -e "$tmp/update/restarting"
check 'restart (2): progress becomes the final report' test "$(tail -2 "$tmp/telegram")" = \
'editMessageText {"chat_id":1,"message_id":44,"text":"checking the containers"}
editMessageText {"chat_id":1,"message_id":44,"text":"bot started"}'
check 'restart (2): no duplicate result' test "$(grep -c '^sendMessage ' "$tmp/telegram")" = 0

# new images (3) when the registry has nothing new: nothing is stopped
: > "$tmp/calls"
rm -f "$tmp/update/restarting"
sleep 2
printf '3' > "$tmp/update/pipe"
sleep 4
check 'images (3), nothing new: images asked for' called 'docker pull'
check 'images (3), nothing new: containers not stopped' not_called 'docker compose down'
check 'images (3), nothing new: menu back' grep -qx '0:config' "$tmp/update/menu"
check 'images (3), nothing new: no backup' not_called 'backup sent'
check 'images (3), nothing new: not restarted' test ! -e "$tmp/update/restarting"

# an update (1) with no new commits: nothing is stopped, the menu comes back
: > "$tmp/calls"
: > "$tmp/update/menu"
printf '1' > "$tmp/update/pipe"
sleep 3
check 'update (1), nothing new: fetched' called 'git fetch'
check 'update (1), nothing new: containers not stopped' not_called 'docker compose down'
check 'update (1), nothing new: menu back' grep -qx '0:update' "$tmp/update/menu"
check 'update (1), nothing new: no backup' not_called 'backup sent'

# an update (1) with new commits: a backup first, then the containers stop
# shellcheck disable=SC2016
printf '#!/bin/sh\necho "git $*" >> "%s/calls"\ncase "$*" in\n    "rev-parse -q --verify HEAD") echo aaaa ;;\n    rev-parse*) echo bbbb ;;\nesac\n' "$tmp" > "$tmp/bin/git"
: > "$tmp/calls"
touch "$tmp/reject-edit"
: > "$tmp/telegram"
printf '1:test' > "$tmp/update/key"
printf '{"chat_id":1,"message_id":45}' > "$tmp/update/curl"
printf '1' > "$tmp/update/pipe"
sleep 6
check 'update (1), new commits: backup sent' called 'backup sent'
check 'update (1), new commits: containers stopped' called 'docker compose down'
check 'update (1), new commits: backup before the stop' \
    test "$(grep -n -m1 'backup sent' "$tmp/calls" | cut -d: -f1)" -lt "$(grep -n -m1 'docker compose down' "$tmp/calls" | cut -d: -f1)"
check 'update (1), new commits: started again' called 'make start'
check 'update (1): rejected edit preserves update and backup details' test "$(tail -2 "$tmp/telegram")" = \
'editMessageText {"chat_id":1,"message_id":45,"text":"bot started\n\nupdated\nbackup: sent"}
sendMessage {"chat_id":1,"text":"bot started\n\nupdated\nbackup: sent"}'

[ "$failed" -eq 0 ] && echo "all passed" || echo "$failed failed"
exit "$failed"
