#!/bin/sh
# The container stays available for config tests even when the VPN is idle.
# Serialize boot, user changes and config reloads. The daemon must not
# inherit the lock.
case "$1" in
    sync|restart|reload|stop) action=$1 ;;
    *) exit 2 ;;
esac
exec 9>/run/oc-service.lock
flock -x 9 || exit 1

# Same user:group:hash records as getClientsOc(). Blank lines don't count.
if ! grep -Eq '^[^:#[:space:]]+:[^:]*:[^[:space:]]' /etc/ocserv/ocserv.passwd; then
    action=stop
fi

if [ "$action" = restart ] || [ "$action" = stop ]; then
    if pgrep -x ocserv >/dev/null; then
        pkill -x ocserv
        for _ in $(seq 1 30); do
            pgrep -x ocserv >/dev/null || break
            sleep 0.1
        done
        if pgrep -x ocserv >/dev/null; then exit 1; fi
    fi
    [ "$action" != stop ] || exit 0
elif timeout 3 occtl show status >/dev/null 2>&1; then
    if [ "$action" = reload ]; then exec timeout 3 occtl reload; fi
    exit 0
fi

ocserv -c /etc/ocserv/ocserv.conf 9>&- || exit 1
for _ in $(seq 1 30); do
    sleep 0.1
    if timeout 3 occtl show status >/dev/null 2>&1; then exit 0; fi
done
exit 1
