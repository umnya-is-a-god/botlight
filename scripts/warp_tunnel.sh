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
    iptables -R WARP_STRICT 1 -p udp -j REJECT || return 1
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

# On Linux the encrypted UDP packet can retain the original socket's uid.
# Match the kernel's WireGuard mark AND both UDP ports AND the IPv4 peer.
# RETURN keeps the normal destination filters in start_wp.sh in force.
allow_transport() {
    mark=$(wg show "$dev" fwmark) || return 1
    sport=$(wg show "$dev" listen-port) || return 1
    endpoint=$(wg show "$dev" endpoints | awk 'NR==1 {print $2}')
    printf '%s\n' "$mark" | grep -Eq '^0x[[:xdigit:]]{1,8}$' || return 1
    [ "$((mark))" -ne 0 ] || return 1
    [ "$sport" -gt 0 ] && [ "$sport" -le 65535 ] || return 1
    printf '%s\n' "$endpoint" | grep -Eq '^([0-9]{1,3}\.){3}[0-9]{1,3}:[1-9][0-9]{0,4}$' || return 1
    iptables -R WARP_STRICT 1 -p udp -m mark --mark "$mark" --sport "$sport" \
        -d "${endpoint%:*}/32" --dport "${endpoint##*:}" -j RETURN
}

# A missing handshake or a broken exit can be local to one anycast address.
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
    wg set "$dev" peer "$peer" endpoint "$next:2408" 2>/dev/null && allow_transport
}

# Only fixed commands, with no inherited proxy settings or account files.
as_proxy() {
    timeout -k 2 "$1" env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin \
        chroot /run/warp-check /bin/busybox su -s /bin/sh -c "$2" nobody 2>/dev/null
}

probe() {
    [ ! -s /etc/warp/disabled ] || return 1
    if ! ip link show "$dev" >/dev/null 2>&1 && ! up; then
        echo profile > "$state"
        return 1
    fi
    addr=$(ip -4 -o addr show dev "$dev" | awk 'NR==1 {split($4,a,"/"); print a[1]}')
    # Check the proxy user's route, not just the root user's interface.
    if [ -z "$addr" ] || ! allow_transport || ! ip -4 route get 1.1.1.1 uid "$(id -u nobody)" 2>/dev/null |
        grep -q " dev $dev "; then
        echo route > "$state"
        down
        return 1
    fi
    # Trigger traffic before reading the handshake on a newly started peer.
    # Go's resolver (wgcf) can succeed even when libc (microsocks) fails.
    reason=egress
    if ! as_proxy 4 'exec /getent ahostsv4 cloudflare.com' >/dev/null; then
        reason=dns
    elif trace=$(as_proxy 8 'exec /wgcf trace') &&
        printf '%s\n' "$trace" | grep -qE '^warp=(on|plus)$'; then
        reason=ok
    fi
    last=$(wg show "$dev" latest-handshakes | awk 'NR==1 && $2 ~ /^[0-9]+$/ {print $2}')
    now=$(date +%s)
    if [ "${last:-0}" -lt "$((now - 180))" ] || [ "${last:-0}" -gt "$now" ]; then
        echo handshake > "$state"
        rotate || down
        return 1
    fi
    if [ "$reason" = ok ]; then
        [ ! -s /etc/warp/disabled ] || return 1
        printf '%s\n' "$addr" > "$ready.tmp" && mv "$ready.tmp" "$ready" || return 1
        echo ok > "$state"
        return 0
    fi
    # Give a transient failure one retry before changing the endpoint.
    previous=$(cat "$state" 2>/dev/null)
    echo "$reason" > "$state"
    case "$previous" in
        dns|egress) rotate || down ;;
    esac
    return 1
}

case "${1:-}" in
    down)
        stop_proxy && down || exit 2
        rm -f "$state"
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
            rm -f "$ready"
            sleep 1
        done
        exit 2
        ;;
    *) exit 2 ;;
esac
