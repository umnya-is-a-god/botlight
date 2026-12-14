#!/bin/bash
set -euo pipefail
file=${FILE:-backup.json}
[[ -f "$file" && -r "$file" ]] || { echo "Backup not readable" >&2; exit 1; }
case "${1:-}" in
    restore-check) mode=--check ;;
    restore) mode=--apply ;;
    *) exit 2 ;;
esac
# Keep the password out of argv, environment, temporary files and shell history.
pass=''
if grep -q '"vpnbot_backup"' -- "$file"; then
    read -rs -p "Backup password: " pass </dev/tty
    echo >&2
fi
{ printf '%s\n' "$pass"; cat -- "$file"; } | docker compose exec -T php php restore.php "$mode"
