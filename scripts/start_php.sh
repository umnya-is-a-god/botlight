#!/bin/sh
rm -f /ssh/key*
ssh-keygen -m PEM -t rsa -f /ssh/key -N ''
# The other containers mount only ./sshpub, read-only. OpenSSH StrictModes
# rejects root's authorized key if this directory belongs to a checkout user
# or is writable by the group, even when the key itself belongs to root.
chown 0:0 /sshpub && chmod go-w /sshpub || exit 1
rm -f /sshpub/key.pub || exit 1
(umask 022 && cp /ssh/key.pub /sshpub/key.pub) || exit 1
# a host key per container, made once: each container gets only its own
# (./sshhost/<name>), the bot checks the public part (/ssh/host_<name>.pub)
for n in up ng ad xr oc wp dnstt service; do
    k=/sshhost/$n/ssh_host_ed25519_key
    mkdir -p /sshhost/$n
    if [ ! -s $k ] || [ ! -s $k.pub ]; then
        rm -f $k $k.pub
        ssh-keygen -q -t ed25519 -N '' -C '' -f $k
    fi
    cp $k.pub /ssh/host_$n.pub
done
(umask 077 && openssl req -newkey rsa:2048 -sha256 -nodes -x509 -days 365 -keyout /certs/self_private -out /certs/self_public  -subj "/C=NN/ST=N/L=N/O=N/CN=$IP")
# TLS private keys: root only (the web pools must not read them)
chmod 600 /certs/self_private /certs/cert_private 2>/dev/null
chmod 644 /certs/self_public 2>/dev/null
if [ -s /ssh/key.pub ]; then
    # configs in place and in the current format before the other
    # containers start (they wait for php to be healthy)
    if php prepare.php; then
        # ng needs the polling heartbeat below before it can accept SSH.
        # service starts only after ng is healthy, so bootstrap from here.
        if [ ! -s /data/ng/nginx.conf ]; then
            php service.php nginx &
        fi
    else
        echo "prepare.php failed, see /logs/php_error" >&2
        [ -s /data/ng/nginx.conf ] || exit 1
    fi
    # the web pools run as their own users (system/php-fpm.conf); both
    # processes are started again if they stop, the bot also if its loop
    # hangs (no heartbeat for 10 minutes)
    sh /scripts/supervise.sh exits "" 0 php exit_node.php --serve &
    sh /scripts/supervise.sh php-fpm "" 0 php-fpm83 -y /system/php-fpm.conf -c /system/php.ini &
    exec sh /scripts/supervise.sh bot /tmp/heartbeat 600 php init.php
else
    exit 1;
fi
