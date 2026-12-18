#!/bin/bash
# scripts/update.sh with docker, make, git and curl replaced by stubs that
# log their calls: a command it does not know must not stop the containers,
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

PATH="$tmp/bin:$PATH" bash "$tmp/scripts/update.sh" > /dev/null 2>&1 &
sleep 2
printf 'rm -rf /' > "$tmp/update/pipe"
sleep 3
check 'unknown command: containers not stopped' not_called 'docker compose down'
check 'unknown command: dropped from the pipe' test ! -s "$tmp/update/pipe"

printf 'ad:1' > "$tmp/update/pipe"
sleep 2
check 'publish only AdGuard' called 'make port-apply S=ad OPEN=1'
check 'back to ports' grep -qx '0:ports' "$tmp/update/menu"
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

printf '2' > "$tmp/update/pipe"
sleep 3
check 'restart (2): containers stopped' called 'docker compose down'
check 'restart (2): started again' called 'make start'
check 'restart (2): no backup' not_called 'backup sent'
check 'restart (2): the bot told it starts for a host command' test -e "$tmp/update/restarting"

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
printf '1' > "$tmp/update/pipe"
sleep 6
check 'update (1), new commits: backup sent' called 'backup sent'
check 'update (1), new commits: containers stopped' called 'docker compose down'
check 'update (1), new commits: backup before the stop' \
    test "$(grep -n -m1 'backup sent' "$tmp/calls" | cut -d: -f1)" -lt "$(grep -n -m1 'docker compose down' "$tmp/calls" | cut -d: -f1)"
check 'update (1), new commits: started again' called 'make start'

[ "$failed" -eq 0 ] && echo "all passed" || echo "$failed failed"
exit "$failed"
