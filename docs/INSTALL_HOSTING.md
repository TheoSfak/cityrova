# Installing CITYROVA on Hostinger (or any panel hosting with Git)

How it works: Hostinger copies this GitHub repository into the site's folder and pulls every new push by
itself. You then open `https://cityrova.gr/install` once, type the database name, user and password and your
admin account, and the installer does the rest. After that, each push reaches the site within seconds. Its
database changes are applied on the first visit after it arrives.

With a VPS and SSH, follow [SERVER_GUIDE.md](SERVER_GUIDE.md) instead.

**What was tested.** The repository was copied the way a Git deployment does into a local Apache folder,
then installed in the browser. That covered:
- every page leading to the installer;
- `.git`, `.env`, the code, the docs and the app folder being refused;
- wrong logins and the 15-minute pause after 20 of them;
- the finished site, and signing in as the admin;
- a new migration applied on the next visit;
- a broken migration logged without taking the site down.

It has not run on Hostinger itself yet. Note anything that differs and fix this page.

## Once, in Hostinger's hPanel

1. **SSL.** Websites → your site → Security → SSL: make sure the free certificate is on. The installer works
   only over https.
2. **PHP.** Advanced → PHP Configuration: PHP 8.2 or newer. The extensions CITYROVA needs (`pdo_mysql`,
   `openssl`, `curl`, `gd`, `fileinfo`, `mbstring`) are on by default; the installer checks them.
3. **The database.** Databases → Management: make a new MySQL database with a user and a long password.
   Write down the three names exactly as shown. They start with your account number, like
   `u123456789_cityrova`.
4. **Empty the site folder.** Files → File Manager → `public_html`: delete what Hostinger put there (such as
   `default.php`). Git can only deploy into an empty folder.
5. **Connect the repository.** Advanced → Git:
   - Repository: `https://github.com/TheoSfak/cityrova.git`
   - Branch: `main`
   - Directory: leave empty (that is `public_html` itself)

   Press **Create**, then **Deploy**. The repository is public, so no key is needed.
6. **Deploy on every push.** On the same Git page, open **Auto Deployment** and copy the webhook URL. On
   GitHub, open the repository → Settings → Webhooks → Add webhook:
   - Payload URL: the URL from Hostinger
   - Content type: `application/json`
   - Which events: just the push event

## Then the installer

Open `https://cityrova.gr`. Every page leads to `https://cityrova.gr/install` (`/install.php` works too).

- **Database:** the three names from step 3. The database server is always Hostinger's own (`localhost`), so
  there is no field for it.
- **First admin:** your name, email and a password, twice.
- **More settings:** optional. Everything here can be changed later in `cityrova-backend/.env`:
  - the site address;
  - the mailbox for sending mail. Hostinger's is `smtp.hostinger.com`, port 465, SSL, with a mailbox you make
    under Emails;
  - the contact emails and the legal name and address;
  - the fallback map tiles, for the few devices that cannot draw the vector map. The maps themselves use
    OpenFreeMap, free and with nothing to set.

Press **Install CITYROVA**. In under a minute it does the following, then switches itself off for good:
- writes `cityrova-backend/.env` with production settings and a new secret key;
- creates every table and the list of cities;
- creates your admin account.

**Why there is no setup code.** Finishing the install needs a working login on Hostinger's own MySQL, and only
you made one. Someone who opens `/install` before you cannot point the site at a database of their own. After
20 wrong logins the page also refuses for 15 minutes. Still, run the installer right after the first deploy.

If it stops part-way, the page says why, and the settings are kept. Fix the cause, then press **Continue the
install**. To start over with other settings, delete `cityrova-backend/.env` and
`cityrova-backend/storage/install.pending` in the File Manager.

## After the install

- **The worker.** It sends the mail and push notifications and processes walks and photos. Without it the site
  looks fine and quietly does none of this.
  - Go to Advanced → Cron Jobs and choose type **PHP**, not Custom. Hostinger's Custom type refused
    `cd … && php …`: Run now answered "The cron job didn't start".
  - Command to Run: Hostinger fills in `/usr/bin/php /home/u…/` itself. Type the rest:
    `domains/cityrova.gr/public_html/cityrova-backend/bin/worker.php --once`
  - Set every time field to its "every" option: Every minute (*), Every hour (*), Every day (*), Every
    month (*) and Every weekday (*). They are at the top or bottom of each menu, and all five are needed;
    picking a number such as 1 for the hour would make it run only during that hour.
  - Press **Run now**, then **View Output**: it says `Processed 0 job(s).` This is how cityrova.gr's own
    job was set up and checked on 8 December 2026. Hostinger's `/usr/bin/php` was new enough.
- **Backups.** Hostinger keeps daily backups on its business plans. Also keep a copy of
  `cityrova-backend/.env` in a password manager.
- **The accounts.** Add these to `cityrova-backend/.env` with the File Manager when you have them. The
  installer's last page lists each one that is still missing, and [OWNER_SWITCH_ON.md](OWNER_SWITCH_ON.md)
  says where each comes from:
  - `ANDROID_SHA256_FINGERPRINTS`: needed to launch;
  - `GOOGLE_CLIENT_IDS`;
  - the Firebase push settings.
- **Check:** `https://cityrova.gr/api/v1/health` answers `"status":"ok"`, and `https://cityrova.gr/admin`
  signs in.

## How updates work

Every push to `main` on GitHub:
1. **The code.** Hostinger pulls the new code within seconds.
2. **The database.** The first visit after that applies any new migrations, once, under a lock.
   - If one fails, the error goes to `cityrova-backend/storage/logs/` and the site keeps running.
   - It is tried again every five minutes, so a fixed migration in the next push applies by itself.
3. **What stays.** `.env` and everything in `storage/` (photos, logs, the install lock) are not in git, so a
   deployment never touches them.

Hostinger's backups are the way back if a change goes wrong.

## Where the files are

Only `cityrova-backend/public/` is served. The repository's own `.htaccess` sends every request there, and
refuses `.git`, `.env` and every other dot-file. Everything else in the repository (the code, `storage/`, the
Android app, the docs) is never sent to a visitor.
