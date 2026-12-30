#!/bin/sh
# One owner of the process. PHP asks it for a restart, it never forks a
# competing Xray. A missing firewall confirmation always blocks startup.
allowed() { [ -f /run/xray.ready ] && [ ! -e /tmp/fw_failed ]; }
idle() { jq -e '.inbounds[0].settings.clients == []' /xray/xray.json >/dev/null; }
# A missing extended binary must never silently downgrade an active filter.
engine() {
    exe=$(jq -er 'if .blockedTrackers != null then "/usr/bin/xray-bt" else "/usr/bin/xray" end' "$1") &&
        [ -x "$exe" ]
}
running() {
    pid=$(cat /run/xray.pid 2>/dev/null) && kill -0 "$pid" 2>/dev/null &&
        engine /xray/xray.json && [ "$(readlink "/proc/$pid/exe")" = "$exe" ] &&
        timeout 3 xray api statssys --server=127.0.0.1:8080 2>/dev/null | jq -e 'type == "object" and has("Uptime")' >/dev/null
}

case "$1" in
    stats)
        # A PID can be reused after a container restart. Reject a snapshot
        # spanning two processes, even if the new counters are already higher.
        epoch() {
            pid=$(cat /run/xray.pid) && start=$(awk '{print $22}' "/proc/$pid/stat") &&
                [ -n "$start" ] && boot=$(cat /proc/sys/kernel/random/boot_id) &&
                printf '%s-%s-%s' "$boot" "$pid" "$start"
        }
        before=$(epoch) || exit 1
        printf '%s\n' "$before"
        timeout 5 xray api statsquery --server=127.0.0.1:8080 -pattern "" || exit 1
        after=$(epoch) && [ "$after" = "$before" ]
        ;;
    validate)
        engine "$2" && "$exe" run -test -config "$2"
        ;;
    check)
        allowed && [ ! -e /run/xray.restart ] || exit 1
        if idle; then engine /xray/xray.json && [ ! -e /run/xray.pid ]; else running; fi
        ;;
    restart)
        allowed || exit 3
        engine /xray/xray.json || exit 1
        touch /run/xray.restart || exit 1
        for _ in $(seq 1 30); do
            sleep 0.5
            allowed || exit 3
            [ ! -e /run/xray.restart ] || continue
            if idle; then [ ! -e /run/xray.pid ] && exit 4; exit 1; fi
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
            if allowed && ! idle && engine /xray/xray.json; then
                "$exe" run -config /xray/xray.json >> /logs/xray_error 2>&1 &
                child=$!
                echo "$child" > /run/xray.pid
                rm -f /run/xray.restart
            else
                rm -f /run/xray.restart
                while [ ! -e /run/xray.restart ]; do sleep 1; done
            fi
        done
        ;;
    *) exit 2 ;;
esac
