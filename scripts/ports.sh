#!/bin/sh
# Only fixed port mappings may be requested through the bot. Compose files
# stay on the host. A regular "make start" renders the last saved settings.
set -eu
cd "$(dirname "$0")/.."
switches=./update/ports
out=./docker-compose.ports.yml
ad=0
dnstt=0
if grep -qx 'ad=1' "$switches" 2>/dev/null; then ad=1; fi
if grep -qx 'dnstt=1' "$switches" 2>/dev/null; then dnstt=1; fi

render() {
    {
        if [ "$ad" = 1 ] || [ "$dnstt" = 1 ]; then
            echo "services:"
            if [ "$ad" = 1 ]; then printf '  ad:\n    ports:\n      - "853:853"\n'; fi
            if [ "$dnstt" = 1 ]; then printf '  dnstt:\n    ports:\n      - "53:53/udp"\n'; fi
        fi
    } > "$out.new"
    mv -f "$out.new" "$out"
}

if [ "$#" = 0 ]; then render; exit 0; fi
old_ad=$ad
old_dnstt=$dnstt
case "$1:${2:-}" in
    ad:0|ad:1) ad=$2; port=853; proto=tcp ;;
    dnstt:0|dnstt:1) dnstt=$2; port=53; proto=udp ;;
    *) exit 2 ;;
esac
service=$1
apply() {
    docker compose --env-file ./.env --env-file ./override.env up -d --no-deps --force-recreate \
        --no-build --pull never "$service" || return 1
    # Compare actual published bindings, not the desired Compose configuration.
    id=$(docker compose ps -q "$service") && [ -n "$id" ] || return 1
    bound=$(docker inspect -f "{{if index .NetworkSettings.Ports \"$port/$proto\"}}1{{else}}0{{end}}" "$id") || return 1
    [ "$bound" = "$1" ] || return 1
    for _ in $(seq 1 20); do
        if [ "$service" = ad ]; then
            if docker compose exec -T ad env -u http_proxy -u HTTP_PROXY wget -q -S --spider -T 2 http://127.0.0.1/ 2>&1 | grep -Eq 'HTTP/[^ ]+ (2|3|401|403)'; then return 0; fi
        elif docker compose exec -T dnstt pgrep sshd >/dev/null; then
            # The tunnel daemon is normally started by service.php at boot.
            docker compose exec -T php php service.php dnstt || return 1
            return 0
        fi
        sleep 1
    done
    return 1
}

tmp=$(mktemp ./update/.ports.XXXXXX)
trap 'rm -f "$tmp"' EXIT
{
    if [ "$ad" = 1 ]; then echo ad=1; fi
    if [ "$dnstt" = 1 ]; then echo dnstt=1; fi
} > "$tmp"
render
if apply "$2" && mv -fT "$tmp" "$switches"; then exit 0; fi
ad=$old_ad
dnstt=$old_dnstt
render
if [ "$service" = ad ]; then prior=$ad; else prior=$dnstt; fi
if apply "$prior"; then exit 3; fi
exit 4
