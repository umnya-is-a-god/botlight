#!/bin/bash
# Exercise the wp supervisor's readiness contract without a real account,
# network, root privileges or access to the machine's WireGuard interfaces.
set -eu
cd "$(dirname "$0")/.."
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp"/{bin,run}
sed -e "s|/etc/warp|$tmp|g" -e "s|/run/warp|$tmp/run/warp|g" -e "s|/scripts/|$PWD/scripts/|g" \
    -e "s|PATH=/usr/sbin:|PATH=$tmp/bin:/usr/sbin:|g" \
    scripts/warp_tunnel.sh > "$tmp/tunnel.sh"
cd "$tmp"
export PATH="$tmp/bin:$PATH"
cat > wgcf-profile.conf <<'EOF'
[Interface]
Address = 192.0.2.2/32, ::1/128
[Peer]
AllowedIPs = 0.0.0.0/0, ::/0
Endpoint = engage.cloudflareclient.com:2408
EOF
cat > bin/ip <<'EOF'
#!/bin/sh
case "$*" in
    "link show wgcf-profile") test -f up ;;
    "-4 -o addr show dev wgcf-profile") test -f no_addr || echo "1: wgcf-profile inet 192.0.2.2/32" ;;
    "-4 route get 1.1.1.1 uid "*) echo "1.1.1.1 dev $(cat route) table 51820" ;;
    *) exit 1 ;;
esac
EOF
cat > bin/wg-quick <<'EOF'
#!/bin/sh
case "$1" in
    up)
        grep -qx 'Endpoint = 192.0.2.1:2408' "$2" &&
            grep -qx 'PersistentKeepalive = 25' "$2" && touch up ;;
    down) test ! -e allowed || exit 1; rm -f up ;;
    *) exit 1 ;;
esac
EOF
cat > bin/wg <<'EOF'
#!/bin/sh
case "$*" in
    "show wgcf-profile latest-handshakes") echo peer "$(cat handshake)" ;;
    "show wgcf-profile peers") echo peer ;;
    "show wgcf-profile fwmark") cat mark ;;
    "show wgcf-profile listen-port") echo 49777 ;;
    "show wgcf-profile endpoints") echo peer "$(cat endpoint)" ;;
    "set wgcf-profile peer peer endpoint "*:2408)
        touch rotated
        echo "$6" > endpoint ;;
    *) exit 1 ;;
esac
EOF
cat > bin/iptables <<'EOF'
#!/bin/sh
case "$*" in
    "-R WARP_STRICT 1 -p udp -j REJECT") rm -f allowed ;;
    "-R WARP_STRICT 1 -p udp -m mark --mark 0xca6c --sport 49777 -d "*" --dport 2408 -j RETURN")
        test ! -f filter_failed || exit 1
        echo "$*" > allowed ;;
    *) exit 1 ;;
esac
EOF
cat > bin/chroot <<'EOF'
#!/bin/sh
test -s allowed || exit 1
test -z "${HTTPS_PROXY:-}" || exit 1
test "$1" = "$PWD/run/warp-check" || exit 1
shift
case "$*" in
    "/bin/busybox su -s /bin/sh -c exec /wgcf trace nobody")
        touch traced
        cat trace
        test ! -f trace_failed ;;
    "/bin/busybox su -s /bin/sh -c exec /getent ahostsv4 cloudflare.com nobody")
        test ! -f dns_failed ;;
    *) exit 1 ;;
esac
EOF
cat > bin/getent <<'EOF'
#!/bin/sh
test "$1" = ahostsv4 && echo '192.0.2.1 STREAM engage.cloudflareclient.com'
EOF
chmod +x bin/*
refused() {
    rc=0
    sh tunnel.sh check || rc=$?
    test "$rc" = 2
    test ! -f run/warp-ready
}
echo wgcf-profile > route
echo 0xca6c > mark
echo 192.0.2.1:2408 > endpoint
export HTTPS_PROXY=http://proxy.invalid
date +%s > handshake
echo warp=on > trace
sh tunnel.sh check
test "$(cat run/warp-ready)" = 192.0.2.2
grep -Fq -- '-d 192.0.2.1/32 --dport 2408 -j RETURN' allowed
grep -qx 'Endpoint = engage.cloudflareclient.com:2408' wgcf-profile.conf
rm traced
echo eth0 > route
refused
test ! -e traced
test ! -e up
test "$(cat run/warp-state)" = route
echo wgcf-profile > route
for bad in off 0x0 invalid; do
    echo "$bad" > mark
    refused
    test ! -e allowed
    test ! -e traced
done
echo 0xca6c > mark
echo '(none)' > endpoint
refused
test ! -e allowed
echo 192.0.2.1:2408 > endpoint
touch filter_failed
refused
test ! -e allowed
test ! -e traced
rm filter_failed
touch no_addr
refused
test ! -e traced
rm no_addr
echo 0 > handshake
# A trace cannot override a missing or stale WireGuard handshake.
refused
test -f rotated
test "$(cat run/warp-state)" = handshake
grep -Fq -- '-d 162.159.192.1/32 --dport 2408 -j RETURN' allowed
test "$(wc -l < allowed)" -eq 1
rm rotated
echo "$(($(date +%s) - 181))" > handshake
refused
test -f rotated
grep -Fq -- '-d 162.159.193.1/32 --dport 2408 -j RETURN' allowed
rm rotated
date +%s > handshake
echo warp=off > trace
refused
test "$(cat run/warp-state)" = egress
test ! -e rotated
refused
test -f rotated
test -e up
rm rotated
echo warp=plus > trace
sh tunnel.sh check
test "$(cat run/warp-state)" = ok
# A failed trace is not healthy even if it printed a success line first.
touch trace_failed
refused
test "$(cat run/warp-state)" = egress
rm trace_failed
sh tunnel.sh check
# Do not let a successful Go lookup mask a failure in the proxy's resolver.
rm traced
touch dns_failed
refused
test "$(cat run/warp-state)" = dns
test ! -e traced
test ! -e rotated
refused
test -f rotated
rm rotated dns_failed
sh tunnel.sh check
test "$(cat run/warp-state)" = ok
test "$(cat run/warp-ready)" = 192.0.2.2
# Do not overwrite or replace an explicitly configured peer.
sed -i 's/engage.cloudflareclient.com/192.0.2.1/' wgcf-profile.conf
echo warp=off > trace
refused
refused
test ! -e rotated
test ! -e up
echo warp=on > trace
sh tunnel.sh check
sh tunnel.sh down
test ! -e allowed
test ! -e up
test ! -f run/warp-ready
echo 1 > disabled
rm traced
refused
test ! -e traced
test ! -e up
echo 'WARP readiness, recovery and shutdown: all passed'
