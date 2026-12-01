#!/usr/bin/env bash
#
# Runs an artisan command on the server through its cron job and prints the output, for example:
#
#   deploy/artisan.sh app:make-admin owner@example.com
#   deploy/artisan.sh migrate:status
#
# Only the commands in ALLOWED_COMMANDS in deploy/server.sh are run. It can take up to a minute.

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
source deploy/lib.sh

if [ $# -eq 0 ]; then
    echo "Usage: deploy/artisan.sh <command> [arguments]" >&2
    exit 1
fi

request_id="$(date -u +%Y%m%d%H%M%S)-$RANDOM"
request=$(mktemp)
trap 'rm -f "${request:?}"' EXIT
printf '%s %s\n' "$request_id" "$*" > "$request"

ftp_upload "$request" incoming/artisan-request
output=$(wait_for_log artisan.log "ARTISAN START $request_id" "ARTISAN DONE $request_id" 180)
echo "$output"
grep -qF "ARTISAN DONE $request_id exit=0" <<< "$output"
