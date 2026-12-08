# Installing CITYROVA on hosting with a panel (no terminal)

For hosting managed through a panel such as cPanel or Plesk, where you upload files and have no SSH. With a
VPS and SSH, follow [SERVER_GUIDE.md](SERVER_GUIDE.md) instead: it also sets up the worker service, backups
and the web server.

**What was tested.** The installer was run in a browser against local Apache 2.4 and MariaDB. The tests
covered:
- a fresh install;
- a wrong setup code, an expired form, a wrong database login and mismatched admin passwords;
- a failure part-way, followed by Continue;
- the lock after ten wrong codes;
- signing in as the new admin.

It has not run on a real hosting account yet. Note anything that differs and fix this page.

## What you need

- PHP 8.2 or newer with the extensions `pdo_mysql`, `openssl`, `curl`, `gd`, `fileinfo` and `mbstring`.
  Panels set these under "Select PHP version" or "PHP settings". The installer checks them.
- MariaDB or MySQL.
- SSL for the domain. The free AutoSSL or Let's Encrypt option in the panel is enough. The installer works
  only over https.
- A mailbox to send from, such as `no-reply@cityrova.gr`, with its SMTP details (panel → Email).

## 1. The database

In the panel, open "MySQL Databases":
1. Make an empty database.
2. Make a user with a long password.
3. Give that user **all privileges** on that database.

Note the full names: on shared hosting they often start with your account name, like `account_cityrova`.

## 2. Upload the code

Upload the contents of `cityrova-backend` (everything, including the hidden `.htaccess` and
`.env.example`) to the folder the domain serves, often `public_html`. Do not upload a `.env` or the files in
`storage/`.

- **The best layout:** the panel lets you point the domain's document root at the `public` folder inside the
  upload. Then nothing else is reachable from the web.
- **If the panel cannot change the document root:** the upload's own `.htaccess` sends every request into
  `public/`. It also refuses `.env`, `storage/`, `src/` and the other code folders. On nginx-only hosting that
  file is ignored, so ask the host to point the document root at `public/`.

The `storage` folder and everything in it must be writable by PHP: 755 for folders is usually enough, 775 on
some hosts.

## 3. Run the installer

Open `https://cityrova.gr`. Every page sends you to `https://cityrova.gr/install`.

1. **Setup code.** The page wrote a code to `storage/install-code.txt`. Open that file in the File Manager
   and type the code in.
   - This proves the site is yours: a stranger who finds the page first cannot read your files.
   - After ten wrong codes the file gets a new code.
2. **Settings.** One form asks for:
   - the site address;
   - the database server (usually `localhost`), name, user and password;
   - the SMTP details;
   - the support and privacy emails, and the legal name and address (they appear on the legal pages);
   - the map tiles URL (optional);
   - the first admin.
3. **Install CITYROVA.** It does the following, in under a minute:
   - writes `.env` with the production settings and a new secret key;
   - creates every table and the list of cities;
   - creates the admin.

   Then it writes `storage/installed.lock` and switches itself off: `/install` no longer exists.

If it stops part-way, the page says why, and the settings are kept. Fix the cause in the panel, or in `.env`
with the File Manager, then press **Continue the install**. Steps that finished are not repeated. To start
over with other settings: delete `.env` and `storage/install.pending`, then reload.

## 4. After the install

- **The worker.** It sends the mail and push notifications and processes walks and photos. Without it the site
  looks fine and quietly does none of this.
  - In the panel's **Cron Jobs**, add one that runs every minute. The last page of the installer shows the
    exact command; it looks like:
    `php /home/account/public_html/bin/worker.php --once`
  - Some panels need the full path of PHP, such as `/usr/local/bin/php`, instead of `php`.
- **Backups.** Switch on the panel's daily backups of the database and of the `storage` folder. Keep a copy of
  `.env` in a password manager: the backups of some panels leave it out.
- **The accounts.** Add these to `.env` with the File Manager when you have them. The installer's last page
  lists each one that is still missing. [OWNER_SWITCH_ON.md](OWNER_SWITCH_ON.md) says where each comes
  from:
  - `ANDROID_SHA256_FINGERPRINTS`: the Play key fingerprints, needed to launch;
  - `GOOGLE_CLIENT_IDS`;
  - the Firebase push settings.
- **Check:** `https://cityrova.gr/api/v1/health` answers `"status":"ok"`, and `https://cityrova.gr/admin`
  signs in with the admin you made.

## Updating later

Upload the new code over the old, keeping `.env` and `storage/`. Then apply the new migrations. Without a
terminal, add a one-off Cron Job that runs `php /path/to/bin/migrate.php`, let it run once, then remove it.
Back up the database first.
