#!/bin/bash
# A release identity for CI and older local images. Never run a remote image
# during a check. Only version commands, no privileges, volumes or network.
set -euo pipefail
case "$1" in
    ng) probe='nginx -v' ;;
    php) probe='php -v && sing-box version && dnslookup --version' ;;
    # The official image already declares its release. The binary requires
    # file capabilities and cannot run with all capabilities dropped.
    ad)
        version=$(docker image inspect --format '{{index .Config.Labels "org.opencontainers.image.version"}}' "$2")
        [[ "$version" =~ ^v?[0-9]+(\.[0-9]+){2,}$ ]] || exit 1
        echo "$version"
        exit 0
        ;;
    xr) probe='xray version && if test -x /usr/bin/xray-bt; then echo botlight-bt; fi' ;;
    oc) probe='cat /etc/botlight-version 2>/dev/null || ocserv --version' ;;
    wg|dnstt) probe='cat /etc/botlight-version' ;;
    *) exit 2 ;;
esac
out=$(docker run --pull never --rm --network none --read-only --cap-drop ALL --security-opt no-new-privileges \
    --entrypoint /bin/sh "$2" -c "$probe" 2>&1)
case "$1" in
    php)
        # Exclude build dates, library versions and Go toolchain metadata.
        php=$(awk '/^PHP [0-9]/{print $2;exit}' <<< "$out")
        sing=$(awk '/^sing-box version /{print $3;exit}' <<< "$out")
        dns=$(grep -i 'dnslookup' <<< "$out" | grep -Eo '[0-9]+(\.[0-9]+){2,}' | head -1)
        version="${php:?}+sing-${sing:?}+dns-${dns:?}"
        ;;
    xr)
        version=$(head -1 <<< "$out" | grep -Eo '[0-9]+(\.[0-9]+){1,}' | head -1)
        if grep -qx botlight-bt <<< "$out"; then version+=+bt.1; fi ;;
    oc) version=$(head -1 <<< "$out" | grep -Eo '[0-9]+(\.[0-9]+){1,}(\+botlight\.[0-9]+)?' | head -1) ;;
    wg|dnstt) version=$out ;;
    *) version=$(head -1 <<< "$out" | grep -Eo '[0-9]+(\.[0-9]+){1,}' | head -1) ;;
esac
[[ "$version" =~ ^[v0-9][a-zA-Z0-9.+_-]{1,120}$ ]] || exit 1
echo "$version"
