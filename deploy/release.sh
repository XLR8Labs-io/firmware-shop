#!/usr/bin/env bash
#
# Builds the committed code (HEAD) and deploys it to the cPanel host over FTPS:
#
#   deploy/release.sh
#
# Needs ~/.config/it-firmware/ftp-password and, for the first deploy, ~/.config/it-firmware/production.env,
# which becomes the server's .env (it is never overwritten later). The server's cron job
# (deploy/server.sh) installs the upload within a minute; this script waits and prints the server's log.

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
source deploy/lib.sh

if [ -n "$(git status --porcelain)" ]; then
    echo "Commit or stash your changes first: only committed code is deployed." >&2
    exit 1
fi

id="$(date -u +%Y%m%d%H%M%S)-$(git rev-parse --short=10 HEAD)"
workdir=$(mktemp -d)
trap 'rm -rf "${workdir:?}"' EXIT
build="$workdir/app"
mkdir "$build"

echo "Building $id"
git archive HEAD | tar -x -C "$build"
(
    cd "$build"
    composer install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet
    npm ci --no-audit --no-fund --loglevel=error
    npm run build > /dev/null
)
tar -czf "$workdir/release.tar.gz" -C "$build" \
    --exclude=./node_modules --exclude=./tests --exclude=./storage --exclude=./docs \
    --exclude=./.github --exclude=./.junie --exclude=./.claude .
echo "Release archive: $(du -h "$workdir/release.tar.gz" | cut -f1)"

if ! ftp_exists shared/.env; then
    if [ ! -r "$SECRETS_DIR/production.env" ]; then
        echo "The server has no .env yet and $SECRETS_DIR/production.env does not exist." >&2
        exit 1
    fi
    echo "Uploading the production .env (first deploy)"
    ftp_upload "$SECRETS_DIR/production.env" shared/.env
    ftp_curl -o /dev/null -Q "SITE CHMOD 600 $REMOTE_ROOT/shared/.env" "ftp://$FTP_HOST/"
fi

echo "Uploading"
ftp_upload "$workdir/release.tar.gz" "incoming/release-$id.tar.gz"
ftp_upload deploy/server.sh server.sh
printf '%s\n' "$id" > "$workdir/deploy-request"
ftp_upload "$workdir/deploy-request" incoming/deploy-request

echo "Waiting for the server's cron job to install it"
output=$(wait_for_log deploy.log "DEPLOY START $id" "DEPLOY (OK|FAILED) $id" 300)
echo "$output"

if ! grep -qF "DEPLOY OK $id" <<< "$output"; then
    exit 1
fi
echo "Home page: HTTP $(curl -sS -o /dev/null -w '%{http_code}' --max-time 30 "$SITE_URL/")"
