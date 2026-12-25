# CITYROVA owner switch-on guide

The things only the owner can do, because they need the owner's own accounts:
- the key that signs the app for Google Play;
- the mail account;
- Firebase for push notifications;
- Google sign-in.

For each one, this guide says where it comes from and where it goes.

Two reports show what is in place and what is still missing. Run both after each part:

- **On the computer that builds the app:** `npm run release-check` in `cityrova-app/`.
  - It checks the upload key, the Firebase file and the Google client id.
  - It prints the values the server must match.
  - It never prints a password.
- **On the server:** `sudo -u cityrova php bin/console.php preflight` in `/srv/cityrova/cityrova-backend`.
  - Under "Your accounts", each account shows as `set`, `missing` or `wrong`.

A `wrong` item always blocks the launch. A `missing` item blocks it only for the Play signing key and mail. Push and Google sign-in are optional: without push, the app has no notifications on the phone; without Google sign-in, the app shows no Google button.

> Google's consoles rename their menus often. The paths below are as of December 2026. If a menu has moved,
> search the console for the page's name. None of these steps could be tried from here (no accounts yet):
> note what differs and correct this guide.

## At a glance

| What | Where it comes from | Where it goes | Secret? |
|---|---|---|---|
| Upload key (`.jks`) | you make it with `keytool` | outside the repository, named in `cityrova-app/android/keystore.properties` | **yes**: the file and its password |
| App signing key fingerprints (SHA-256, SHA-1) | Play Console, App signing | `ANDROID_SHA256_FINGERPRINTS` (server); the SHA-1 goes to the Android OAuth client | no |
| Upload key fingerprints | `npm run release-check` | the same two places, for test builds | no |
| SMTP login | your mail provider | Admin → Settings → Email, or `SMTP_*` (server) | **yes**: the password |
| `google-services.json` | Firebase, Android app | `cityrova-app/android/app/` (git-ignored) | no, but keep it out of the public repository |
| Firebase service-account key (`.json`) | Firebase, Service accounts | `/etc/cityrova/fcm.json`, named by `FCM_CREDENTIALS` (server) | **yes**: it can send push to every user |
| Firebase project id | Firebase, Project settings | `FCM_PROJECT_ID` (server) | no |
| Google web client id | Google Cloud, Credentials | `cityrovaGoogleClientId` (app build) and `GOOGLE_CLIENT_IDS` (server) | no |

Keep every secret in a password manager, and the upload key also in a second safe place. The repository is public: none of the secret files may ever go into it. `.gitignore` already covers `keystore.properties`, `*.jks`, `*.keystore` and `google-services.json`.

## 1. The upload key and Play App Signing

Google signs the app for the phones (the **app signing key**, which Google keeps). You sign what you upload (the **upload key**, which you keep). If the upload key is lost, Play support can replace it; that takes days, not months.

1. **Make the upload key once**, outside the repository (for example in `Documents\cityrova-keys\`), from a terminal:
   ```
   keytool -genkeypair -v -keystore cityrova-upload.jks -alias cityrova-upload -keyalg RSA -keysize 4096 -validity 10000
   ```
   - `keytool` comes with Android Studio, in `C:\Program Files\Android\Android Studio\jbr\bin\`.
   - Pick a long password, and save it and the `.jks` file in the password manager.
2. **Name it in the build:** copy `cityrova-app/android/keystore.properties.example` to `keystore.properties` and fill it in. `storeFile` is relative to `cityrova-app/android/`, or an absolute path.
3. **Check:** run `npm run release-check`. The upload key must say `set`. Note the SHA-256 and SHA-1 it prints.
4. **Create the app in Play Console** (play.google.com/console): Create app, name CITYROVA, default language Greek, App, Free.
5. **Upload a first release** to Internal testing:
   - Build it with `gradlew.bat bundleRelease` ([PLAY_RELEASE.md](PLAY_RELEASE.md), section 3).
   - The upload enrols the app in Play App Signing: Google then holds the app signing key.
6. **Get the app signing key's fingerprints:**
   - Play Console → the app → Test and release → App integrity → App signing.
   - "App signing key certificate" gives a SHA-256 and a SHA-1. Copy both.
   - The "Upload key certificate" values there should match the ones `release-check` printed.
7. **Server `.env`:**
   ```
   ANDROID_SHA256_FINGERPRINTS=<app signing SHA-256>,<upload key SHA-256>
   ```
   - The app signing key makes the Play-installed app open `cityrova.gr` links.
   - The upload key does the same for builds you install yourself.
8. **Check:**
   - `preflight` shows "Play app signing" `set` with 2 fingerprints.
   - `https://cityrova.gr/.well-known/assetlinks.json` lists both.
   - In Play Console, Grow users → Deep links shows `cityrova.gr` verified once the release is installed.

## 2. Mail

Sign-up confirmations, password resets and account messages go by email. Without mail, no one can finish signing up.

1. **Get an SMTP login** that may send as `no-reply@cityrova.gr`, from the domain's mail provider or a sending service in the EU.
2. **Admin → Settings → Email (SMTP)** (super admin only): tick "send through SMTP", then fill in:
   - the sender address and name;
   - the server, encryption and port (Hostinger: `smtp.hostinger.com`, SSL, 465);
   - the mailbox login and password.

   Save, then use "send test email" on the same page: it sends at once and shows the server's error if it fails. The password is stored encrypted with a key derived from `JWT_SECRET`; if that secret changes, type the password again. What you save there replaces these `.env` lines, which still work on their own:
   ```
   MAIL_DRIVER=smtp
   SMTP_HOST=…
   SMTP_PORT=587
   SMTP_ENCRYPTION=tls
   SMTP_USERNAME=…
   SMTP_PASSWORD=…
   ```
3. **DNS:** the provider's SPF and DKIM records for `cityrova.gr`, and a DMARC record. Without them, the mail lands in spam.
4. **Check:**
   - `preflight` shows "Mail" `set`.
   - Sign up with a new address of your own: the confirmation arrives, and not in spam.

## 3. Firebase: push notifications

Firebase delivers the notifications to the phone. The app sends only names and walk titles, never places or message text.

1. **Create the project:** console.firebase.google.com → Create a project, for example `cityrova`.
   - Turn **Google Analytics off**. The app does not use it, and it would add data to the Data safety form.
2. **Add the Android app** (the Android icon on the project's start page):
   - Package name `gr.cityrova.app`, nickname CITYROVA. The SHA-1 is not needed for push.
   - Download `google-services.json` and put it at `cityrova-app/android/app/google-services.json`. It is git-ignored: never add it by hand.
   - Skip the steps about adding the Firebase SDK: the build already has them, and turns push on whenever this file is present.
3. **Get the server's key:** Project settings (the gear) → Service accounts → Generate new private key.
   - This downloads a JSON file. **It is a secret**: anyone with it can send notifications to every user.
   - Save it in the password manager, copy it to the server, and delete the downloaded copy:
     ```
     install -d -m 750 -o root -g cityrova /etc/cityrova
     install -m 640 -o root -g cityrova fcm.json /etc/cityrova/fcm.json
     shred -u fcm.json
     ```
4. **Find the project id:** Project settings → General → Project ID. This is the id, not the project's display name.
5. **Server `.env`:**
   ```
   PUSH_DRIVER=fcm
   FCM_PROJECT_ID=<project id>
   FCM_CREDENTIALS=/etc/cityrova/fcm.json
   ```
6. **Make sure the API is on:** Project settings → Cloud Messaging must show "Firebase Cloud Messaging API (V1): Enabled". It is on by default for new projects.
7. **Check:**
   - `preflight` shows "Firebase push" `set`, with the project id. It is `wrong` if the key file is missing, unreadable for the `cityrova` user, not a service-account key, or for another project.
   - `npm run release-check` shows the same project id. Rebuild the app.
8. **Try it on a phone:**
   - Allow notifications in the app (the notifications screen asks on Android 13 and later).
   - From a second account, follow the first. A notification should arrive within a few seconds.
   - If nothing arrives: `journalctl -u cityrova-worker` on the server, then `storage/logs/`.

## 4. Google sign-in

Optional. Without it, people sign up with email.

If the iOS app ships with Google sign-in, Apple requires Sign in with Apple as well ([IOS_RELEASE.md](IOS_RELEASE.md)). Android has no such rule.

Use the same Google Cloud project as Firebase: a Firebase project is one. Open console.cloud.google.com and pick it at the top.

1. **Consent screen:** Google Auth Platform → Branding.
   - App name: CITYROVA.
   - Support email: the support address.
   - Authorized domain: `cityrova.gr`.
   - Home page: `https://cityrova.gr`.
   - Privacy policy: `https://cityrova.gr/privacy`.
   - Terms of service: `https://cityrova.gr/terms`.
2. **Audience:** External, then **Publish app**.
   - The app asks only for the basic sign-in details (email, name, profile picture), so Google needs no security review.
   - A logo on the consent screen does need Google's brand check: leave it out at first, or allow a few days.
3. **Web client** (the one the app and the server share): Clients → Create client → **Web application**, name "CITYROVA".
   - For the phone app it needs no redirect URIs or origins. For the web app (cityrova.gr/app), add under **Authorized redirect URIs**: `https://cityrova.gr/app/google/callback`.
   - Copy its **client id** (`…apps.googleusercontent.com`). It is not a secret. Its **client secret** is one, and only the web app needs it: it goes into the server's `.env` and nowhere else.
4. **Android clients** (Google checks the app's signature against them): Create client → **Android**.
   - The first: package `gr.cityrova.app` with the **SHA-1 of the app signing key** (Play Console, step 1.6).
   - A second, for builds you install yourself: the same package with the **upload key's SHA-1** (`release-check` prints it).
   - Nothing from these goes into a file: they only need to exist.
5. **The app build:** add the web client id to your own Gradle settings, `%USERPROFILE%\.gradle\gradle.properties` (not the repository's):
   ```
   cityrovaGoogleClientId=<web client id>
   ```
   Or pass `-PcityrovaGoogleClientId=…` to each build.
6. **Server `.env`:**
   ```
   GOOGLE_CLIENT_IDS=<web client id>
   GOOGLE_CLIENT_SECRET=<its client secret, for "Continue with Google" at cityrova.gr/app>
   ```
   Without the secret the web app shows no Google button, and email sign-in works as usual.
7. **Check:**
   - `npm run release-check` and `preflight` both show Google sign-in `set`, with the same id. Rebuild the app.
   - On a phone with the Play-installed app, "Continue with Google" should sign in, or open the short form for a new account.
   - "Developer console is not set up correctly" (error 10) means the SHA-1 of the key that signed this build has no Android client.

## 5. The web app (cityrova.gr/app)

The same files as the phone app (`cityrova-app/www`), served by the website. After any change to them, run in `cityrova-app/`:

```
npm run release:web
```

It checks the app, copies it to `cityrova-backend/public/assets/app/<version>/` and writes the version in `cityrova-backend/config/webapp.php`. Commit both; the site shows the new version once it is pushed. `node scripts/release-web.mjs --check` says whether the site has the app as it is now.

`/iphone-test` is a page for trying out a phone's GPS in the browser. Nothing links to it and it sends nothing.

## 6. After all of these

- `npm run release-check` ends with "Ready to build the release bundle".
- `preflight` ends with "Ready for production".
  - Its only `missing` lines are optional: Apple Universal Links until the iOS app ships, plus anything you chose not to switch on.
- Go through [PLAY_RELEASE.md](PLAY_RELEASE.md) section 4 (Play Console: app content, Data safety, store listing), then the one-phone test sheet, [PHONE_TEST_SHEET.md](PHONE_TEST_SHEET.md).
- The Data safety answers already include the push token. If you leave push off, they still hold: the token is listed as collected only when push is on.

**What the reports cannot see:**
- whether the Android OAuth clients exist;
- whether Google's consent screen is published;
- whether a notification really reaches a phone.

Only a phone shows those.
