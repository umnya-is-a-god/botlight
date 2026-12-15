#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/.."
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
cat > "$tmp/docker" <<'STUB'
#!/bin/bash
case "$1" in
    buildx)
        [[ -z "${FAIL_BASE:-}" ]] || exit 1
        printf '{"manifests":[{"platform":{"os":"linux","architecture":"amd64"},"digest":"sha256:%064d"}]}' "${BASE:-1}" ;;
    pull) exit "${PULL_FAIL:-0}" ;;
    image) echo "${OLD:-}" ;;
    run) echo "${PACKAGES:-}" ;;
    *) exit 1 ;;
esac
STUB
chmod +x "$tmp/docker"
export PATH="$tmp:$PATH"
probe() { bash scripts/image_inputs.sh ng dockerfile/nginx.dockerfile local "${1:-schedule}"; }
first=$(probe push)
[[ "$first" == *build=true ]]
OLD=$(sed -n 's/^key=//p' <<< "$first")
export OLD
[[ "$OLD" =~ ^[a-f0-9]{64}$ ]]
[[ $(probe) == *build=false ]]
[[ $(probe workflow_dispatch) == *build=true ]]
[[ $(BASE=2 probe) == *build=true ]]
[[ $(PACKAGES='openssl updated' probe) == *build=true ]]
[[ $(OLD='' probe) == *build=true ]]
[[ $(PULL_FAIL=1 probe) == *build=true ]]
if PACKAGES='WARNING: index unavailable' probe; then exit 1; fi
if FAIL_BASE=1 probe; then exit 1; fi
echo 'all passed'
