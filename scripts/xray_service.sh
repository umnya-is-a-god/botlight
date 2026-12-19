#!/bin/sh
# One owner of the process. PHP asks it for a restart, it never forks a
# competing Xray. A missing firewall confirmation always blocks startup.
allowed() { [ -f /run/xray.ready ] && [ ! -e /tmp/fw_failed ]; }
idle() { jq -e '.inbounds[0].settings.clients == []' /xray/xray.json >/dev/null; }
running() {
    pid=$(cat /run/xray.pid 2>/dev/null) && kill -0 "$pid" 2>/dev/null &&
        timeout 3 xray api statssys --server=127.0.0.1:8080 2>/dev/null | jq -e 'type == "object" and has("Uptime")' >/dev/null
}

case "$1" in
    check)
        allowed && [ ! -e /run/xray.restart ] || exit 1
        if idle; then [ ! -e /run/xray.pid ]; else running; fi
        ;;
    restart)
        allowed || exit 3
        touch /run/xray.restart || exit 1
        for _ in $(seq 1 30); do
            sleep 0.5
            allowed || exit 3
            [ ! -e /run/xray.restart ] || continue
            if idle; then exit 4; fi
            running && exit 0
        done
        exit 1
        ;;
    supervise)
        child=
        while :; do
            if [ -n "$child" ]; then
                if [ -e /run/xray.restart ] || ! allowed; then
                    kill "$child" 2>/dev/null
                    for _ in 1 2 3 4 5; do
                        kill -0 "$child" 2>/dev/null || break
                        sleep 0.2
                    done
                    kill -9 "$child" 2>/dev/null
                elif kill -0 "$child" 2>/dev/null; then
                    sleep 1
                    continue
                else
                    echo "Xray exited unexpectedly, retrying in 3s" >&2
                    sleep 3
                fi
                wait "$child" 2>/dev/null
                child=
                rm -f /run/xray.pid
            fi
            rm -f /run/xray.restart
            if allowed && ! idle; then
                xray run -config /xray/xray.json >> /logs/xray_error 2>&1 &
                child=$!
                echo "$child" > /run/xray.pid
            else
                while [ ! -e /run/xray.restart ]; do sleep 1; done
            fi
        done
        ;;
    *) exit 2 ;;
esac
