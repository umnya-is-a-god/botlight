#!/bin/sh
# BusyBox pgrep matches argv[0], which nginx rewrites for its workers.
# Check the actual master process and then, optionally, its config.
pid=$(cat "$1" 2>/dev/null) || exit 1
case "$pid" in ''|*[!0-9]*) exit 1 ;; esac
kill -0 "$pid" 2>/dev/null && [ "$(cat "/proc/$pid/comm" 2>/dev/null)" = "$2" ] || exit 1
shift 2
if [ "$#" -gt 0 ]; then exec "$@"; fi
