#!/bin/bash
# Runs on the host (make preup), one copy at a time. The bot (in a
# container) asks for an update (1), restart (2) or new images (3)
# through ./update/pipe; whatever the containers write into ./update is
# checked before use. The working state lives in ./data, outside git: an
# update only moves the code forward (fast-forward), it never resets or
# cleans the folder.
cd "$(dirname "$0")/.." || exit 1
# The background updater can outlive the SSH session that ran make u.
# Detach here so a re-exec by an older updater is covered too. Keep
# explicitly redirected log files, but never write to a stale terminal.
trap '' HUP
exec </dev/null
[[ -f /dev/stdout ]] || exec >/dev/null
[[ -f /dev/stderr ]] || exec 2>/dev/null

pwd=$(pwd)
TELEGRAM_API=$(grep -m1 '^TELEGRAM_API=' "$pwd/.env" 2>/dev/null | cut -d'=' -f2- | tr -d '\r')
case "$TELEGRAM_API" in
    ''|*[!A-Za-z0-9.:-]*) TELEGRAM_API=api.telegram.org ;;
esac
process_name="$pwd/scripts/update.sh"
current_pid=$$
for pid in $(pgrep -f "$process_name"); do
    if [ "$pid" -ne "$current_pid" ]; then
        kill -9 "$pid"
    fi
done

: > "$pwd/update/pipe"
: > "$pwd/update/backup"
# pid lives outside ./update: that folder is writable from the containers
echo "$$" > "$pwd/.update_pid"
last_fetch=0
last_images=0
last_asn=0

# Compose can return no rows even if it exits successfully. Check the
# full service list and require an explicit success from our healthchecks.
healthy() {
    local required rows i bad="" disabled=0
    [ -d update/oc.disabled ] && disabled=1
    if ! required=$(docker compose config --services 2>/dev/null) || [ -z "$required" ]; then
        echo "cannot list Compose services"
        return 1
    fi
    for i in $(seq 1 60); do
        if rows=$(docker compose ps -a --format '{{.Service}} {{.State}} {{.Health}}' 2>/dev/null) && [ -n "$rows" ]; then
            bad=$(awk -v names="$required" -v disabled="$disabled" '
                BEGIN { n=split(names,a,"\n") }
                $1=="oc" && disabled {next}
                NF {
                    seen[$1]=1
                    if ($2!="running" || ($3!="" && $3!="healthy") ||
                        ($1 ~ /^(php|service|ng|up|ad|xr)$/ && $3!="healthy")) print
                }
                END { for (i=1;i<=n;i++) if (!seen[a[i]] && !(disabled && a[i]=="oc")) print a[i], "missing" }
            ' <<< "$rows") || return 1
            [ -z "$bad" ] && return 0
        else
            bad="cannot read container status"
        fi
        [ "$i" -lt 60 ] && sleep 5
    done
    printf '%s\n' "$bad"
    return 1
}

start_checked() {
    tg_draft "launching the bot"
    if ! make start; then
        failure="make start failed"
        return 1
    fi
    tg_draft "checking the containers"
    failure=$(healthy)
}

start_report() {
    local failure changed status
    if start_checked; then
        status="bot started"
    elif [[ "$cmd" == 3 ]]; then
        report="$report\nnew images failed: $failure"
        : > "$pwd/update/restarting"
        changed=${images##*new: }
        if ! bash "$pwd/scripts/images.sh" rollback "$changed"; then
            status="START FAILED: image rollback failed"
        elif start_checked; then
            status="bot started with previous images"
        else
            status="START FAILED after image rollback: $failure"
        fi
    else
        status="START FAILED: $failure"
    fi
    if [[ "$cmd" == 3 && "$status" == "bot started"* ]]; then
        : > "$pwd/update/images"
        bash "$pwd/scripts/images.sh" prune
    fi
    tg_result "$(printf '%b' "$status$report$backup_note")"
}

# The bot token goes to curl in a config file (mode 600), not on the
# command line, where every process on the host could read it.
tg() {
    local method="$1" json="$2" cfg reply
    [ -n "$_key" ] || return 1
    cfg=$(mktemp) || return
    chmod 600 "$cfg"
    printf 'url = "https://%s/bot%s/%s"\n' "$TELEGRAM_API" "$_key" "$method" > "$cfg"
    reply=$(printf '%s' "$json" | curl -fs -K "$cfg" -H "Content-Type: application/json" -X POST --data-binary @-) || reply=""
    rm -f "$cfg"
    [[ "$reply" =~ \"ok\"[[:space:]]*:[[:space:]]*true ]]
}

# a backup from the bot before anything stops, only when there is
# something to install: the bot's cron (service container, every 10 s)
# sends it to the main admin and answers in ./update/backup (Bot::hostBackup);
# no answer in 2 minutes: the update goes on, the report says so
request_backup() {
    local i answer=""
    tg_draft "sending a backup"
    printf 'request' > "$pwd/update/backup"
    for i in $(seq 1 120); do
        answer=$(tr -d '\r\n' < "$pwd/update/backup" 2> /dev/null)
        case "$answer" in
            sent|'no password'|failed) break ;;
        esac
        answer=""
        sleep 1
    done
    : > "$pwd/update/backup"
    case "$answer" in
        sent) backup_note="\nbackup: sent" ;;
        'no password') backup_note="\nbackup: not sent, no backup password" ;;
        failed) backup_note="\nbackup: FAILED to send" ;;
        *) backup_note="\nbackup: no answer from the bot" ;;
    esac
}

# done: the token forgotten, and the bot asked to show the admin the menu
# the command came from again (Bot::menuAfterHost reads ./update/menu)
back_to_menu() {
    local menu=config
    [ "$cmd" = 1 ] && menu=update
    if [[ "$cmd" = 4 || "$cmd" = 5 ]]; then
        menu=oc
        if [[ "$_msg_id" =~ ^[1-9][0-9]*$ ]]; then menu="oc:$_msg_id"; fi
    fi
    case "$cmd" in ad:0|ad:1|dnstt:0|dnstt:1) menu=ports ;; esac
    : > "$pwd/update/key"
    : > "$pwd/update/curl"
    _key=""
    printf '%s:%s' "$_chat_id" "$menu" > "$pwd/update/menu"
}

json_str() {
    local s="$1"
    s=${s//\\/\\\\}
    s=${s//\"/\\\"}
    s=${s//$'\n'/\\n}
    s=${s//$'\r'/}
    s=${s//$'\t'/ }
    printf '"%s"' "$s"
}

# a step: the bot's note ("update...", the menu the button was in) shows it;
# not a draft: Telegram for Android crashed on those
tg_draft() {
    [[ "$_msg_id" =~ ^[1-9][0-9]*$ ]] || return 1
    tg editMessageText "{\"chat_id\":$_chat_id,\"message_id\":$_msg_id,\"text\":$(json_str "$1")}"
}

# Finish in the progress message. If it is unavailable, still deliver the result.
tg_result() {
    tg_draft "$1" || tg sendMessage "{\"chat_id\":$_chat_id,\"text\":$(json_str "$1")}"
}

# git verify-tag with the key in ./data/update-signing-key: a GPG public
# key (armored) or SSH allowed signers lines ("* ssh-ed25519 AAAA...")
verify_tag() {
    local key="$pwd/data/update-signing-key" tmp rc
    [ -s "$key" ] || return 1
    if grep -q 'BEGIN PGP PUBLIC KEY' "$key"; then
        tmp=$(mktemp -d) || return 1
        GNUPGHOME="$tmp" gpg --batch --quiet --import "$key" > /dev/null 2>&1 \
            && GNUPGHOME="$tmp" git -C "$pwd" -c gpg.program=gpg verify-tag "$1" > /dev/null 2>&1
        rc=$?
        rm -rf "$tmp"
        return $rc
    fi
    git -C "$pwd" -c gpg.ssh.program=ssh-keygen -c gpg.ssh.allowedSignersFile="$key" verify-tag "$1" > /dev/null 2>&1
}

# Before anything stops: fetch, check the signature of a tag and that the
# code can move forward. Prints the ref to merge, or why not: 1 not
# possible, 2 nothing new (the bot is not stopped for it).
check_update() {
    local branch="$1" target="$2" ref out
    if ! out=$(git fetch -q --tags origin 2>&1); then
        echo "fetch failed: $out"
        return 1
    fi
    case "$target" in
        tag:*)
            ref=${target#tag:}
            if ! git rev-parse -q --verify "refs/tags/$ref" > /dev/null; then
                echo "no tag $ref"
                return 1
            fi
            if ! verify_tag "$ref"; then
                echo "tag $ref: the signature does not match data/update-signing-key, not installed"
                return 1
            fi
            ref="refs/tags/$ref^{commit}"
            ;;
        *)
            if [ -n "$branch" ] && [ "$branch" != "$(git rev-parse --abbrev-ref HEAD)" ]; then
                if ! git rev-parse -q --verify "origin/$branch" > /dev/null; then
                    echo "no branch origin/$branch"
                    return 1
                fi
                echo "branch:$branch"
                return 0
            fi
            ref='@{u}'
            ;;
    esac
    if [ "$(git rev-parse -q --verify HEAD)" = "$(git rev-parse -q --verify "$ref^{commit}")" ]; then
        echo "no new commits, nothing was restarted"
        return 2
    fi
    if ! git merge-base --is-ancestor HEAD "$ref" 2> /dev/null; then
        echo "not updated: the local branch differs from origin (no fast-forward); to replace it on the host: git reset --hard origin/<branch> (the settings in ./data stay)"
        return 1
    fi
    echo "$ref"
}

# Compare the two installed commits, including when checkout changed
# branches before the merge. Local files and the stash are not in the diff.
changes_since() {
    local before="$1" after old new stats
    after=$(git rev-parse -q --verify HEAD)
    if [ "$before" = "$after" ]; then
        echo "no new commits"
        return 0
    fi
    old=$(git show "$before:VERSION" 2> /dev/null | tr -d '\r\n')
    new=$(git show "$after:VERSION" 2> /dev/null | tr -d '\r\n')
    if [ -n "$old" ] && [ -n "$new" ] && [ "$old" != "$new" ]; then
        echo "v$old → v$new"
    elif [ -n "$new" ]; then
        echo "v$new"
    fi
    echo "Updating $(git rev-parse --short "$before")..$(git rev-parse --short "$after")"
    if git merge-base --is-ancestor "$before" "$after"; then
        echo "Fast-forward"
    fi
    if stats=$(LC_ALL=C git diff --no-color --no-ext-diff --no-textconv --stat=52 "$before" "$after" -- 2>/dev/null); then
        echo "${stats:-0 files changed}"
    else
        echo "file statistics unavailable"
    fi
}

# moves the code to what check_update printed; prints what happened
apply_update() {
    local ref="$1" stash out before from
    before=$(git rev-parse -q --verify HEAD)
    from=$(git rev-parse --abbrev-ref HEAD)
    # local edits of tracked files would stop the merge: kept in git stash
    if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
        stash="botlight update $(date '+%Y-%m-%d %H:%M')"
        if git stash push -q -m "$stash"; then
            echo "local changes saved: git stash list ($stash)"
        else
            echo "local changes could not be saved, update stopped"
            return 1
        fi
    fi
    case "$ref" in
        branch:*)
            ref=${ref#branch:}
            if ! out=$( (git checkout -q -t "origin/$ref" || git checkout -q "$ref") 2>&1 ); then
                echo "branch $ref: $out"
                return 1
            fi
            echo "branch: $from → $ref"
            ref='@{u}'
            ;;
    esac
    if ! out=$(git merge --ff-only "$ref" 2>&1); then
        echo "not updated: $out"
        return 1
    fi
    changes_since "$before"
}

while true
do
    # fetch the bot repository (origin) hourly on the host; the bot reads
    # the fetched refs to report new commits and signed tags
    now=$(date +%s)
    # The host, never a container, owns nftables. No work before opt-in.
    if { (( now - last_asn >= 10 )) && [[ -f data/asn-status.json ]]; } ||
       { (( now - last_asn >= 60 )) && [[ -f .asn-block/state.json ]]; }; then
        last_asn=$now
        python3 -IB "$pwd/scripts/asn_block.py" &
    fi
    if (( now - last_fetch >= 3600 )); then
        last_fetch=$now
        git -C "$pwd" fetch -q --tags origin >/dev/null 2>&1 &
    fi
    # daily: which images GitHub's registry has newer versions of; the bot
    # reads ./update/images and tells the admin (nothing is downloaded)
    if (( now - last_images >= 86400 )); then
        last_images=$now
        ( bash "$pwd/scripts/images.sh" check > "$pwd/update/images.tmp" 2> /dev/null \
            && mv "$pwd/update/images.tmp" "$pwd/update/images" ) &
    fi
    cmd=$(tr -d '\r\n' 2>/dev/null < "$pwd/update/pipe")
    # 1 update, 2 restart, 3 images, 4/5 OC, ad/dnstt:0/1 ports. Anything else
    # is dropped before the containers are touched
    case "$cmd" in
        ''|1|2|3|4|5|ad:0|ad:1|dnstt:0|dnstt:1) ;;
        *)
            echo "update.sh: unknown command in update/pipe ignored" >&2
            : > "$pwd/update/pipe"
            cmd=""
            ;;
    esac
    if [[ -n "$cmd" ]]
    then
        # written by the bot (container): a plain branch name only
        branch=$(tr -d '\r\n' 2>/dev/null < "$pwd/update/branch")
        case "$branch" in
            *[!A-Za-z0-9._/-]*|-*) branch="" ;;
        esac
        # tag:<name> of a signed release, or empty: the branch's latest commit
        target=$(tr -d '\r\n' 2>/dev/null < "$pwd/update/target")
        case "$target" in
            tag:[A-Za-z0-9]*) case "${target#tag:}" in *[!A-Za-z0-9._-]*) target="" ;; esac ;;
            *) target="" ;;
        esac
        _key=$(cat "$pwd/update/key" 2>/dev/null)
        # a bot token has only these characters
        case "$_key" in
            *[!A-Za-z0-9:_-]*) _key="" ;;
        esac
        _curl_data=$(cat "$pwd/update/curl" 2>/dev/null)
        _chat_id=$(echo "$_curl_data" | grep -o '"chat_id":[0-9-]*' | head -1 | cut -d: -f2)
        _chat_id=${_chat_id:-0}
        _msg_id=$(echo "$_curl_data" | grep -o '"message_id":[0-9]*' | head -1 | cut -d: -f2)
        : > "$pwd/update/pipe"
        : > "$pwd/update/target"
        backup_note=""

        if [[ "$cmd" == *:* ]]; then
            service=${cmd%:*}
            if make port-apply "S=$service" "OPEN=${cmd#*:}"; then
                report="$service: port closed"
                [[ "$cmd" == *:1 ]] && report="$service: port published"
            else
                report="$service: port change failed, check service and bindings"
            fi
            tg_result "$report"
            back_to_menu
            continue
        fi

        if [[ "$cmd" = 4 || "$cmd" = 5 ]]; then
            # Fixed service only. No Docker socket in the bot, no user-supplied arguments.
            report="OpenConnect: operation failed"
            if [[ "$cmd" = 4 ]]; then
                if mkdir -p ./update/oc.disabled; then
                    if docker compose stop oc; then
                        report="OpenConnect: stopped"
                    else
                        rmdir ./update/oc.disabled
                    fi
                fi
            elif make oc-start && docker compose ps --status running --services oc | grep -qx oc; then
                rmdir ./update/oc.disabled && report="OpenConnect: container started"
            else
                docker compose stop oc
            fi
            if [[ "$report" == "OpenConnect: operation failed" ]]; then
                tg sendMessage "{\"chat_id\":$_chat_id,\"text\":$(json_str "$report")}"
            fi
            back_to_menu
            continue
        fi

        if [[ "$cmd" == "1" ]]
        then
            tg_draft "downloading the update"
            ref=$(check_update "$branch" "$target" 2>&1)
            rc=$?
            if [ "$rc" -ne 0 ]; then
                # nothing was stopped: the bot keeps running as it was
                [ "$rc" -eq 2 ] || ref="update not installed: $ref"
                tg sendMessage "{\"chat_id\":$_chat_id,\"text\":$(json_str "$ref")}"
                back_to_menu
                continue
            fi
            request_backup
        fi

        report=""
        if [[ "$cmd" == "3" ]]
        then
            # new images downloaded while everything still runs; the
            # current ones are kept as <tag>-prev
            tg_draft "downloading the images"
            if ! images=$(bash "$pwd/scripts/images.sh" update 2>&1) || [[ "$images" != *"new: "* ]]; then
                tg sendMessage "{\"chat_id\":$_chat_id,\"text\":\"Image update failed before restart\"}"
                back_to_menu
                continue
            fi
            report="\n\nimages: $images"
            if [[ "$images" == *"new: none" ]]
            then
                # nothing new: no restart
                : > "$pwd/update/images"
                tg sendMessage "{\"chat_id\":$_chat_id,\"text\":$(json_str "$images. Nothing was restarted.")}"
                back_to_menu
                continue
            fi
            request_backup
        fi

        tg_draft "stopping the bot"
        if ! docker compose down --remove-orphans; then
            tg sendMessage "{\"chat_id\":$_chat_id,\"text\":\"STOP FAILED: check Docker Compose\"}"
            back_to_menu
            continue
        fi
        # the bot starts quietly: the report comes from here, then the menu
        # (Bot::sslip skips its start message and menu once)
        : > "$pwd/update/restarting"

        if [[ "$cmd" == "1" ]]
        then
            if result=$(apply_update "$ref" 2>&1); then
                report="\n\nupdated"
            else
                report="\n\nUPDATE FAILED, check the installed version"
            fi
            printf '%s\n' "$result" > ./update/message
        fi

        start_report
        back_to_menu

        bash "$pwd/scripts/update.sh" &
        exit 0
    fi
    sleep 1
done
