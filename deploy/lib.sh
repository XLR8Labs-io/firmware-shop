# Shared settings and FTP helpers for deploy/release.sh and deploy/artisan.sh.
#
# The FTP password is read from a private file and handed to curl on stdin, so it never
# appears in the process list, the shell history or the repository.

FTP_HOST=s1.sitechai.com
FTP_USER=deploy@it-firmware.com
REMOTE_ROOT=it-firmware
SITE_URL=https://it-firmware.com
SECRETS_DIR="$HOME/.config/it-firmware"

ftp_curl() {
    if [ ! -r "$SECRETS_DIR/ftp-password" ]; then
        echo "Missing $SECRETS_DIR/ftp-password" >&2
        return 1
    fi
    printf 'user = "%s:%s"\n' "$FTP_USER" "$(tr -d '\r\n' < "$SECRETS_DIR/ftp-password")" |
        curl -sS --fail -K - --ssl-reqd --connect-timeout 20 "$@"
}

# Uploads a local file to a path under REMOTE_ROOT. It is written under a temporary name and then
# renamed, so the server's cron job never sees a half-uploaded file.
ftp_upload() {
    local source=$1 target=$2 name
    name=$(basename "$target")
    ftp_curl --ftp-create-dirs -T "$source" "ftp://$FTP_HOST/$REMOTE_ROOT/$target.part" \
        -Q "-RNFR $name.part" -Q "-RNTO $name"
}

ftp_exists() {
    local directory file
    directory=$(dirname "$1")
    file=$(basename "$1")
    ftp_curl -l "ftp://$FTP_HOST/$REMOTE_ROOT/$directory/" 2> /dev/null | tr -d '\r' | grep -qxF "$file"
}

# Waits until a server log has a line matching the finish pattern (an extended regex), then prints
# that log from the start marker on.
wait_for_log() {
    local log=$1 start=$2 finish=$3 timeout=$4 waited=0 content
    while [ "$waited" -lt "$timeout" ]; do
        content=$(ftp_curl "ftp://$FTP_HOST/$REMOTE_ROOT/$log" 2> /dev/null || true)
        if grep -qE "$finish" <<< "$content"; then
            awk -v start="$start" 'index($0, start) {show = 1} show' <<< "$content"
            return 0
        fi
        sleep 10
        waited=$((waited + 10))
    done
    echo "No answer from the server after ${timeout}s. Is the cron job running deploy/server.sh set up in cPanel?" >&2
    return 1
}
