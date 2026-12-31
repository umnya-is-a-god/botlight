#!/bin/sh
# nginx -s reload only signals the master. A failed reconfiguration
# leaves its existing workers running without starting a new generation.
master=$(cat "$1") || exit 1
case "$master" in ''|*[!0-9]*) exit 1 ;; esac
shift

children() {
    for stat in /proc/[0-9]*/stat; do
        read -r pid comm state parent _ 2>/dev/null < "$stat" || continue
        if [ "$parent" = "$master" ] && [ "$comm" = '(nginx)' ] && [ "$state" != Z ]; then
            echo "$pid"
        fi
    done
}

before=" $(children | tr '\n' ' ')"
"$@" || exit 1
i=0
while [ "$i" -lt 30 ]; do
    for pid in $(children); do
        case "$before" in *" $pid "*) continue ;; esac
        if grep -q '^nginx: worker process' "/proc/$pid/cmdline" 2>/dev/null; then
            exit 0
        fi
    done
    sleep 0.1
    i=$((i + 1))
done
exit 1
