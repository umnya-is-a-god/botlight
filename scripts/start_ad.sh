#!/bin/sh
# The OC container may be stopped or still starting. Use its reserved IP.
ip route replace 10.0.2.0/24 via 10.10.0.11 || route add -net 10.0.2.0 netmask 255.255.255.0 gw 10.10.0.11
ssh-keygen -A
# sshd: the bot's commands; started again if it stops
sh /scripts/supervise.sh sshd "" 0 /usr/sbin/sshd -f /system/sshd_config -D -e "$@" &
/opt/adguardhome/AdGuardHome --no-check-update --pidfile /opt/adguardhome/pid -c /config/AdGuardHome.yaml -h 0.0.0.0 -w /opt/adguardhome/work
tail -f /dev/null
