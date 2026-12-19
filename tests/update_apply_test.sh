#!/bin/bash
# apply_update and changes_since from scripts/update.sh on real git
# repositories: an update of the branch, a change of branch and an update
# with nothing new. The report compares the actual before/after trees.
cd "$(dirname "$0")/.." || exit 1
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
sed -n '/^changes_since() {/,/^}/p; /^apply_update() {/,/^}/p' scripts/update.sh > "$tmp/functions.sh"
# shellcheck source=/dev/null
. "$tmp/functions.sh"
failed=0
# has DESCRIPTION TEXT: the last report contains TEXT
has() {
    if grep -qF -- "$2" <<< "$out"; then echo "ok   $1"; else echo "FAIL $1"; printf '%s\n' "$out"; failed=$((failed + 1)); fi
}
lacks() {
    if ! grep -qF -- "$2" <<< "$out"; then echo "ok   $1"; else echo "FAIL $1"; printf '%s\n' "$out"; failed=$((failed + 1)); fi
}
export GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@t GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@t
commit() { echo "$1" >> file && git add -A && git commit -qm "$1"; }

# the repository on GitHub: dev with one commit more than the server has
git init -q -b dev "$tmp/src" && cd "$tmp/src" || exit 1
echo 1.1 > VERSION
commit "first"
git clone -q "$tmp/src" "$tmp/server"
commit "dev change"
echo 1.2 > VERSION
commit "Version 1.2"
git branch -q main HEAD~2
git checkout -q main
commit "main only"
git checkout -q dev

cd "$tmp/server" || exit 1
git fetch -q origin
before=$(git rev-parse --short HEAD)
out=$(apply_update '@{u}')
has 'update: version' 'v1.1 → v1.2'
has 'update: installed commits' "Updating $before..$(git rev-parse --short HEAD)"
has 'update: fast forward' 'Fast-forward'
has 'update: files' ' VERSION |'
has 'update: totals' '2 files changed, 3 insertions(+), 1 deletion(-)'
lacks 'update: no commit titles' 'dev change'
lacks 'update: no file contents' 'Version 1.2'

out=$(apply_update '@{u}')
has 'nothing new: said so' 'no new commits'
lacks 'nothing new: no version' '→ v'
lacks 'nothing new: no diff' 'Updating '

before=$(git rev-parse --short HEAD)
out=$(apply_update 'branch:main')
has 'branch: named' 'branch: dev → main'
has 'branch: version back' 'v1.2 → v1.1'
has 'branch: compares to previous branch' "Updating $before..$(git rev-parse --short HEAD)"
has 'branch: net changes' '2 files changed, 2 insertions(+), 3 deletions(-)'
lacks 'branch: divergent history' 'Fast-forward'
lacks 'branch: no old or new titles' 'main only'
lacks 'branch: no removed titles' 'Version 1.2'
out=$(git rev-parse --abbrev-ref HEAD)
has 'branch: switched' main

git -C "$tmp/src" checkout -q main
git -C "$tmp/src" commit -q --allow-empty -m 'no file changes'
git fetch -q origin
out=$(apply_update '@{u}')
has 'same version: current version' 'v1.1'
has 'empty commit: empty diff' '0 files changed'
lacks 'empty commit: no titles' 'no file changes'
out=$(apply_update 'unknown-ref')
has 'failed merge: report failure' 'not updated:'
lacks 'failed merge: no success report' 'Updating '

[ "$failed" -eq 0 ] && echo "all passed" || echo "$failed failed"
exit "$failed"
