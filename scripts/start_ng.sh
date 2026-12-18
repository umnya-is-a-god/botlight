#!/bin/sh
ssh-keygen -A
# sshd: the bot's commands; started again if it stops
sh /scripts/supervise.sh sshd "" 0 /usr/sbin/sshd -f /system/sshd_config -D -e "$@" &
# A fresh install has no active file yet. Keep SSH available for
# service.php to run nginx -t against the candidate before activation.
while [ ! -s /etc/nginx/bot/nginx.conf ]; do sleep 1; done
nginx -c /etc/nginx/bot/nginx.conf -g "daemon off;"
