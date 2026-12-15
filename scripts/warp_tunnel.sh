#!/bin/sh
# Called under the same lock by the wp monitor and the registration worker.
# Keep the wgcf profile portable. Only the runtime copy pins an IPv4 peer.
set -u
umask 077
cd /etc/warp || exit 2
dev=wgcf-profile
conf="$dev.conf"
ready=/run/warp-ready
state=/run/warp-state

stop_proxy() {
    rm -f "$ready"
    for _ in 1 2 3; do
        [ -s /run/warp-socks.pid ] || return 0
        sleep 1
    done
    [ ! -s /run/warp-socks.pid ]
}

down() {
    ip link show "$dev" >/dev/null 2>&1 || return 0
    timeout -k 3 20 wg-quick down "$conf" >/dev/null 2>&1
    ! ip link show "$dev" >/dev/null 2>&1
}

up() (
    sh /scripts/warp_profile.sh "$conf" || exit 1
    dir=$(mktemp -d /run/warp.XXXXXX) || exit 1
    trap 'rm -rf "$dir"' EXIT
    endpoint=$(awk '/^Endpoint[ \t]*=/ {print $NF; exit}' "$conf")
    case "$endpoint" in
        engage.cloudflareclient.com:*)
            # wg can select AAAA on a host with no working IPv6 route.
            ip=$(timeout 5 getent ahostsv4 engage.cloudflareclient.com 2>/dev/null |
                awk '$1 ~ /^[0-9.]+$/ {print $1; exit}')
            sed "s/^Endpoint[[:space:]]*=.*/Endpoint = ${ip:-162.159.192.1}:${endpoint##*:}/" "$conf" > "$dir/$conf" || exit 1
            ;;
        *) cp "$conf" "$dir/$conf" || exit 1 ;;
    esac
    timeout -k 3 25 wg-quick up "$dir/$conf" >/dev/null 2>&1
)

# A missing handshake can be local to a single Cloudflare anycast address.
# Change only the peer endpoint, keeping the keys, routes and filters intact.
rotate() {
    grep -Eq '^Endpoint[[:space:]]*=[[:space:]]*engage\.cloudflareclient\.com:2408$' "$conf" || return 1
    peer=$(wg show "$dev" peers | head -n 1)
    current=$(wg show "$dev" endpoints | awk 'NR==1 {print $2}')
    [ -n "$peer" ] || return 1
    case "$current" in
        162.159.192.1:2408) next=162.159.193.1 ;;
        162.159.193.1:2408) next=162.159.204.1 ;;
        162.159.204.1:2408) next=188.114.96.1 ;;
        188.114.96.1:2408) next=188.114.97.1 ;;
        188.114.97.1:2408) next=188.114.98.1 ;;
        188.114.98.1:2408) next=188.114.99.1 ;;
        *) next=162.159.192.1 ;;
    esac
    wg set "$dev" peer "$peer" endpoint "$next:2408" 2>/dev/null
}

probe() {
    [ ! -s /etc/warp/disabled ] || return 1
    if ! ip link show "$dev" >/dev/null 2>&1 && ! up; then
        echo profile > "$state"
        return 1
    fi
    addr=$(ip -4 -o addr show dev "$dev" | awk 'NR==1 {split($4,a,"/"); print a[1]}')
    # Check the proxy user's route, not just the root user's interface.
    if [ -z "$addr" ] || ! ip -4 route get 1.1.1.1 uid "$(id -u nobody)" 2>/dev/null |
        grep -q " dev $dev "; then
        echo route > "$state"
        down
        return 1
    fi
    if timeout -k 2 8 wgcf trace 2>/dev/null | grep -qE '^warp=(on|plus)$'; then
        printf '%s\n' "$addr" > "$ready.tmp" && mv "$ready.tmp" "$ready" || return 1
        echo ok > "$state"
        return 0
    fi
    last=$(wg show "$dev" latest-handshakes | awk 'NR==1 {print $2}')
    if [ "${last:-0}" -lt "$(($(date +%s) - 180))" ]; then
        echo handshake > "$state"
        rotate || down
    else
        # The peer answered but Cloudflare did not confirm an exit.
        if [ "$(cat "$state" 2>/dev/null)" = egress ]; then down; fi
        echo egress > "$state"
    fi
    return 1
}

case "${1:-}" in
    down)
        stop_proxy && down || exit 2
        ;;
    check)
        # One attempt per monitor tick. Exit 1 is reserved for a busy flock.
        probe || { rm -f "$ready"; exit 2; }
        ;;
    connect)
        # During registration the monitor is paused, the proxy loop is not.
        for _ in 1 2 3; do
            if probe; then
                for _ in 1 2 3 4; do
                    [ -s /run/warp-socks.pid ] && exit 0
                    sleep 1
                done
                exit 2
            fi
            sleep 1
        done
        exit 2
        ;;
    *) exit 2 ;;
esac
