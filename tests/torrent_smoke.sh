#!/bin/sh
# Inside the new xr image with --network none. Both test exits discard
# traffic. Access logs (test data only) reveal Xray's actual routing choice.
set -eu
mkdir -p /xray /logs
touch /run/xray.ready
s=/scripts/xray_service.sh
cfg=/xray/xray.json
jq '
    .log.access = "/tmp/choices" |
    .inbounds[0] += {listen:"127.0.0.1",port:18750,streamSettings:{network:"tcp"}} |
    .inbounds[0].settings.clients = [{email:"test",id:"30313233-3435-3637-3839-616263646566"}] |
    .outbounds[0] = {tag:"normal",protocol:"blackhole"} |
    .routing.rules += [{type:"field",network:"tcp,udp",outboundTag:"normal"}]
' /c/xray.json >/tmp/off.json
jq '
    .blockedTrackers = ["full:tracker.example"] |
    .routing.rules[1:1] = [
        {type:"field",inboundTag:["vless_tls"],protocol:["bittorrent"],outboundTag:"block"},
        {type:"field",inboundTag:["vless_tls"],domain:.blockedTrackers,outboundTag:"block"}
    ]
' /tmp/off.json >/tmp/on.json
cp /tmp/on.json "$cfg"
sh "$s" validate "$cfg"
sh "$s" supervise &
supervisor=$!
trap 'kill "$supervisor" 2>/dev/null || true' EXIT

# Real VLESS packets on loopback. The second argument is the expected tag.
probe() {
    before=$(wc -l </tmp/choices)
    {
        printf '\0000123456789abcdef\000'
        if [ "$1" = domain ]; then
            printf '\001\000\120\002\017tracker.exampleGET / HTTP/1.0\r\n\r\n'
        else
            case "$1" in
                tcp|http) printf '\001' ;;
                *) printf '\002' ;;
            esac
            printf '\000\120\001\300\000\002\001'
            case "$1" in
                tcp) printf '\023BitTorrent protocol%048d' 0 ;;
                http) printf 'GET / HTTP/1.0\r\nHost: web.example\r\n\r\n' ;;
                tracker) printf '\000\020\000\000\004\027\047\020\031\200\000\000\000\000abcd' ;;
                utp) printf '\000\024\101\000\000\042abcd\000\000\000\000abcdefgh' ;;
                dht)
                    msg='d1:ad2:id20:abcdefghij0123456789e1:q4:ping1:t2:aa1:y1:qe'
                    printf "\000\\$(printf '%03o' "${#msg}")%s" "$msg" ;;
                stun) printf '\000\024\000\001\000\000\041\022\244\102abcdefghijkl' ;;
            esac
        fi
        sleep 0.1
    } | nc -w 1 127.0.0.1 18750 >/dev/null || true
    if [ "$(wc -l </tmp/choices)" -le "$before" ] || ! tail -1 /tmp/choices | grep -Fq " -> $2]"; then
        echo "Unexpected route for $1, expected $2"
        tail -2 /tmp/choices
        exit 1
    fi
    echo "$1 -> $2"
}

for _ in $(seq 1 20); do
    if sh "$s" check; then break; fi
    sleep 0.5
done
sh "$s" check
for kind in tcp utp dht tracker domain; do probe "$kind" block; done
probe http normal
probe stun normal
cp /tmp/off.json "$cfg"
sh "$s" validate "$cfg"
sh "$s" restart
sh "$s" check
for kind in tcp utp dht tracker domain; do probe "$kind" normal; done
