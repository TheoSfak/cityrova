#!/usr/bin/env bash
# CITYROVA backup: the database and the uploaded photos, checked before it counts.
#
#   APP_DIR=/srv/cityrova/cityrova-backend BACKUP_DIR=/var/backups/cityrova deploy/backup.sh
#
# Makes BACKUP_DIR/<UTC time>/ with:
#   db.sql.gz          the whole database (mariadb-dump --single-transaction: consistent, without locking the site)
#   uploads.tar.gz     storage/uploads (photos). Share images, exports, logs and caches are left out: they are
#                      rebuilt, expire, or hold nothing worth keeping.
#   tables.tsv         every table and its row count, read from a scratch database the dump was loaded into
#   manifest.txt       what was backed up, and the newest migration
#   SHA256SUMS         checksums of the two archives
# The backup counts only if the dump loads into a scratch database (SCRATCH_DB, dropped afterwards); otherwise
# the folder is renamed *-FAILED and the script exits 1. Folders older than KEEP_DAYS days are deleted.
#
# The .env file and the push credentials are NOT in the backup: keep them in a password manager.
# This copy stays on the same server; copy BACKUP_DIR elsewhere too (docs/SERVER_GUIDE.md, "Backups").
#
# Database login: MYSQL_DEFAULTS can name a client options file (user, password, host); without it the client
# logs in as the user running the script (root through the local socket on Ubuntu). That login needs to read
# the app's database and create and drop SCRATCH_DB.

set -euo pipefail
umask 077

APP_DIR="${APP_DIR:-/srv/cityrova/cityrova-backend}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/cityrova}"
KEEP_DAYS="${KEEP_DAYS:-14}"
SCRATCH_DB="${SCRATCH_DB:-cityrova_backup_check}"

say() { echo "[$(date -u +%H:%M:%S)] $*"; }
fail() { echo "backup: $*" >&2; exit 1; }

# The MariaDB tools: the new names first, the MySQL-compatible ones otherwise.
MYSQL="${MYSQL:-$(command -v mariadb || command -v mysql || true)}"
MYSQLDUMP="${MYSQLDUMP:-$(command -v mariadb-dump || command -v mysqldump || true)}"
[ -n "$MYSQL" ] && [ -n "$MYSQLDUMP" ] || fail "mariadb / mariadb-dump not found"
client_opts=()
[ -n "${MYSQL_DEFAULTS:-}" ] && client_opts=("--defaults-extra-file=$MYSQL_DEFAULTS")

# The database name from .env (read, not run: .env is not a shell script).
[ -f "$APP_DIR/.env" ] || fail "no $APP_DIR/.env"
DB="$(sed -n 's/^DB_DATABASE=//p' "$APP_DIR/.env" | tail -n 1 | tr -d '\r"'"'"' ')"
[[ "$DB" =~ ^[A-Za-z0-9_]+$ ]] || fail "DB_DATABASE missing or unusual in .env"
[[ "$SCRATCH_DB" =~ ^[A-Za-z0-9_]+$ ]] && [ "$SCRATCH_DB" != "$DB" ] || fail "SCRATCH_DB must be a plain name other than $DB"

stamp="$(date -u +%Y%m%d-%H%M%S)"
out="$BACKUP_DIR/$stamp"
mkdir -p "$out"
cleanup() { "$MYSQL" "${client_opts[@]}" -e "DROP DATABASE IF EXISTS \`$SCRATCH_DB\`" >/dev/null 2>&1 || true; }
trap 'cleanup; [ -d "$out" ] && mv "$out" "$out-FAILED"; echo "backup: FAILED, kept as $out-FAILED" >&2' ERR

say "database $DB → $out/db.sql.gz"
"$MYSQLDUMP" "${client_opts[@]}" --single-transaction --quick --routines --events --triggers --hex-blob \
    --no-tablespaces --default-character-set=utf8mb4 "$DB" | gzip -6 > "$out/db.sql.gz"

say "photos → $out/uploads.tar.gz"
tar -czf "$out/uploads.tar.gz" -C "$APP_DIR/storage" uploads
files="$(tar -tzf "$out/uploads.tar.gz" | grep -vc '/$' || true)"

say "checking: loading the dump into $SCRATCH_DB"
"$MYSQL" "${client_opts[@]}" -e "DROP DATABASE IF EXISTS \`$SCRATCH_DB\`; CREATE DATABASE \`$SCRATCH_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
gzip -dc "$out/db.sql.gz" | "$MYSQL" "${client_opts[@]}" "$SCRATCH_DB"
tables="$("$MYSQL" "${client_opts[@]}" -N -B -e "SELECT table_name FROM information_schema.tables WHERE table_schema = '$SCRATCH_DB' AND table_type = 'BASE TABLE' ORDER BY table_name")"
[ -n "$tables" ] || { echo "backup: the dump has no tables" >&2; false; }
: > "$out/tables.tsv"
rows_total=0
while IFS= read -r t; do
    t="${t%$'\r'}"
    n="$("$MYSQL" "${client_opts[@]}" -N -B -e "SELECT COUNT(*) FROM \`$SCRATCH_DB\`.\`$t\`" | tr -d '\r')"
    printf '%s\t%s\n' "$t" "$n" >> "$out/tables.tsv"
    rows_total=$((rows_total + n))
done <<< "$tables"
newest="$("$MYSQL" "${client_opts[@]}" -N -B -e "SELECT MAX(filename) FROM \`$SCRATCH_DB\`.schema_migrations" | tr -d '\r')"
cleanup

(cd "$out" && sha256sum db.sql.gz uploads.tar.gz > SHA256SUMS)
{
    echo "created_utc=$stamp"
    echo "database=$DB"
    echo "tables=$(wc -l < "$out/tables.tsv" | tr -d ' ')"
    echo "rows=$rows_total"
    echo "newest_migration=$newest"
    echo "upload_files=$files"
} > "$out/manifest.txt"
trap - ERR
say "ok: $(wc -l < "$out/tables.tsv" | tr -d ' ') tables, $rows_total rows, $files photo files, newest migration $newest"

# Old backups go; the newest one always stays.
find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -name '20*' -mtime +"$KEEP_DAYS" ! -name "$stamp" -print -exec rm -rf {} + \
    | sed 's/^/removed old backup /'
