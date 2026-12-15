#!/bin/sh
# The SOCKS process has its own uid. Only replies to SOCKS clients may
# bypass the tunnel, including while wg-quick removes routes or the device.
set -eu
umask 022
port=${SOCKS_PORT:-1080}
case "$port" in ''|*[!0-9]*) exit 1 ;; esac
uid=$(id -u nobody)
[ "$uid" -gt 0 ]
# Before the general loopback and ESTABLISHED rules in start_wp.sh.
iptables -I OUTPUT 1 -m owner --uid-owner "$uid" ! -o wgcf-profile -j REJECT
iptables -I OUTPUT 1 -p tcp --sport "$port" -m conntrack --ctstate ESTABLISHED --ctdir REPLY -j ACCEPT
if [ -e /proc/net/if_inet6 ]; then
    ip6tables -I OUTPUT 1 -m owner --uid-owner "$uid" -j DROP
fi

# Isolate DNS too. Only microsocks uses this resolver through WireGuard.
# wgcf and sshd keep Docker DNS for registration and recovery.
root=/run/warp-socks
mkdir -p "$root"
mkdir -p "$root/bin" "$root/lib" "$root/etc"
cp /bin/busybox "$root/bin/"
ln -sf busybox "$root/bin/sh"
cp -L /lib/ld-musl-*.so.1 "$root/lib/"
cp /usr/bin/microsocks "$root/"
printf 'nameserver 1.1.1.1\nnameserver 1.0.0.1\noptions timeout:2 attempts:2\n' > "$root/etc/resolv.conf"
grep '^nobody:' /etc/passwd > "$root/etc/passwd"
chmod 755 "$root"
# The PHP worker holds this same volume lock throughout a profile change.
# Its connect/down commands control readiness while the periodic probe waits.
rm -f /run/warp-ready /run/warp-socks.pid /run/warp-state
child=''
bound=''
next=0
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
            fi
        fi
        sleep 1
        continue
    fi
    if [ "$(date +%s)" -ge "$next" ]; then
        rc=0
        flock -n /etc/warp/.warp-registration.lock sh /scripts/warp_tunnel.sh check || rc=$?
        case "$rc" in
            0) next=$(($(date +%s) + 30)) ;;
            1) : ;; # registration in progress
            *) next=$(($(date +%s) + 60)) ;;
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
        chroot "$root" /bin/busybox su -s /bin/sh -c "exec /microsocks -q -p $port -b $bound" nobody &
        child=$!
        echo "$child" > /run/warp-socks.pid
    fi
    sleep 1
done
