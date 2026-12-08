# CITYROVA server guide

From an empty Ubuntu 24.04 server to `preflight` saying "Ready for production", then backups, restoring and
updating. Every config file named here is in [`deploy/`](../deploy); copy it, don't retype it.

**Hostinger, or other hosting with a panel and no terminal?** Use the Git deployment and the browser installer
instead: [INSTALL_HOSTING.md](INSTALL_HOSTING.md).

Commands run as root (`sudo -i` first). Replace `cityrova.gr` everywhere if the domain differs, including in the
files under `deploy/`.

**What was tested where.** The backup and restore scripts were run for real against a MariaDB copy of the app,
including the failure cases (a damaged archive, a wrong record, a failed dump, an occupied target). `update.sh`
was run against a clone of the repository, with `systemctl` stood in by a stub. The Apache config was
syntax-checked and served test requests on Apache 2.4.58. `bin/install.php` was run against empty MariaDB
databases, with and without questions. The installed copy answered the health check and served its pages.
It was not run as root with the `chown` steps on Linux: that is part of the first install. **The nginx, PHP-FPM and systemd files and the
commands in this guide have not been run on Ubuntu yet:** the first install is that test. Note anything that
differs and fix this guide.

## Before you start

- A VPS with Ubuntu 24.04, at least 2 GB of memory and 20 GB of disk, with SSH as root or a sudo user.
- The domain's DNS, where you can add records.
- An SMTP account that may send as `no-reply@cityrova.gr` (sign-in codes and account mail need it).
- The SHA-256 fingerprints of the Play app signing key and the upload key (Play Console → Test and release →
  App integrity), for Android App Links. See [PLAY_RELEASE.md](PLAY_RELEASE.md).
- For push notifications: the Firebase project id and a service-account JSON file.
- The owner's accounts (Play signing key, Firebase, Google sign-in): [OWNER_SWITCH_ON.md](OWNER_SWITCH_ON.md)
  says what goes where. Mail and the Play key are needed to launch; the others can follow.
- A place for backup copies **off this server** (another machine, or object storage). See [Backups](#backups).
- A password manager for `.env`, the database password and the Firebase file. The backups leave them out.

## 1. DNS

Add `A` records (and `AAAA` if the server has IPv6) for `cityrova.gr` and `www.cityrova.gr`, pointing at the
server. Wait until `dig +short cityrova.gr` from your own computer answers with the server's address: step 7
needs it.

## 2. System and firewall

```sh
apt update && apt full-upgrade -y
timedatectl set-timezone UTC
apt install -y unattended-upgrades ufw
dpkg-reconfigure -plow unattended-upgrades      # answer Yes: security fixes install themselves

ufw allow OpenSSH
ufw allow 80/tcp
ufw allow 443/tcp
ufw enable
```

Port 80 stays open for the certificate renewals; everything on it moves to https.

## 3. Packages

nginx is the main path in this guide. For Apache install `apache2` instead of `nginx`, and see the Apache notes
in step 7.

```sh
apt install -y nginx mariadb-server git certbot \
  php8.3-fpm php8.3-cli php8.3-mysql php8.3-gd php8.3-curl php8.3-mbstring php8.3-xml
```

Check that PHP has everything the app uses (the command line also needs `pcntl`, so the worker can stop
cleanly):

```sh
php -r 'foreach (["pdo_mysql","openssl","curl","gd","fileinfo","mbstring","exif","simplexml","ctype","pcntl"] as $e) echo str_pad($e, 10), extension_loaded($e) ? "ok" : "MISSING", PHP_EOL;'
```

All ten must say `ok`. Composer is not needed: the app has no third-party PHP packages.

## 4. The code and its user

The site runs as its own user, `cityrova`, which may write to `storage/` and nothing else. The code itself
belongs to root, so a fault in the site cannot rewrite the app.

```sh
adduser --system --group --no-create-home --home /srv/cityrova cityrova
git clone https://github.com/TheoSfak/cityrova.git /srv/cityrova
cd /srv/cityrova/cityrova-backend
chown -R cityrova:cityrova storage
chmod -R u=rwX,g=rX,o= storage
```

`storage/` holds the uploaded photos, data exports, share images, logs and caches. Its folders come with the
code.

## 5. Database

```sh
mariadb-secure-installation        # Enter for the current root password, then: Y to every question
                                   # except switching root to a password (keep root on the socket login)
```

Make the app's database and its own login. Pick a long random password and keep it in the password manager:

```sh
mariadb <<'SQL'
CREATE DATABASE cityrova CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'cityrova'@'localhost' IDENTIFIED BY 'PUT-THE-PASSWORD-HERE';
GRANT ALL PRIVILEGES ON cityrova.* TO 'cityrova'@'localhost';
SQL
```

MariaDB listens only on the server itself by default; keep it that way.

## 6. Settings, PHP and the first admin

### The installer: .env, tables and the first admin

```sh
cd /srv/cityrova/cityrova-backend
php bin/install.php
chown root:cityrova .env && chmod 640 .env
chown -R cityrova:cityrova storage            # it ran as root: hand storage/ back to the site
```

It asks its questions, then works through these in order and stops at the first problem:

1. checks PHP 8.2+ and the extensions;
2. writes `.env` with the production values (`APP_ENV=production`, debug off, secure cookies, no development
   admin) and a new `JWT_SECRET`. Changing that secret later signs everyone out;
3. tries the database login from step 5;
4. makes the storage folders;
5. runs every migration;
6. makes the first admin. That account signs in at `https://cityrova.gr/admin`;
7. runs preflight.

| Question | Answer |
|---|---|
| Site address | `https://cityrova.gr` (the default) |
| Database server, port, name, user, password | `localhost`, `3306`, `cityrova`, `cityrova`, the password from step 5 |
| SMTP server, port, encryption, user, password | the mail account's. Left empty, mail only goes to `storage/mail` and preflight fails |
| Mail from, support and privacy email | `no-reply@`, `support@` and `privacy@cityrova.gr` by default: they appear on the site |
| Legal name and address | the real ones: they appear in the legal pages |
| Map tiles URL | only for the few devices without WebGL2: every other map uses OpenFreeMap's free vector map (`MAP_STYLE_URL`, nothing to set). Empty keeps OpenStreetMap's own server, fine for that small share |
| Admin email, name, password | the first admin, asked twice. Passwords are never shown |

**Without questions.** `php bin/install.php --help` lists an option for every answer. Passwords are read from
`CITYROVA_DB_PASSWORD`, `CITYROVA_SMTP_PASSWORD` and `CITYROVA_ADMIN_PASSWORD` instead, so they stay out of
the shell history.

**It runs once.** At the end it writes `storage/installed.lock`, and after that it refuses to run. Updates
use `deploy/update.sh` (see [Updating](#updating)). A run that stopped part-way can simply be run again:
- it keeps the `.env` it already wrote;
- migrations that finished are not repeated;
- an existing admin is kept.

**Settings to add to `.env` later**, when the accounts exist ([OWNER_SWITCH_ON.md](OWNER_SWITCH_ON.md)).
Preflight lists each one as `missing` until then:

| Setting | Production value |
|---|---|
| `ANDROID_SHA256_FINGERPRINTS` | the Play signing and upload key fingerprints, comma-separated. Needed to launch. |
| `GOOGLE_CLIENT_IDS` | the OAuth client ids of Google Sign-In |
| `PUSH_DRIVER`, `FCM_PROJECT_ID`, `FCM_CREDENTIALS` | `fcm`, the project id, `/etc/cityrova/fcm.json`. The installer leaves push off (`none`). |

For push notifications, put the Firebase service-account file outside the code:

```sh
install -d -m 750 -o root -g cityrova /etc/cityrova
install -m 640 -o root -g cityrova fcm.json /etc/cityrova/fcm.json   # from wherever you uploaded it
```

### PHP-FPM

```sh
cd /srv/cityrova/deploy
cp php/cityrova-pool.conf /etc/php/8.3/fpm/pool.d/cityrova.conf
cp php/99-cityrova.ini /etc/php/8.3/fpm/conf.d/99-cityrova.ini
cp php/99-cityrova.ini /etc/php/8.3/cli/conf.d/99-cityrova.ini
rm /etc/php/8.3/fpm/pool.d/www.conf          # the default pool is not used
php-fpm8.3 -t && systemctl reload php8.3-fpm
ls -l /run/php/cityrova.sock                  # owned by www-data: the web server may talk to it
```

The pool allows 20 PHP processes at once, about 1 GB of memory at full load. On a 2 GB server with MariaDB that
is the limit. Lower `pm.max_children` on a smaller server.

More admins later: `sudo -u cityrova php bin/console.php admin:create --email=… --name="…" [--role=admin|moderator]`.
It asks for the password.

## 7. HTTPS and the web server

### nginx

First a temporary site that only answers Let's Encrypt, then the certificate, then the real site:

```sh
mkdir -p /var/www/letsencrypt
rm /etc/nginx/sites-enabled/default
cp /srv/cityrova/deploy/nginx/cityrova-bootstrap.conf /etc/nginx/sites-available/
ln -s /etc/nginx/sites-available/cityrova-bootstrap.conf /etc/nginx/sites-enabled/
nginx -t && systemctl reload nginx

certbot certonly --webroot -w /var/www/letsencrypt -d cityrova.gr -d www.cityrova.gr \
  --deploy-hook "systemctl reload nginx"

rm /etc/nginx/sites-enabled/cityrova-bootstrap.conf
cp /srv/cityrova/deploy/nginx/cityrova.conf /etc/nginx/sites-available/
ln -s /etc/nginx/sites-available/cityrova.conf /etc/nginx/sites-enabled/
nginx -t && systemctl reload nginx
```

certbot installs its own timer for renewals. `certbot renew --dry-run` checks that renewal works; the
deploy hook reloads nginx after each one.

### Apache instead of nginx

The Apache site file needs the certificate to exist before Apache will load it. Get the certificate first
with certbot's own short-lived server, then hand renewals to the webroot:

```sh
mkdir -p /var/www/letsencrypt
systemctl stop apache2
certbot certonly --standalone -d cityrova.gr -d www.cityrova.gr
a2enmod ssl rewrite headers proxy_fcgi setenvif
a2dissite 000-default
cp /srv/cityrova/deploy/apache/cityrova.conf /etc/apache2/sites-available/
a2ensite cityrova
apache2ctl configtest && systemctl start apache2
certbot reconfigure --cert-name cityrova.gr --webroot --webroot-path /var/www/letsencrypt \
  --deploy-hook "systemctl reload apache2"
```

## 8. Background services

The worker sends mail and push notifications, processes walks and photos, carries out account deletions, and
every five minutes does the housekeeping. Without it the app looks fine and quietly does none of this.

```sh
cd /srv/cityrova/deploy/systemd
cp cityrova-worker.service cityrova-backup.service cityrova-backup.timer \
   cityrova-logs.service cityrova-logs.timer /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now cityrova-worker.service cityrova-backup.timer cityrova-logs.timer
systemctl status cityrova-worker --no-pager       # active (running)
journalctl -u cityrova-worker -n 20               # its log
```

Run the first backup now rather than waiting for the night, and check it:

```sh
systemctl start cityrova-backup.service && journalctl -u cityrova-backup -n 5
ls /var/backups/cityrova/
/srv/cityrova/deploy/restore.sh --check /var/backups/cityrova/<the folder it made>
```

## 9. Preflight and the health check

```sh
cd /srv/cityrova/cityrova-backend
sudo -u cityrova php bin/console.php preflight
curl -s https://cityrova.gr/api/v1/health
```

Preflight must end with "Ready for production". Its second part, "Your accounts", shows each outside
account as `set`, `missing` or `wrong` ([OWNER_SWITCH_ON.md](OWNER_SWITCH_ON.md) sets them up). `missing`
is allowed for Apple until the iOS app ships, and for push and Google sign-in if you leave them off. The health
check must answer `"status":"ok"` with `"database":"ok"`.

Then from your own computer, check:

- `https://cityrova.gr` opens the public page.
- `http://cityrova.gr` and `https://www.cityrova.gr` both end at `https://cityrova.gr`.
- `https://cityrova.gr/.well-known/assetlinks.json` lists the Android fingerprints.
- `https://cityrova.gr/admin` signs in with the admin from step 6.

The server is ready. Next: the owner's switch-on guide (Phase 10, step 6) and the store listing.

## Backups

Every night at 03:30 (server time, UTC) `cityrova-backup.timer` makes `/var/backups/cityrova/<time>/`:

- **What is in it:** the whole database and the uploaded photos.
- **How it is checked:** the database dump is loaded into a scratch database. Every table's row count is
  recorded in `tables.tsv`, and only then does the backup count. A failed backup leaves a folder ending in
  `-FAILED` and a failed `cityrova-backup.service` (`systemctl --failed` shows it).
- **How long they stay:** folders older than 14 days are deleted.
- **What is left out:** `.env`, `/etc/cityrova/fcm.json` and the server configs. `.env` and the Firebase file
  are in the password manager; the configs are in `deploy/`.

**A backup on the same server is not a backup:** a lost disk, a deleted server or a break-in takes both. Copy
the backups somewhere else every day. Two ways:

- **Pulled by another machine (best):** from a computer or server you control, every day:
  `rsync -a --ignore-existing root@cityrova.gr:/var/backups/cityrova/ /backups/cityrova/`. The web server holds
  no key to that machine, so a break-in cannot reach the copies.
- **Pushed to object storage:** with `rclone` (any S3-compatible service), after the backup:
  `rclone copy /var/backups/cityrova remote:cityrova-backups`. Use `copy`, never `sync`, so a deletion here
  is not copied there. Turn on the bucket's versioning or object lock, and give this key write access only.

The backups contain people's personal data: the copy must be as private as the server. Encrypt it at rest, and
keep it inside the EU.

Once a month, test one off-site copy for real: `deploy/restore.sh --check <folder>` on any machine with MariaDB.

## Restoring

Onto a new server, after a loss:

1. Steps 1 to 5 of this guide, as written: DNS, system, packages, code, empty database.
2. Copy the newest good backup folder to the server, for example to `/root/restore/<folder>`, and test it:
   `/srv/cityrova/deploy/restore.sh --check /root/restore/<folder>`.
3. The database and the photos. Both commands refuse a target that is not empty:
   ```sh
   /srv/cityrova/deploy/restore.sh --into cityrova /root/restore/<folder>
   /srv/cityrova/deploy/restore.sh --photos /srv/cityrova/cityrova-backend/storage /root/restore/<folder>
   chown -R cityrova:cityrova /srv/cityrova/cityrova-backend/storage
   ```
4. `.env` and the Firebase file from the password manager, as in step 6. Keep the same `JWT_SECRET`, and
   people stay signed in.
5. Step 6 from "PHP-FPM" on, but skip `admin:create`: the admins come back with the database. Run
   `migrate.php` anyway: newer code may bring newer tables.
6. Steps 7 to 9.

The photos' share images and caches are rebuilt by themselves; data exports older than the backup are gone, and
people can ask again.

To go back on the same server after a bad update, restore into a new empty database first, look at it, then
point `DB_DATABASE` at it. Never restore over the live database.

## Updating

```sh
sudo /srv/cityrova/deploy/update.sh
```

It stops at the first failure and says how to go back:

1. It fetches the latest code and stops if there is nothing new.
2. It makes a full backup.
3. It moves the code forward (`git pull --ff-only`).
4. It runs preflight, before anything touches the database.
5. It runs the migrations.
6. It reloads PHP-FPM and restarts the worker.
7. It checks `/api/v1/health`.

At the end it lists any config file in `deploy/` that is newer than the installed copy. Copy those by hand, as
in steps 6–8, and reload that service.

## Where to look when something is wrong

| What | Where |
|---|---|
| The app's own log | `storage/logs/app-YYYY-MM-DD.log` (kept 30 days) |
| PHP errors | `storage/logs/php-error.log`; slow requests: `/var/log/php-fpm-cityrova-slow.log` |
| The web server | `/var/log/nginx/error.log` (Apache: `/var/log/apache2/cityrova.error.log`) |
| The worker | `journalctl -u cityrova-worker` |
| Backups | `journalctl -u cityrova-backup`, and `ls /var/backups/cityrova` |
| Anything that failed | `systemctl --failed` |
