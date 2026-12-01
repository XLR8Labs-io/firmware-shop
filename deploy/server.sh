#!/usr/bin/env bash
#
# Runs every minute from cron on the cPanel host (there is no SSH or Supervisor there):
#
#   * * * * * /bin/bash $HOME/it-firmware/server.sh >/dev/null 2>&1
#
# Each run it:
# 1. installs a release that deploy/release.sh uploaded over FTP (incoming/deploy-request),
# 2. runs an allowed artisan command that deploy/artisan.sh asked for (incoming/artisan-request),
# 3. starts a short-lived queue worker and runs Laravel's scheduler.
#
# Layout under ~/it-firmware: releases/<id>, shared/.env, shared/storage, current -> releases/<id>,
# incoming/ (FTP uploads), deploy.log and artisan.log. ~/public_html becomes a symlink to
# it-firmware/current/public on the first deploy; cPanel's original folder is kept as public_html.before-laravel.

set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
HOME_DIR="$(dirname "$ROOT")"
# Command-line PHP matching the version chosen for the site in cPanel's MultiPHP Manager (its handler line in the
# live .htaccess), so cron and the website always run the same PHP.
site_php_version=$(grep -ohE 'ea-php[0-9]+' "$HOME_DIR/public_html/.htaccess" "$ROOT/shared/htaccess-cpanel" 2> /dev/null | head -1)
PHP=${DEPLOY_PHP:-/opt/cpanel/${site_php_version:-ea-php85}/root/usr/bin/php}
KEEP_RELEASES=3
ALLOWED_COMMANDS=" about migrate:status app:make-admin queue:failed queue:retry optimize:clear down up "

cd "$ROOT" || exit 1
umask 022
mkdir -p incoming releases \
    shared/storage/app/public shared/storage/app/private \
    shared/storage/framework/cache/data shared/storage/framework/sessions shared/storage/framework/views \
    shared/storage/logs

log() {
    echo "[$(date -u '+%Y-%m-%d %H:%M:%S')] $*"
}

# Copies the PHP version and ini settings chosen in cPanel (which cPanel writes into the document root)
# into the new release, so a deploy never changes them.
carry_cpanel_settings() {
    local release_public=$1 live="$HOME_DIR/public_html" blocks="$ROOT/shared/htaccess-cpanel"

    if [ -f "$live/.htaccess" ]; then
        awk '/BEGIN cPanel-generated/ {keep = 1} keep {print} /END cPanel-generated/ {keep = 0}' "$live/.htaccess" > "$blocks.new"
        if [ -s "$blocks.new" ]; then mv "$blocks.new" "$blocks"; else rm -f "$blocks.new"; fi
    fi

    if [ -s "$blocks" ]; then
        { cat "$blocks"; echo; cat "$release_public/.htaccess"; } > "$release_public/.htaccess.new"
        mv "$release_public/.htaccess.new" "$release_public/.htaccess"
    fi

    for file in .user.ini php.ini; do
        if [ -f "$live/$file" ]; then cp "$live/$file" "$release_public/$file"; fi
    done
}

prune_releases() {
    local live old
    live=$(readlink current)
    ls -1 releases | sort -r | tail -n +$((KEEP_RELEASES + 1)) | while read -r old; do
        if [ "releases/$old" != "$live" ]; then rm -rf "releases/${old:?}"; fi
    done
}

deploy() {
    local id archive release
    id=$(tr -cd 'A-Za-z0-9._-' < incoming/deploy-request | head -c 80)
    rm -f incoming/deploy-request
    archive="incoming/release-$id.tar.gz"
    release="releases/$id"

    log "DEPLOY START $id"

    if [ -z "$id" ] || [ ! -f "$archive" ]; then log "DEPLOY FAILED $id: the uploaded archive was not found"; return 1; fi
    if [ -e "$release" ]; then log "DEPLOY FAILED $id: this release is already installed"; rm -f "$archive"; return 1; fi
    if [ ! -f shared/.env ]; then log "DEPLOY FAILED $id: shared/.env is missing"; return 1; fi

    if ! { mkdir -p "$release" && tar -xzf "$archive" -C "$release"; }; then
        log "DEPLOY FAILED $id: could not unpack the archive"
        rm -rf "${release:?}" "$archive"
        return 1
    fi
    rm -f "$archive"

    rm -rf "${release:?}/storage"
    ln -s ../../shared/storage "$release/storage"
    ln -s ../../shared/.env "$release/.env"
    ln -s ../storage/app/public "$release/public/storage"
    carry_cpanel_settings "$release/public"

    # Back up before migrating (not on the very first deploy, when there is nothing to lose).
    if ! (
        cd "$release" &&
            { [ ! -L "$ROOT/current" ] || "$PHP" artisan app:backup-database --no-interaction; } &&
            "$PHP" artisan migrate --force --no-interaction &&
            "$PHP" artisan optimize --no-interaction
    ); then
        log "DEPLOY FAILED $id: backup, migration or caching failed; the previous release is still live"
        rm -rf "${release:?}"
        return 1
    fi

    ln -sfn "releases/$id" current.new && mv -T current.new current

    if [ ! -L "$HOME_DIR/public_html" ]; then
        mv "$HOME_DIR/public_html" "$HOME_DIR/public_html.before-laravel" &&
            ln -s "$(basename "$ROOT")/current/public" "$HOME_DIR/public_html" &&
            log "public_html now points at the app (the old folder is public_html.before-laravel)"
    fi

    (cd current && "$PHP" artisan queue:restart --no-interaction)
    prune_releases
    log "DEPLOY OK $id"
}

run_artisan_request() {
    local -a words
    local request_id word status
    read -r -a words < incoming/artisan-request
    rm -f incoming/artisan-request
    request_id=$(printf '%s' "${words[0]:-}" | tr -cd 'A-Za-z0-9-')
    words=("${words[@]:1}")

    log "ARTISAN START $request_id ${words[*]}"

    if [[ "$ALLOWED_COMMANDS" != *" ${words[0]:-none} "* ]]; then
        log "ARTISAN DONE $request_id exit=1 (command not allowed)"
        return 1
    fi
    for word in "${words[@]}"; do
        if [[ ! "$word" =~ ^[A-Za-z0-9@._+=:-]+$ ]]; then
            log "ARTISAN DONE $request_id exit=1 (argument not allowed: $word)"
            return 1
        fi
    done

    (cd current && "$PHP" artisan "${words[@]}" --no-interaction)
    status=$?
    log "ARTISAN DONE $request_id exit=$status"
}

exec 9> "$ROOT/.lock"
if flock -n 9; then
    if [ -f incoming/deploy-request ]; then deploy >> deploy.log 2>&1; fi
    if [ -f incoming/artisan-request ] && [ -L current ]; then run_artisan_request >> artisan.log 2>&1; fi
    flock -u 9
fi
exec 9>&-

if [ -L current ] && [ -f current/artisan ]; then
    cron_log="$ROOT/shared/storage/logs/cron.log"
    if [ "$(stat -c %s "$cron_log" 2> /dev/null || echo 0)" -gt 5000000 ]; then mv "$cron_log" "$cron_log.1"; fi

    cd current || exit 1
    nohup "$PHP" artisan queue:work --stop-when-empty --max-time=50 --sleep=3 >> "$cron_log" 2>&1 &
    "$PHP" artisan schedule:run >> "$cron_log" 2>&1
fi
