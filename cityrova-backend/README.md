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
| `php bin/migrate.php` | Apply pending SQL migrations |
| `php bin/worker.php` | Run the background worker (mail, account deletion…) |
| `php bin/worker.php --queue=mail --once` | Drain one queue and exit (cron-friendly) |
| `php bin/console.php admin:create --email=…` | Create or promote an admin (password via `CITYROVA_ADMIN_PASSWORD` or prompt) |
| `php tests/run.php` | Unit + end-to-end tests (`unit` for unit only) |

## Production notes

- Point the web server's document root at `public/`. Set `APP_BASE_PATH=` (empty), `APP_URL=https://cityrova.gr`, `SECURE_COOKIES=true`, `APP_ENV=production`, `APP_DEBUG=false`.
- Run `bin/worker.php` under Supervisor/systemd.
- Set `GOOGLE_CLIENT_IDS`, `ANDROID_SHA256_FINGERPRINTS` and the SMTP settings.
