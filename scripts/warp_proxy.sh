#!/bin/sh
# The SOCKS uid may only send client replies and WireGuard's encrypted
# transport outside the tunnel, even while wg-quick removes the device.
set -eu
umask 022
port=${SOCKS_PORT:-1080}
case "$port" in ''|*[!0-9]*) exit 1 ;; esac
uid=$(id -u nobody)
[ "$uid" -gt 0 ]
# Rule 1 is reserved for the current peer. warp_tunnel.sh replaces it
# atomically. The last rule always rejects any other off-tunnel traffic.
iptables -N WARP_STRICT 2>/dev/null || iptables -F WARP_STRICT
iptables -A WARP_STRICT -p udp -j REJECT
iptables -A WARP_STRICT -j REJECT
# Before the general loopback and ESTABLISHED rules in start_wp.sh.
iptables -I OUTPUT 1 -m owner --uid-owner "$uid" ! -o wgcf-profile -j WARP_STRICT
iptables -I OUTPUT 1 -p tcp --sport "$port" -m conntrack --ctstate ESTABLISHED --ctdir REPLY -j ACCEPT
if [ -e /proc/net/if_inet6 ]; then
    ip6tables -I OUTPUT 1 -m owner --uid-owner "$uid" -j DROP
fi

# Separate jails with the same DNS, uid and egress rules. Keep the health
# tools outside the proxy. Registration and sshd keep Docker DNS.
root=/run/warp-socks
probe=/run/warp-check
for jail in "$root" "$probe"; do
    mkdir -p "$jail/bin" "$jail/lib" "$jail/etc"
    cp /bin/busybox "$jail/bin/"
    ln -sf busybox "$jail/bin/sh"
    cp -L /lib/ld-musl-*.so.1 "$jail/lib/"
    printf 'nameserver 1.1.1.1\nnameserver 1.0.0.1\noptions timeout:2 attempts:2 rotate\n' > "$jail/etc/resolv.conf"
    grep '^nobody:' /etc/passwd > "$jail/etc/passwd"
    chmod 755 "$jail"
done
cp /usr/bin/microsocks "$root/"
cp /usr/bin/getent /usr/bin/wgcf "$probe/"
mkdir -p "$probe/etc/ssl/certs"
cp /etc/ssl/certs/ca-certificates.crt "$probe/etc/ssl/certs/"
# The PHP worker holds this same volume lock throughout a profile change.
# Its connect/down commands control readiness while the periodic probe waits.
rm -f /run/warp-ready /run/warp-socks.pid /run/warp-state
child=''
bound=''
next=0
failures=0
stop() {
    if [ -n "$child" ]; then
        kill "$child" 2>/dev/null || :
        wait "$child" || :
        child=''
    fi
    rm -f /run/warp-socks.pid
}
trap 'stop; exit 0' TERM INT
while :; do
    if [ -s /etc/warp/disabled ]; then
        # Keep the container and SSH up. Do not retry the tunnel while off.
        if [ "$next" != -1 ]; then
            stop
            if flock -n /etc/warp/.warp-registration.lock sh /scripts/warp_tunnel.sh down; then
                next=-1
                failures=0
            fi
        fi
        sleep 1
        continue
    fi
    if [ "$(date +%s)" -ge "$next" ]; then
        rc=0
        flock -n /etc/warp/.warp-registration.lock sh /scripts/warp_tunnel.sh check || rc=$?
        case "$rc" in
            0) failures=0; next=$(($(date +%s) + 30)) ;;
            1) : ;; # registration in progress
            *)
                # Retry quickly after a peer change. Slow down on a prolonged outage.
                failures=$((failures + 1))
                delay=10
                if [ "$failures" -ge 14 ]; then delay=180
                elif [ "$failures" -ge 7 ]; then delay=60
                fi
                next=$(($(date +%s) + delay))
                ;;
        esac
    fi
    [ ! -s /etc/warp/disabled ] || continue
    addr=$(cat /run/warp-ready 2>/dev/null || :)
    case "$addr" in *[!0-9.]*) addr='' ;; esac
    if [ -n "$child" ] && { [ "$bound" != "$addr" ] || ! kill -0 "$child" 2>/dev/null; }; then
        stop
    fi
    if [ -z "$child" ] && [ -n "$addr" ]; then
        bound=$addr
        env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin chroot "$root" /bin/busybox su -s /bin/sh \
            -c "exec /microsocks -q -p $port -b $bound" nobody &
        child=$!
        echo "$child" > /run/warp-socks.pid
    fi
    sleep 1
done
