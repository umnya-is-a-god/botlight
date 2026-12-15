#!/bin/bash
# Keep the node credential out of command arguments, process environment and history.
set -euo pipefail
case "$1" in
    exit-list) exec docker compose exec -T php php exit_node.php exit-list ;;
    exit-add|exit-replace|exit-remove) ;;
    *) exit 2 ;;
esac
[[ ${NAME:-} =~ ^[A-Za-z][A-Za-z0-9_-]{0,11}$ ]] || { echo 'NAME must match [A-Za-z][A-Za-z0-9_-]{0,11}' >&2; exit 2; }
run_node_command() { docker compose exec -T php php exit_node.php "$1" "$NAME"; }
if [[ "$1" == exit-remove ]]; then
    run_node_command "$1" </dev/null
elif [[ -n ${FILE:-} ]]; then
    [[ -f "$FILE" && -r "$FILE" ]] || { echo 'Cannot read FILE' >&2; exit 2; }
    run_node_command "$1" < "$FILE"
else
    unset link
    IFS= read -rs -p "VLESS link (hidden): " link </dev/tty
    echo >&2
    printf '%s\n' "$link" | run_node_command "$1"
fi
