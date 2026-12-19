#!/bin/bash
# Exercise the installer without root, public sockets or changes to host services.
set -eu
cd "$(dirname "$0")/.."
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
export UNIT_DIR="$tmp/units" PATH="$tmp/bin:$PATH"
mkdir "$UNIT_DIR" "$tmp/bin"
cat > "$tmp/bin/fake" <<'STUB'
#!/bin/bash
set -eu
cd "$UNIT_DIR"
case "${0##*/}" in
    id) echo 0 ;;
    timeout) test ! -f unreachable ;;
    sleep|socat) exit 0 ;;
    ip) echo '192.0.2.1 dev eth0 src 192.0.2.9' ;;
    ss)
        case "$3" in -lnup) proto=udp ;; -lntp) proto=tcp ;; *) exit 2 ;; esac
        port=${4##*:}
        if [ "$proto-$port" = udp-53 ]; then
            echo 'UNCONN 0 0 127.0.0.53:53 0.0.0.0:* users:(("dns",pid=10,fd=3))'
        fi
        if [ -e "busy-$port" ]; then
            echo "LISTEN 0 0 0.0.0.0:$port 0.0.0.0:* users:((other,pid=11,fd=3))"
        fi
        if [[ ( -e "bridge-$proto-$port.service.active" || -e "vpnbot-mirror-$proto-$port.service.active" ) && ! -e "unbound-$port" ]]; then
            echo "LISTEN 0 0 0.0.0.0:$port 0.0.0.0:* users:((socat,pid=42,fd=3))"
        fi ;;
    systemctl)
        echo "$*" >> calls
        cmd=$1
        shift
        for u in "$@"; do
            [[ "$u" = *.service ]] || continue
            case "$cmd" in
                is-active) test -f "$u.active" ;;
                is-enabled) test -f "$u.enabled" ;;
                show) if [ -f "$u.active" ]; then echo 42; else echo 0; fi ;;
                enable) touch "$u.enabled" ;;
                disable) rm -f "$u.active" "$u.enabled" ;;
                start|restart)
                    if [ -f "fail-$u" ]; then rm "fail-$u"; exit 1; fi
                    if [[ "$u" = bridge-* && -e "vpnbot-mirror-${u#bridge-}.active" ]]; then exit 1; fi
                    test -f "$u"
                    touch "$u.active" ;;
                *) exit 3 ;;
            esac
        done ;;
esac
STUB
chmod +x "$tmp/bin/fake"
for c in systemctl id timeout socat ss ip sleep; do ln -s fake "$tmp/bin/$c"; done
render() {
    sed -e "s/~ip~/192.0.2.1/" -e "s/~tcp~/$1/" -e "s/~udp~/$2/" mirror/start_socat.sh > "$tmp/socat.sh"
}
run() { bash "$tmp/socat.sh" "$@"; }
reject() {
    if run "$@" > "$tmp/error" 2>&1; then echo 'unexpected success'; exit 1; fi
    if grep -q '^forwarding to ' "$tmp/error"; then exit 1; fi
}
render '80 443' '443'
run
base="$UNIT_DIR/bridge"
test -f "$base-tcp-443.service.active"
test -f "$base-tcp-80.service.enabled"
grep -q '^Description=bridge 443/tcp -> ' "$base-tcp-443.service"
test ! -e "$UNIT_DIR/.vpnbot-mirror.lock"
grep -q 'UDP4-LISTEN:443.*UDP4:192.0.2.1:443' "$base-udp-443.service"
: > "$UNIT_DIR/calls"
run
if grep -Eq '^(disable|restart) ' "$UNIT_DIR/calls"; then exit 1; fi
reject 'bad address'
touch "$UNIT_DIR/unreachable"
reject
rm "$UNIT_DIR/unreachable"
render '80 443 853' '443 53'
touch "$UNIT_DIR/busy-853"
reject
rm "$UNIT_DIR/busy-853"
test -f "$base-tcp-443.service.active"
if grep -Eq '^(disable|restart) ' "$UNIT_DIR/calls"; then exit 1; fi
echo 'ok   preflight and unchanged runs preserve existing services'

touch "$UNIT_DIR/fail-bridge-tcp-853.service"
reject 2001:db8::1
grep -q 'TCP4:192.0.2.1:443' "$base-tcp-443.service"
test -f "$base-tcp-443.service.active"
test ! -e "$base-tcp-853.service"
touch "$UNIT_DIR/unbound-53"
reject
rm "$UNIT_DIR/unbound-53"
test ! -e "$base-udp-53.service"
test ! -e "$base-tcp-853.service"
test -e "$base-udp-443.service.active"
echo 'ok   failed restart or absent socket rolls back'

run 2001:db8::1
grep -Fq 'TCP6:[2001:db8::1]:853' "$base-tcp-853.service"
grep -Fq 'UDP6:[2001:db8::1]:53' "$base-udp-53.service"
grep -Fq -- '-T 120 UDP4-LISTEN:53,fork,reuseaddr,bind=192.0.2.9' "$base-udp-53.service"
grep -q '^NoNewPrivileges=yes' "$base-udp-53.service"
render '80 443' ''
run
test ! -e "$base-udp-443.service"
test ! -e "$base-udp-53.service"
test ! -e "$base-tcp-853.service"
touch "$base-other.service"
run remove
run remove
test -e "$base-other.service"
test ! -e "$base-tcp-443.service"
test ! -e "$base-tcp-80.service.active"
echo 'ok   IPv6, loopback DNS, port changes and removal'

# Simulate an existing mirror installed by the previous script.
legacy="$UNIT_DIR/vpnbot-mirror-tcp-443.service"
legacy_unit() {
    printf '[Unit]\nDescription=vpnbot mirror 443/tcp -> 192.0.2.1\n[Service]\nExecStart=/usr/bin/socat TCP4-LISTEN:443,fork,reuseaddr TCP4:192.0.2.1:443\n' > "$legacy"
    touch "$legacy.active" "$legacy.enabled" "$UNIT_DIR/.vpnbot-mirror.lock"
}
legacy_unit
touch "$UNIT_DIR/busy-80"
reject
test -e "$legacy.active"
rm "$UNIT_DIR/busy-80"
touch "$UNIT_DIR/fail-bridge-tcp-443.service"
reject
test -f "$legacy"
test -e "$legacy.active"
test -e "$legacy.enabled"
test ! -e "$base-tcp-443.service"
run
test ! -e "$legacy"
test ! -e "$legacy.active"
test -e "$base-tcp-443.service.active"
run remove
legacy_unit
run remove
test ! -e "$legacy"
test ! -e "$legacy.active"
echo 'ok   legacy mirror preflight, rollback, migration and removal'

echo 'Description=Unrelated bridge' > "$base-tcp-443.service"
reject
reject remove
grep -qx 'Description=Unrelated bridge' "$base-tcp-443.service"
echo 'ok   unrelated systemd unit is untouched'
