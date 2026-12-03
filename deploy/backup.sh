#!/usr/bin/env bash
#
# CollabSpace backup: the MySQL database and storage/app/private, taken together, kept 14 days.
#
# provision.sh installs this as /usr/local/sbin/collabspace-backup. It runs nightly from /etc/cron.d/collabspace and
# before every migration from deploy.sh. To run it by hand, on the server:
#
#     sudo /usr/local/sbin/collabspace-backup
#
# It runs as root, which signs in to MySQL through the local socket, so no database password is stored anywhere.
#
# Each backup is a folder /var/backups/collabspace/<date_time>/ holding:
#     collabspace.sql.gz   the database (mysqldump --single-transaction: a consistent copy without stopping the site)
#     private.tar.gz       storage/app/private: chat files, document pictures, subject files, submitted PDFs
#     SHA256SUMS           to check the two files later
# A copy of .env goes to /var/backups/collabspace-env/, apart from the dumps, as docs/BACKUP.md asks.
#
# Restore: docs/DEPLOYMENT-AZURE.md, "Restore a backup". Copy backups off the server too: a backup on the same disk
# does not survive losing the VM.

set -Eeuo pipefail
umask 077

APP_DIR=/var/www/collabspace
DB_NAME=collabspace
DEST_ROOT=/var/backups/collabspace
ENV_ROOT=/var/backups/collabspace-env
KEEP_DAYS=14

[ "$(id -u)" -eq 0 ] || { echo "Run with sudo." >&2; exit 1; }

if [ ! -d "$APP_DIR/storage/app/private" ]; then
    echo "$(date '+%F %T') Nothing to back up yet: $APP_DIR is not deployed."
    exit 0
fi

stamp=$(date +%F_%H%M%S)
dest="$DEST_ROOT/$stamp"
install -d -m 700 "$DEST_ROOT" "$ENV_ROOT"
install -d -m 700 "$dest"

# If anything below fails, the half-written folder is removed so it is never mistaken for a good backup.
trap 'rm -rf -- "$dest"; echo "$(date "+%F %T") Backup FAILED; nothing kept." >&2' ERR

mysqldump --single-transaction --quick --no-tablespaces --default-character-set=utf8mb4 \
    --result-file="$dest/$DB_NAME.sql" "$DB_NAME"
gzip "$dest/$DB_NAME.sql"

tar -C "$APP_DIR/storage/app" --exclude=private/livewire-tmp -czf "$dest/private.tar.gz" private

(cd "$dest" && sha256sum "$DB_NAME.sql.gz" private.tar.gz > SHA256SUMS)

if [ -f "$APP_DIR/.env" ]; then
    install -m 600 "$APP_DIR/.env" "$ENV_ROOT/env.$stamp"
fi

trap - ERR

# Rotation: folders and .env copies older than KEEP_DAYS days.
find "$DEST_ROOT" -mindepth 1 -maxdepth 1 -type d -mtime +"$KEEP_DAYS" -exec rm -rf -- {} +
find "$ENV_ROOT" -mindepth 1 -maxdepth 1 -type f -name 'env.*' -mtime +"$KEEP_DAYS" -delete

echo "$(date '+%F %T') Backup OK: $dest ($(du -sh "$dest" | cut -f1))"
