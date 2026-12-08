#!/usr/bin/env bash
# CITYROVA restore, from a folder made by deploy/backup.sh.
#
#   deploy/restore.sh --check BACKUP            test it: load it into a scratch database, compare every table's
#                                               row count and the photo list with what the backup recorded, then
#                                               drop the scratch database. Changes nothing else.
#   deploy/restore.sh --into DATABASE BACKUP    load the database into DATABASE, which must exist and be empty
#                                               (for a new server, or a copy to inspect).
#   deploy/restore.sh --photos DIR BACKUP       unpack the photos into DIR/uploads; DIR/uploads must be empty
#                                               or missing (on a new server, DIR is storage/).
#
# BACKUP is a folder such as /var/backups/cityrova/20261208-033000. It refuses to overwrite anything: a
# database with tables or a photo folder with files is left alone.
# Database login as in backup.sh: MYSQL_DEFAULTS names a client options file, otherwise the local socket login.

set -euo pipefail
umask 077

SCRATCH_DB="${SCRATCH_DB:-cityrova_restore_check}"
say() { echo "[$(date -u +%H:%M:%S)] $*"; }
fail() { echo "restore: $*" >&2; exit 1; }
usage() { sed -n '2,15p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }

MYSQL="${MYSQL:-$(command -v mariadb || command -v mysql || true)}"
[ -n "$MYSQL" ] || fail "mariadb not found"
client_opts=()
[ -n "${MYSQL_DEFAULTS:-}" ] && client_opts=("--defaults-extra-file=$MYSQL_DEFAULTS")
sql() { "$MYSQL" "${client_opts[@]}" -N -B -e "$1" | tr -d '\r'; }

mode="${1:-}"
case "$mode" in
    --check) [ $# -eq 2 ] || usage; src="$2" ;;
    --into|--photos) [ $# -eq 3 ] || usage; target="$2"; src="$3" ;;
    *) usage ;;
esac
[ -f "$src/manifest.txt" ] && [ -f "$src/SHA256SUMS" ] || fail "$src is not a finished backup (no manifest.txt / SHA256SUMS)"

say "checksums"
(cd "$src" && sha256sum --quiet -c SHA256SUMS) || fail "the archives do not match their checksums"

# Loads the dump into an empty database.
load() {
    local db="$1"
    [[ "$db" =~ ^[A-Za-z0-9_]+$ ]] || fail "unusual database name: $db"
    local count
    count="$(sql "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$db'")"
    [ "$count" = "0" ] || fail "database $db already has $count table(s); restore only into an empty one"
    say "loading the database into $db"
    gzip -dc "$src/db.sql.gz" | "$MYSQL" "${client_opts[@]}" "$db"
}

# Compares the row count of every table in $1 with tables.tsv. Prints the differences; returns 1 if any.
compare() {
    local db="$1" bad=0 t want got
    while IFS=$'\t' read -r t want; do
        got="$(sql "SELECT COUNT(*) FROM \`$db\`.\`$t\`" 2>/dev/null || echo missing)"
        if [ "$got" != "$want" ]; then echo "  $t: backup recorded $want, restored $got"; bad=1; fi
    done < "$src/tables.tsv"
    local have
    have="$(sql "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$db' AND table_type = 'BASE TABLE'")"
    [ "$have" = "$(wc -l < "$src/tables.tsv" | tr -d ' ')" ] || { echo "  $have tables restored, $(wc -l < "$src/tables.tsv" | tr -d ' ') recorded"; bad=1; }
    return $bad
}

case "$mode" in
    --check)
        [[ "$SCRATCH_DB" =~ ^[A-Za-z0-9_]+$ ]] || fail "unusual SCRATCH_DB"
        trap 'sql "DROP DATABASE IF EXISTS \`$SCRATCH_DB\`" >/dev/null 2>&1 || true' EXIT
        sql "DROP DATABASE IF EXISTS \`$SCRATCH_DB\`; CREATE DATABASE \`$SCRATCH_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" >/dev/null
        load "$SCRATCH_DB"
        say "comparing every table with the backup's record"
        compare "$SCRATCH_DB" || fail "the restored database differs from the backup's record"
        newest="$(sql "SELECT MAX(filename) FROM \`$SCRATCH_DB\`.schema_migrations")"
        [ "newest_migration=$newest" = "$(grep '^newest_migration=' "$src/manifest.txt")" ] || fail "newest migration differs: $newest"
        files="$(tar -tzf "$src/uploads.tar.gz" | grep -vc '/$' || true)"
        [ "upload_files=$files" = "$(grep '^upload_files=' "$src/manifest.txt")" ] || fail "photo archive holds $files files, not as recorded"
        say "restore check passed: $(grep '^tables=' "$src/manifest.txt" | cut -d= -f2) tables and $(grep '^rows=' "$src/manifest.txt" | cut -d= -f2) rows as recorded, newest migration $newest, $files photo files"
        ;;
    --into)
        [ -n "$(sql "SELECT SCHEMA_NAME FROM information_schema.schemata WHERE SCHEMA_NAME = '$target'")" ] \
            || fail "database $target does not exist; create it first (utf8mb4)"
        load "$target"
        compare "$target" || fail "the restored database differs from the backup's record"
        say "database restored into $target: every table as recorded"
        ;;
    --photos)
        [ -d "$target" ] || fail "$target is not a folder"
        if [ -d "$target/uploads" ] && [ -n "$(find "$target/uploads" -type f ! -name .gitkeep -print -quit)" ]; then
            fail "$target/uploads already has files; restore only into an empty one"
        fi
        say "unpacking photos into $target/uploads"
        tar -xzf "$src/uploads.tar.gz" -C "$target"
        files="$(find "$target/uploads" -type f ! -name .gitkeep | wc -l | tr -d ' ')"
        say "photos restored: $files files"
        ;;
esac
