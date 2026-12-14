#!/bin/bash
set -eu
cd "$(dirname "$0")/.."
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp"/{scripts,update,bin}
cp scripts/ports.sh "$tmp/scripts/"
cd "$tmp"
export PATH="$tmp/bin:$PATH"
cat > bin/docker <<'STUB'
#!/bin/sh
echo "$*" >> calls
case "$*" in
    *" up -d "*)
        if [ -f fail ]; then mv fail failed; exit 1; fi ;;
    "compose ps -q "*) echo service ;;
    "inspect "*)
        case "$*" in
            *853/tcp*) name=ad ;;
            *53/udp*) name=dnstt ;;
            *) exit 1 ;;
        esac
        if grep -q "^  $name:" docker-compose.ports.yml; then echo 1; else echo 0; fi ;;
    *"exec -T ad "*) echo 'HTTP/1.1 302 Found' ;;
esac
STUB
chmod +x bin/docker
if sh scripts/ports.sh xr 1; then exit 1; fi
test ! -f calls
sh scripts/ports.sh ad 1
grep -qx 'ad=1' update/ports
grep -q '853:853' docker-compose.ports.yml
grep -q 'up -d --no-deps .* never ad$' calls
sh scripts/ports.sh dnstt 1
grep -q '53:53/udp' docker-compose.ports.yml
grep -q 'exec -T php php service.php dnstt' calls
cp docker-compose.ports.yml old
touch fail
rc=0
sh scripts/ports.sh ad 0 || rc=$?
test "$rc" = 3
cmp old docker-compose.ports.yml
grep -qx 'ad=1' update/ports
sh scripts/ports.sh ad 0
test "$(cat update/ports)" = dnstt=1
if grep -q '853' docker-compose.ports.yml; then exit 1; fi
sh scripts/ports.sh dnstt 0
test ! -s docker-compose.ports.yml
test ! -s update/ports
if grep -Eq 'compose down|--build' calls; then exit 1; fi
echo 'ports: all passed'
