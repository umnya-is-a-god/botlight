#!/bin/sh
# Build the opt-in binary from the same commit as the verified upstream
# release. Keep the Go checksum database enabled for source and dependencies.
set -eu
tag=$1
case "$tag" in v[0-9]*) ;; *) exit 1 ;; esac
commit=$(git ls-remote --tags https://github.com/XTLS/Xray-core.git "refs/tags/$tag" "refs/tags/$tag^{}" | tail -1 | cut -f1)
test "${#commit}" = 40
short=$(printf %.7s "$commit")
/out/xray version | head -1 | grep -F " $short " >/dev/null
go mod download -json "github.com/xtls/xray-core@$commit" >/tmp/module.json
source=$(jq -er '.Dir' /tmp/module.json)
cp -R "$source" /src
cd /src
# This single substitution is the integration point. Stop the build if
# upstream changes the registration instead of publishing a partial filter.
file=app/dispatcher/sniffer.go
grep -Fq 'bittorrent.SniffUTP(b)' "$file"
sed -i 's/bittorrent\.SniffUTP(b)/bittorrent.SniffBotlightUDP(b)/' "$file"
cp /bt/*.go common/protocol/bittorrent/
export CGO_ENABLED=0
go test -mod=readonly ./common/protocol/bittorrent
go build -mod=readonly -trimpath -buildvcs=false -ldflags "-s -w -X github.com/xtls/xray-core/core.build=$short-botlight" -o /out/xray-bt ./main
go mod verify
mkdir -p /out/source
cp LICENSE "$file" /bt/* /out/source/
echo "https://github.com/XTLS/Xray-core/tree/$commit" >/out/source/upstream
