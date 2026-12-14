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
printf 'nameserver 1.1.1.1\n' > "$root/etc/resolv.conf"
grep '^nobody:' /etc/passwd > "$root/etc/passwd"
chmod 755 "$root"
exec chroot "$root" /bin/busybox su -s /bin/sh -c "exec /microsocks -p $port -b 0.0.0.0" nobody
