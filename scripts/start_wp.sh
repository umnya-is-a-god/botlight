#!/bin/sh
# No "set -e": a failed registration or a WireGuard that does not come up
# is retried here; the container keeps running (sshd for the bot) instead
# of restarting in a loop.

ssh-keygen -A
# sshd: the bot's commands; started again if it stops
sh /scripts/supervise.sh sshd "" 0 /usr/sbin/sshd -f /system/sshd_config -D -e "$@" &

WGCF_DIR="/etc/warp"
WGCF_CONF="$WGCF_DIR/wgcf-profile.conf"

# written by the bot into the warp volume (Bot::writeWarpKey)
WARP_LICENSE_KEY=$(head -n 1 "$WGCF_DIR/license_key" 2>/dev/null | tr -d '\r\n')
# goes into a sed expression below: key characters only
case "$WARP_LICENSE_KEY" in
    *[!A-Za-z0-9-]*) WARP_LICENSE_KEY= ;;
esac

# The socks proxy carries Xray client traffic: it must not reach the
# server's internal networks or the host, even for a domain that resolves
# to a private address. Replies and loopback (Docker DNS) stay allowed.
# Flushed first: the rules are not added twice if this runs again in the
# same network namespace.
iptables -F OUTPUT || exit 1
iptables -A OUTPUT -o lo -j ACCEPT
iptables -A OUTPUT -m conntrack --ctstate ESTABLISHED,RELATED -j ACCEPT
for net in 0.0.0.0/8 10.0.0.0/8 100.64.0.0/10 169.254.0.0/16 172.16.0.0/12 \
    192.0.0.0/24 192.168.0.0/16 198.18.0.0/15 224.0.0.0/3; do
    iptables -A OUTPUT -d $net -j REJECT || exit 1
done

mkdir -p "$WGCF_DIR"
cd "$WGCF_DIR" || exit 1

# A new account and profile, made in boot/ and moved into place only when
# complete (the bot uses new/ for its own re-registration)
register() (
    rm -rf boot && mkdir boot && cd boot || exit 1
    timeout -k 3 35 wgcf register --accept-tos >/dev/null 2>&1 || exit 1
    if [ -n "$WARP_LICENSE_KEY" ]; then
        sed -i "s/^license_key.*/license_key = \"$WARP_LICENSE_KEY\"/" wgcf-account.toml
        # a key that cannot be applied (used up, revoked) leaves free WARP
        timeout -k 3 35 wgcf update >/dev/null 2>&1 || echo "[warp] the license key is not applied, free WARP"
    fi
    timeout -k 3 15 wgcf generate >/dev/null 2>&1 || exit 1
    # IPv4 only, no DNS line
    sh /scripts/warp_profile.sh wgcf-profile.conf || exit 1
    cd .. || exit 1
    mv boot/wgcf-account.toml boot/wgcf-profile.conf . || exit 1
    rm -rf boot
)

# Serialize boot and repairs with app/task.php in the shared warp volume.
prepare() (
    flock 9 || exit 1
    if [ -s old/wgcf-profile.conf ] && [ -s old/wgcf-account.toml ]; then
        # A profile change was interrupted before the SOCKS check committed it.
        cp -p old/wgcf-account.toml old/wgcf-profile.conf . || exit 1
        rm -rf old
    fi
    rm -rf boot new
    if [ ! -s "$WGCF_CONF" ] && [ ! -s wgcf-account.toml ]; then
        register || exit 1
    fi
    if ! sh /scripts/warp_profile.sh "$WGCF_CONF"; then
        # Earlier wgcf 2.3 profiles sometimes lost both IPv4 fields.
        # Rebuild from the existing account instead of registering another.
        [ -s wgcf-account.toml ] && timeout -k 3 15 wgcf generate >/dev/null 2>&1 \
            && sh /scripts/warp_profile.sh "$WGCF_CONF" || exit 1
    fi
    if ip link show wgcf-profile >/dev/null 2>&1; then
        timeout -k 3 20 wg-quick down "$WGCF_CONF" >/dev/null 2>&1 || exit 1
    fi
) 9>/etc/warp/.warp-registration.lock

while :; do
    if [ -s /etc/warp/disabled ]; then
        sleep 1
        continue
    fi
    prepare && break
    echo "[warp] profile unavailable, retrying in a minute"
    sleep 60
done

exec sh /scripts/warp_proxy.sh
