#!/bin/bash
# Compare scheduled build inputs with the last image published for this
# branch. Output goes to GITHUB_OUTPUT. No registry credentials in containers.
set -euo pipefail
shopt -s inherit_errexit
image=$1 file=$2 ref=$3 event=$4
base=$(sed -n 's/^IMAGE=//p' .env | tr -d '\r')
[[ "$image" != ad ]] || base=adguard/adguardhome:latest

# A release for a different platform should not invalidate the amd64 build.
digest() {
    docker buildx imagetools inspect "$1" --format '{{json .Manifest}}' |
        jq -er 'if .manifests then .manifests[] | select(.platform.os=="linux" and .platform.architecture=="amd64") else . end
                | .digest | select(test("^sha256:[a-f0-9]{64}$"))'
}

inputs() {
    sha256sum "$file"
    digest "${base:?}"
    case "$image" in
        dnstt) digest golang:alpine ;;
        xr|php|wg)
            sha256sum scripts/release.sh
            case "$image" in
                xr)
                    digest golang:alpine
                    sha256sum dockerfile/bittorrent/*
                    version=$(sed -n 's/^XRAY_VERSION=//p' .env | tr -d '\r')
                    case "$version" in v[0-9]*) pick="tag:$version" ;; *) pick=latest:v ;; esac
                    sh scripts/release.sh XTLS/Xray-core "$pick" Xray-linux-64.zip --metadata ;;
                php)
                    series=$(sed -n 's/^ARG singbox_series=//p' "$file")
                    sh scripts/release.sh ameshkov/dnslookup latest:v 'dnslookup-linux-amd64-{tag}.tar.gz' --metadata
                    sh scripts/release.sh SagerNet/sing-box "latest:${series:?}" 'sing-box-{v}-linux-amd64-musl.tar.gz' --metadata ;;
                wg) sh scripts/release.sh ViRb3/wgcf latest:v 'wgcf_{v}_linux_amd64' --metadata ;;
            esac ;;
        oc) sha256sum dockerfile/ocserv-redirect.patch ;;
        ng|ad) ;;
        *) exit 2 ;;
    esac
}

key=$(inputs | sha256sum | cut -d' ' -f1)
echo "key=$key"
if [[ "$event" != schedule ]]; then
    echo 'build=true'
    exit 0
fi
if ! docker pull -q "$ref" >&2; then
    echo "No previous image available, building." >&2
    echo 'build=true'
    exit 0
fi
old=$(docker image inspect --format '{{index .Config.Labels "org.botlight.inputs"}}' "$ref")
if [[ "$old" != "$key" ]]; then
    echo 'Base image, program or build recipe changed.' >&2
    echo 'build=true'
    exit 0
fi
# Consult the exact repositories and installed packages of the published
# image. apk may return 0 with warnings on a failed repository download.
packages=$(docker run --rm --pull never --read-only --cap-drop ALL --security-opt no-new-privileges \
    --entrypoint /sbin/apk "$ref" --no-cache list --upgradable 2>&1) || { echo "$packages" >&2; exit 1; }
if grep -Eq '^(ERROR|WARNING):' <<< "$packages"; then
    echo "$packages" >&2
    exit 1
fi
if [[ -n "$packages" ]]; then
    echo 'Alpine package updates available.' >&2
    echo 'build=true'
else
    echo 'No updates, skipping build and publication.' >&2
    echo 'build=false'
fi
