#!/usr/bin/env bash
# CITYROVA update: bring a running server to the newest commit on GitHub.
#
#   sudo /srv/cityrova/deploy/update.sh
#
# In this order, stopping at the first failure:
#   1. fetch, and stop if there is nothing new (FORCE=1 runs the rest anyway)
#   2. a full backup (deploy/backup.sh): no backup, no update
#   3. git pull --ff-only (a server with local edits refuses: fix those first)
#   4. preflight (php bin/console.php preflight): stops BEFORE the database changes if the settings fail
#   5. migrations
#   6. reload PHP-FPM (new code, fresh opcache) and restart the worker (it finishes its job first)
#   7. the health check: /api/v1/health must answer "status":"ok"
# On a failure it prints how to go back. Config files under deploy/ that differ from the installed copies are
# listed at the end: copy those by hand (docs/SERVER_GUIDE.md, "Updating").

set -euo pipefail

REPO_DIR="${REPO_DIR:-/srv/cityrova}"
APP_DIR="${APP_DIR:-$REPO_DIR/cityrova-backend}"
APP_USER="${APP_USER:-cityrova}"
BRANCH="${BRANCH:-main}"
HEALTH_URL="${HEALTH_URL:-https://cityrova.gr/api/v1/health}"
PHP="${PHP:-php}"

say() { echo "[$(date -u +%H:%M:%S)] $*"; }
fail() { echo "update: $*" >&2; exit 1; }

# The checkout belongs to root, so the site itself cannot rewrite its code; git runs as root. The PHP commands
# run as the app user, who reads .env and writes storage/ (docs/SERVER_GUIDE.md, step 4).
as_app() {
    if [ "$(id -un)" = "$APP_USER" ]; then "$@"
    elif command -v runuser >/dev/null; then runuser -u "$APP_USER" -- "$@"
    else sudo -u "$APP_USER" -- "$@"; fi
}

[ -d "$REPO_DIR/.git" ] || fail "$REPO_DIR is not a git checkout"
cd "$REPO_DIR"

old=$(git rev-parse HEAD)
stage="before the update"
on_error() {
    echo >&2
    echo "update: FAILED $stage." >&2
    case "$stage" in
        "before the update"|"while backing up"|"while pulling")
            echo "  Nothing was changed on the site." >&2 ;;
        "at preflight")
            echo "  The code moved to $(git rev-parse --short HEAD) but the database did not change." >&2
            echo "  Fix .env and run this again, or go back:  sudo git -C $REPO_DIR reset --hard $old" >&2 ;;
        *)
            echo "  The code is at $(git rev-parse --short HEAD); it was ${old:0:7}." >&2
            echo "  If the migrations ran, going back means restoring the backup made above:" >&2
            echo "  deploy/restore.sh --check first, then docs/SERVER_GUIDE.md, \"Restoring\"." >&2 ;;
    esac
}
trap on_error ERR

say "fetching $BRANCH"
git fetch --quiet origin "$BRANCH"
incoming=$(git rev-list --count "HEAD..origin/$BRANCH")
if [ "$incoming" = 0 ] && [ "${FORCE:-0}" != 1 ]; then
    say "already at $(git rev-parse --short HEAD): nothing to do"
    exit 0
fi
git log --oneline "HEAD..origin/$BRANCH" | sed 's/^/  new: /'

stage="while backing up"
say "backup first"
APP_DIR="$APP_DIR" "$REPO_DIR/deploy/backup.sh"

stage="while pulling"
git pull --quiet --ff-only origin "$BRANCH"
say "code now at $(git rev-parse --short HEAD)"

stage="at preflight"
(cd "$APP_DIR" && as_app "$PHP" bin/console.php preflight)

stage="while migrating"
(cd "$APP_DIR" && as_app "$PHP" bin/migrate.php)

stage="while restarting the services"
fpm=$(systemctl list-units --type=service --all --plain --no-legend 'php*-fpm.service' | awk '{print $1}' | head -1)
[ -n "$fpm" ] || fail "no php*-fpm service found"
systemctl reload "$fpm"
systemctl restart cityrova-worker.service
say "reloaded $fpm, restarted cityrova-worker"

stage="at the health check"
health=""
for _ in 1 2 3 4 5; do
    health=$(curl -fsS --max-time 10 "$HEALTH_URL" || true)
    case "$health" in *'"status":"ok"'*) break ;; esac
    sleep 2
done
case "$health" in
    *'"status":"ok"'*) say "health: ok" ;;
    *) echo "health answered: ${health:-nothing}" >&2; false ;;
esac
trap - ERR

# Server config files kept in the repository: say which installed copies are now older.
check() { [ -f "$2" ] && ! cmp -s "$REPO_DIR/deploy/$1" "$2" && echo "  deploy/$1 differs from $2"; return 0; }
changed=$(
    check systemd/cityrova-worker.service /etc/systemd/system/cityrova-worker.service
    check systemd/cityrova-backup.service /etc/systemd/system/cityrova-backup.service
    check systemd/cityrova-backup.timer /etc/systemd/system/cityrova-backup.timer
    check systemd/cityrova-logs.service /etc/systemd/system/cityrova-logs.service
    check systemd/cityrova-logs.timer /etc/systemd/system/cityrova-logs.timer
    check nginx/cityrova.conf /etc/nginx/sites-available/cityrova.conf
    check apache/cityrova.conf /etc/apache2/sites-available/cityrova.conf
    for d in /etc/php/*/fpm; do
        check php/cityrova-pool.conf "$d/pool.d/cityrova.conf"
        check php/99-cityrova.ini "$d/conf.d/99-cityrova.ini"
    done
)
if [ -n "$changed" ]; then
    echo "Installed server config is older than the repository's (copy, then reload that service):"
    echo "$changed"
fi
say "updated ${old:0:7} → $(git rev-parse --short HEAD)"
