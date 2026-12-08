# CITYROVA backend (Pure PHP + MariaDB)

One codebase and one MariaDB for the public website, the REST API (`/api/v1`) and the admin panel (`/admin`).
The specification lives in `../cityrova_technical_spec_v2_0_social_first_pure_php_mariadb.md`; progress is tracked in `../IMPLEMENTATION_STATUS.md`.

## Local setup (XAMPP)

```powershell
copy .env.example .env      # then set JWT_SECRET (php -r "echo bin2hex(random_bytes(32));")
C:\xampp\php\php.exe bin\migrate.php
C:\xampp\php\php.exe bin\console.php seed:dev   # dev super admin from DEV_ADMIN_* in .env
..\deploy-xampp.ps1                              # mirror to C:\xampp\htdocs\cityrova
```

Open http://localhost/cityrova, and http://localhost/cityrova/admin for the admin panel.

## Commands

| Command | What it does |
|---|---|
| `php bin/install.php` | First install on a server: `.env`, database, tables, storage, first admin, preflight. Runs once (`--help` for every option) |
| `https://<site>/install` | The same first install in a browser, for hosting without a terminal ([docs/INSTALL_HOSTING.md](../docs/INSTALL_HOSTING.md)). Exists only until the site is installed |
| `php bin/migrate.php` | Apply pending SQL migrations |
| `php bin/worker.php` | Run the background worker (mail, account deletion…) |
| `php bin/worker.php --queue=mail --once` | Drain one queue and exit (cron-friendly) |
| `php bin/console.php admin:create --email=…` | Create or promote an admin (password via `CITYROVA_ADMIN_PASSWORD` or prompt) |
| `php tests/run.php` | Unit + end-to-end tests (`unit` for unit only) |

## Production notes

Follow [docs/SERVER_GUIDE.md](../docs/SERVER_GUIDE.md): from an empty Ubuntu 24.04 server to `preflight` passing, then backups, restoring and updating. The config files it installs are in [`deploy/`](../deploy):

| File | What it is |
|---|---|
| `deploy/nginx/`, `deploy/apache/` | The web server site (use one). Only `public/index.php` runs. |
| `deploy/php/` | The PHP-FPM pool (runs as `cityrova`) and PHP settings |
| `deploy/systemd/` | The worker, the nightly backup and the log cleanup |
| `deploy/backup.sh`, `deploy/restore.sh` | A checked backup of the database and photos, and restoring it |
| `deploy/update.sh` | Backup, pull, preflight, migrate, reload, health check |

`php bin/console.php preflight` must say "Ready for production" before going live.
