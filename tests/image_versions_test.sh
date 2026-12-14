#!/bin/bash
set -eu
cd "$(dirname "$0")/.."
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp/scripts" "$tmp/bin"
cp scripts/images.sh "$tmp/scripts/"
touch "$tmp/.env"
cat > "$tmp/bin/docker" <<'STUB'
#!/bin/sh
case "$*" in
    "buildx imagetools inspect "*-oc:dev*) echo 1.6.1 ;;
    "buildx imagetools inspect "*-ng:dev*) echo "$NG" ;;
    "image inspect "*-oc:dev) echo 1.6.1 ;;
    "image inspect "*-ng:dev) echo 1.29.2 ;;
    *) exit 1 ;;
esac
STUB
chmod +x "$tmp/bin/docker"
export PATH="$tmp/bin:$PATH" IMAGE_TAG=dev
export NG=1.29.2
[[ -z $(bash "$tmp/scripts/images.sh" check) ]]
NG=1.29.3
[[ $(bash "$tmp/scripts/images.sh" check) == 'ng@1.29.3' ]]
NG='<no value>'
[[ -z $(bash "$tmp/scripts/images.sh" check) ]]
echo "image versions passed"
