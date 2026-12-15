#!/bin/bash
# Exercise the wp supervisor's readiness contract without a real account,
# network, root privileges or access to the machine's WireGuard interfaces.
set -eu
cd "$(dirname "$0")/.."
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp"/{bin,run}
sed -e "s|/etc/warp|$tmp|g" -e "s|/run/warp|$tmp/run/warp|g" -e "s|/scripts/|$PWD/scripts/|g" \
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
    down) rm -f up ;;
    *) exit 1 ;;
esac
EOF
cat > bin/wg <<'EOF'
#!/bin/sh
case "$*" in
    "show wgcf-profile latest-handshakes") echo peer "$(cat handshake)" ;;
    "show wgcf-profile peers") echo peer ;;
    "show wgcf-profile endpoints") echo peer 192.0.2.1:2408 ;;
    "set wgcf-profile peer peer endpoint "*) touch rotated ;;
    *) exit 1 ;;
esac
EOF
cat > bin/wgcf <<'EOF'
#!/bin/sh
test "$1" = trace || exit 1
touch traced
cat trace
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
echo warp=on > trace
sh tunnel.sh check
test "$(cat run/warp-ready)" = 192.0.2.2
grep -qx 'Endpoint = engage.cloudflareclient.com:2408' wgcf-profile.conf
rm traced
echo eth0 > route
refused
test ! -e traced
test ! -e up
test "$(cat run/warp-state)" = route
echo wgcf-profile > route
touch no_addr
refused
test ! -e traced
rm no_addr
echo 0 > handshake
echo warp=off > trace
refused
test -f rotated
test "$(cat run/warp-state)" = handshake
rm rotated
date +%s > handshake
refused
test "$(cat run/warp-state)" = egress
test ! -e rotated
refused
test ! -e up
echo warp=plus > trace
sh tunnel.sh check
test "$(cat run/warp-state)" = ok
sh tunnel.sh down
test ! -e up
test ! -f run/warp-ready
echo 1 > disabled
rm traced
refused
test ! -e traced
test ! -e up
echo 'WARP readiness, recovery and shutdown: all passed'
