#!/bin/bash
# Checks of a freshly built image before it is published
# (.github/workflows/images.yml): the programs start, the configs the bot
# starts from are accepted, sshd takes system/sshd_config.
#   tests/images_smoke.sh ng|php|ad|xr|oc|wg|dnstt IMAGE
# the commands in single quotes run inside the image, not here
# shellcheck disable=SC2016
set -u
cd "$(dirname "$0")/.." || exit 1
kind="$1"
image="$2"
failed=0
# a throwaway certificate (ocserv loads one): made here, the oc image has no openssl
certs=$(mktemp -d)
trap 'rm -rf "$certs"' EXIT
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 1 -subj /CN=t \
    -keyout "$certs/cert_private" -out "$certs/cert_public" 2> /dev/null
chmod 644 "$certs"/*

# in IMAGE, with the repository's config/, system/ and scripts/ mounted read-only
run() {
    docker run --rm --entrypoint /bin/sh \
        -v "$PWD/config:/c:ro" -v "$PWD/system:/system:ro" -v "$PWD/scripts:/scripts:ro" -v "$certs:/certs:ro" \
        "$image" -c "$1"
}
check() {
    local what="$1" out
    if out=$(run "$2" 2>&1); then
        echo "ok   $kind: $what"
    else
        echo "FAIL $kind: $what"
        printf '%s\n' "$out" | tail -n 20
        failed=$((failed + 1))
    fi
}

# every container runs sshd for the bot's commands
check 'sshd accepts system/sshd_config' \
    'ssh-keygen -A > /dev/null && mkdir -p /etc/ssh/pinned && ssh-keygen -q -t ed25519 -N "" -f /etc/ssh/pinned/ssh_host_ed25519_key && /usr/sbin/sshd -t -f /system/sshd_config'

# Exercise the patched worker using a throwaway config and a loopback-only port.
check_oc_redirect() (
    set -eu
    sed -e 's/^default-domain = .*/default-domain = oc.main.example.org/' \
        -e 's/^camouflage_secret = .*/camouflage_secret = "fixture"/' \
        config/ocserv.conf > "$certs/ocserv.conf"
    touch "$certs/ocserv.passwd"
    cid=$(docker run -d -p 127.0.0.1::443 -v "$certs:/certs:ro" -v "$certs:/etc/ocserv:ro" \
        -v "$PWD/scripts:/scripts:ro" "$image" ocserv -f -c /etc/ocserv/ocserv.conf)
    trap 'docker rm -f "$cid" >/dev/null' EXIT
    port=$(docker port "$cid" 443/tcp)
    request() {
        curl --noproxy '*' --haproxy-protocol -ksS --max-time 5 --retry 3 --retry-connrefused \
            -H 'Host: unrelated.example.org' -X "$1" -o /dev/null -w '%{http_code} %{redirect_url}' "https://$port$2"
    }
    [[ $(request GET /) == '302 https://main.example.org/' ]] || exit 1
    [[ $(request GET '/?wrong') == '404 ' ]] || exit 1
    [[ $(request GET /another) == '404 ' ]] || exit 1
    [[ $(request POST /) == '404 ' ]] || exit 1
    [[ $(request GET '/?fixture') == '200 ' ]]
)

case "$kind" in
    ng)
        check 'nginx and its stream module' 'nginx -V 2>&1 | head -n 1 && test -f /usr/lib/nginx/modules/ngx_stream_module.so'
        ;;
    php)
        check 'PHP extensions the bot needs' 'for e in curl json sodium ssh2 yaml; do php -m | grep -qix "$e" || { echo "no $e"; exit 1; }; done'
        check 'php-fpm accepts system/php-fpm.conf' 'mkdir -p /logs && php-fpm83 -t -y /system/php-fpm.conf -c /system/php.ini'
        check 'users of the web pools' 'id botweb && id botadmin && id -nG botadmin | grep -qw botsecret'
        check 'sing-box, dnslookup, certbot, logrotate' 'sing-box version && dnslookup --version && certbot --version && logrotate --version'
        ;;
    ad)
        check 'AdGuard Home accepts the template' '
            set -e
            mkdir -p /tmp/w
            cp /c/AdGuardHome.yaml /tmp/w/agh.yaml
            /opt/adguardhome/AdGuardHome --check-config --no-permcheck --no-check-update -c /tmp/w/agh.yaml -w /tmp/w -l /tmp/w/agh.log || {
                if test -f /tmp/w/agh.log; then cat /tmp/w/agh.log; fi
                exit 1
            }'
        ;;
    xr)
        docker run --rm --network none --entrypoint /bin/sh \
            -v "$PWD/config:/c:ro" -v "$PWD/scripts:/scripts:ro" \
            -v "$PWD/tests/torrent_smoke.sh:/torrent_smoke.sh:ro" "$image" /torrent_smoke.sh || failed=$((failed + 1))
        check 'Xray accepts the template' 'xray version | head -n 1 && xray run -test -config /c/xray.json'
        if php tests/xray_profile.php > "$certs/generated.json"; then
            check 'generated WARP and VLESS exits' \
                'xray run -test -config /certs/generated.json && xray-bt run -test -config /certs/generated.json'
        else
            echo 'FAIL xr: could not generate a test profile'
            failed=$((failed + 1))
        fi
        check 'Xray readiness, crash recovery and firewall guard' '
            set -e
            mkdir -p /xray /logs
            jq ".inbounds[0].settings.clients = [{email:\"test\",id:\"00000000-0000-4000-8000-000000000001\"}]" /c/xray.json >/xray/xray.json
            s=/scripts/xray_service.sh
            touch /run/xray.ready
            sh "$s" supervise &
            sh "$s" restart
            first=$(cat /run/xray.pid)
            kill -9 "$first"
            sleep 0.3
            if sh "$s" check; then exit 1; fi
            for i in $(seq 1 15); do
                if sh "$s" check; then break; fi
                sleep 1
            done
            sh "$s" check
            test "$first" != "$(cat /run/xray.pid)"
            cp /c/xray.json /xray/xray.json
            rc=0
            sh "$s" restart || rc=$?
            test "$rc" = 4
            sh "$s" check
            test ! -e /run/xray.pid
            touch /tmp/fw_failed
            sh "$s" restart || rc=$?
            test "$rc" = 3
            if sh "$s" check; then exit 1; fi'
        # the Reality transport the bot switches to (Bot::changeTransport)
        check 'Xray accepts a Reality config' \
            'k=$(xray x25519 | sed -n "s/^Private\s\?[Kk]ey: *//p") && [ -n "$k" ] && jq --arg k "$k" ".inbounds[0].streamSettings = {network: \"tcp\", security: \"reality\", realitySettings: {dest: \"www.example.com:443\", serverNames: [\"www.example.com\"], privateKey: \$k, shortIds: [\"a1b2c3d4\"]}}" /c/xray.json > /tmp/r.json && xray run -test -config /tmp/r.json'
        ;;
    oc)
        check 'talloc includes the CVE-2026-151236 fix' "apk info -e 'talloc>=2.6.0-r0'"
        check 'ocserv accepts the template, workers isolated' \
            'mkdir -p /etc/ocserv && cp /c/ocserv.passwd /etc/ocserv/ && sed "s/^isolate-workers.*/isolate-workers = true/" /c/ocserv.conf > /tmp/oc.conf && ocserv -t -c /tmp/oc.conf'
        # the bot reads the sessions with occtl (Bot::ocTraffic)
        check 'occtl runs' 'occtl --version'
        if check_oc_redirect; then
            echo "ok   oc: only GET / redirects, client authentication preserved"
        else
            echo "FAIL oc: redirect or client authentication"
            failed=$((failed + 1))
        fi
        ;;
    wg)
        check 'wgcf, WireGuard, microsocks' 'wgcf --help > /dev/null && command -v wg-quick && wg --version && command -v microsocks'
        # the profile as wgcf 2.3+ writes it, fitted with busybox awk (Bot::addWarpPlus, start_wp.sh)
        check 'a WARP profile keeps its IPv4 address and route' \
            'printf "[Interface]\nAddress = 172.16.0.2/32, 2606::1/128\nDNS = 1.1.1.1\n[Peer]\nAllowedIPs = 0.0.0.0/0, ::/0\n" > /tmp/p && sh /scripts/warp_profile.sh /tmp/p && grep -qx "Address = 172.16.0.2/32" /tmp/p && grep -qx "AllowedIPs = 0.0.0.0/0" /tmp/p && ! grep -q DNS /tmp/p'
        ;;
    dnstt)
        check 'dnstt-server makes its keys' 'dnstt-server -gen-key -privkey-file /tmp/k -pubkey-file /tmp/p && test -s /tmp/p'
        ;;
    *)
        echo "unknown image kind: $kind"
        exit 1
        ;;
esac

[ "$failed" -eq 0 ] && echo "$kind: all passed" || echo "$kind: $failed failed"
exit "$failed"
