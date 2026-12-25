# CITYROVA Google Play release (Phase 7, updated in Phases 8, 9 and 10)

This is the checklist for the first Play release.

- **Already done in the code:** app identity `gr.cityrova.app`, version 0.9.0 (versionCode 9), release build with R8 and resource shrinking, HTTPS-only network config, App Links, Install Referrer, Play compliance pages.
- **Needs your accounts and keys:** the Play Console, the signing key, the production server and the listing. Steps marked **(you)** can't be done from the code.

## 1. Signing (you)

[OWNER_SWITCH_ON.md](OWNER_SWITCH_ON.md) has the full steps for the upload key, Play App Signing, Firebase and Google sign-in. `npm run release-check` (in `cityrova-app/`) shows what the build computer has and prints the fingerprints the server needs. In short:

1. Create an **upload key**, once, and keep it outside the repository:
   ```
   keytool -genkeypair -v -keystore cityrova-upload.jks -alias cityrova-upload -keyalg RSA -keysize 4096 -validity 10000
   ```
2. Copy `cityrova-app/android/keystore.properties.example` to `keystore.properties` and fill it in. It is git-ignored, as are `*.jks` and `*.keystore`.
3. In Play Console, enrol in **Play App Signing**. Google holds the app signing key; you upload with the upload key.

## 2. Production server (you)

[SERVER_GUIDE.md](SERVER_GUIDE.md) goes from an empty server to `preflight` passing, with the config files in `deploy/`. In short:

1. Point the domain's document root at `cityrova-backend/public/`, with HTTPS.
2. Fill `.env` from `.env.example`:
   - `APP_ENV=production`, `APP_DEBUG=false`
   - `APP_URL=https://cityrova.gr`, `APP_BASE_PATH=` (empty)
   - `SECURE_COOKIES=true`
   - a new `JWT_SECRET`
   - SMTP mail; FCM push if wanted
   - `DEV_ADMIN_*` left empty
3. `ANDROID_SHA256_FINGERPRINTS`:
   - the **app signing key** SHA-256, from Play Console → Setup → App signing;
   - plus the upload key, so internal-sharing builds also verify;
   - comma-separated, `AA:BB:…` form.
4. `APP_LINK_HOSTS`: only if the app should also answer `www.cityrova.gr`. Then build the app for that host too (step 3).
5. Run the migrations, the worker (`deploy/systemd/cityrova-worker.service`: all queues and the housekeeping), and:
   ```
   php bin/console.php preflight
   ```
   It must print "Ready for production".
6. Check that `https://cityrova.gr/.well-known/assetlinks.json` returns the statement over HTTPS, with no redirect.

## 3. Build the bundle

From `cityrova-app/`:
```
npm run sync
cd android
gradlew.bat bundleRelease
```
- The output is `android/app/build/outputs/bundle/release/app-release.aab`, signed with the upload key from `keystore.properties`.
- Defaults: API `https://cityrova.gr/api/v1`, App Link host `cityrova.gr`. Override with `-PcityrovaLinkHost=…` / `-PcityrovaApiBase=…`.
- Raise `versionCode` and `versionName` in `android/app/build.gradle` for every upload.
- **Google sign-in (optional, Phase 9).** Build with `-PcityrovaGoogleClientId=<OAuth web client id>`. Without it the app shows no Google button. The same web client id must be in the server's `GOOGLE_CLIENT_IDS`. In Google Cloud, also create an **Android** OAuth client for `gr.cityrova.app` with the SHA-1 of the Play app signing key (and of the upload key for internal tests). Not verified yet: no client id exists.

## 4. Play Console (you)

### App content

| Item | Answer for CITYROVA |
|---|---|
| Privacy policy URL | `https://cityrova.gr/privacy` |
| Account deletion URL | `https://cityrova.gr/account-deletion` (for people without the app). In the app: Profile → Safety Center → "Διαγραφή λογαριασμού", confirmed with the password; signing in again before the date offers to cancel |
| Target audience | 18+ only (sign-up requires age 18+; spec §1) |
| Ads | No ads |
| Content rating | Questionnaire: social / user-generated content (posts, comments, chat, photos), users can interact and meet, location is shared by choice. No violence, gambling or purchases |
| News app / COVID / government | No |
| Foreground service declaration | Type **location**. The use case is recording a walk the user started, shown by an ongoing notification. Play asks for a short video: start a walk, show the notification, stop it |
| Background location | **Not requested.** The app has no `ACCESS_BACKGROUND_LOCATION`; recording runs only in the foreground service the user starts |

### Data safety

The form in Play Console was brought in line with this table on 2026-12-24. App 0.22.0 needs no new answer in the form: mentions, votes, replies and hearts on comments are the "Messages, posts, comments" and "App interactions" already declared, and a place on a post is a sight's name, not a position of the phone.

| Data | Collected | Shared | Purpose | Optional | Notes |
|---|---|---|---|---|---|
| Precise location | Yes | No | App functionality (walk recording, routes, live location sharing, "Show where I am"); fraud prevention (telling a walk from a ride, checking that a chest was really reached). Add "Advertising or marketing" before the first paying shop | Yes (only when you record a walk or choose to show friends where you are) | Raw points stay private; public routes hide the first/last 200 m and privacy zones; city heatmap is aggregated, delayed 24 h, k ≥ 5, opt-out. Live location sharing (0.8) is off by default, per walk, to chosen Walking Buddies only: their latest point rounded to ~11 m, nothing inside privacy zones, ends with the walk. "Show where I am" (0.9.3) is off by default, to chosen Walking Buddies for a set time or to a walk invite's people until they meet; only the latest position is kept, while sharing, and deleted when it stops |
| Email address | Yes | No | Account management, communications | No | |
| Name (display name), username | Yes | No | App functionality | Display name optional | |
| Date of birth | Yes | No | Age check (18+) | No | Never shown |
| Photos | Yes | No | App functionality (posts, moments, avatars) | Yes | Re-encoded, EXIF/GPS removed |
| Messages, posts, comments | Yes | No | App functionality | Yes | Direct messages (0.8): only the two people see them; each person chooses who may write (buddies, people they follow, nobody); a reported message is seen by moderators. Comments (0.9): seen by whoever may see the post; the comment's author and the post's author can delete them, anyone else can report them; (Phase 10) the author can edit them, and they then show "edited". Ping messages (0.9): Walking Buddies only; (Phase 10) the sender can delete their own. A report keeps a copy of the reported text for moderators, erased with the reported person's account. (0.22) A post can go to "My city": followers and people who declare the same city. Public posts of public profiles have a web page (`/p/{id}`) with counts, not names |
| App interactions (follows, reactions, cheers, challenges, points, achievements, votes, mentions) | Yes | No | App functionality | Yes | Challenge leaderboards show name and progress only, to participants, and each person can hide from them. Points are shown only to their owner; achievements show on the profile only when the person turns that on. (0.22) Whoever sees a post sees who reacted; nobody sees who voted for what; a group walk's recap names only people who said yes |
| Other info (city, walking pace and times) | Yes | No | App functionality, on top of the age check of the date of birth row | Yes | The form has one "Other info" answer for this and the date of birth, so it says "required" |
| Other actions (reactions, chests, missions, coupons used) | Yes | No | App functionality | Yes | A shop never sees who used a coupon |
| In-app search history (people and club searches) | Yes | No | App functionality | Yes | The app does not store searches. The words are in the web address, so the hosting's access logs can keep them; that is why the form says "not processed ephemerally" |
| Fitness info (steps of each walk) | Yes | No | App functionality; fraud prevention (telling a walk from a ride) | Yes (asked for as "Physical activity") | The total per walk only, as the phone counted it. Health apps declaration: "Activity and fitness" |
| Device or other IDs (push token) | Yes | No | App functionality (messages and invitations arrive as notifications), developer communications | Yes | Only when push is enabled. Removed on sign-out on that phone, sign-out everywhere, a password change or reset, and account deletion. Pushes (0.9) carry names and walk titles, never locations or message text, and are private on the lock screen |

- Encrypted in transit: **yes** (HTTPS only in release).
- Users can request deletion: **yes**, in the app (Profile → Safety Center, since 0.9) and on the web.
- Data is not sold.
- Sharing with other users that the person starts (a message, a live location share) is not "sharing" in Play's Data safety sense, which covers transfers to third parties.
- **Drawn routes (Stage C).** The points tapped on the planner map go from our server to openrouteservice (HeiGIT gGmbH) to follow the streets. They are points on a map, not the phone's location, and nothing else about the person is sent; openrouteservice acts as a service provider for the app, which Play does not count as "sharing". If Play's reviewers ask, answer: Location → "Approximate/Precise location" is unchanged, and the route points are user-generated content (the route). The privacy policy names openrouteservice.
- **User-generated content.** Play's UGC policy asks for in-app reporting of content and blocking of users. The app has both:
  - "Report" on other people's posts (in the "⋯" menu), comments, profiles, clubs, group walks, «Πάμε μια βόλτα;» pings, routes, Walking Buddies challenges and direct messages, with a reason and optional details;
  - "Block" on profiles, in the post menu and in a message thread, and Safety Center → Blocked people to undo it. "Mute" hides someone's posts and pings without telling them.
  - Moderators handle reports in `/admin/moderation`. The terms forbid harassment and hate speech.
- The map background loads from OpenFreeMap (the configured style), or from OpenStreetMap's tile server on the few phones without WebGL2. Either sees the device's IP, like any web request; nothing else is sent. The privacy policy names both.

### Store listing (Greek first, English second)

Everything for the listing is in `cityrova-app/fastlane/metadata/android/`, one folder per language (`el-GR` is the default, `en-US` the translation). Paste it into Play Console → Grow → Main store listing, or upload it with `fastlane supply`.

- **Texts:**
  - `title.txt`: «CITYROVA: Περπάτημα με παρέα» / "CITYROVA: Walk with Friends" (Play allows 30 characters);
  - `short_description.txt` (80);
  - `full_description.txt` (4000);
  - `changelogs/9.txt`: the "What's new" text for versionCode 9 (500).
  - Rewritten 2026-12-24 and sent to Play the same day, in both languages, with the new screenshots (levels are in since versionCode 37). Chests and coupons are in, so at least one real shop must be live when the listing goes public; curated routes are left out until some exist; tours are mentioned only "where a verified guide has made one".
  - The texts promise only what the app does now. They do not mention Google sign-in (it works only once it is switched on, `OWNER_SWITCH_ON.md`), and they say that background location is used only while recording a walk the user started.
- **Graphics** (`images/`):
  - `icon.png`: 512×512, 32-bit PNG;
  - `featureGraphic.png`: 1024×500, 24-bit PNG, with the tagline in each language;
  - `phoneScreenshots/1_…8_….png`: 1080×1920, drawn from `store-art/shot.html` with the app screens in `store-art/raw-screens/{el,en}/`. They show the feed with a "Πάμε βόλτα;" invitation, a group walk, the place cards, the city map, a walk with its private and shareable line, a club, achievements and points, and the Safety Center with a home zone.
- **AI-made photos:** the four files in `store-art/photos/` are AI-generated (their embedded C2PA certificate, signed by Google, says "trainedAlgorithmicMedia"). They are in screenshots 1–4 and in the feature graphic, so in Play's "AI asset declaration" those are labelled as AI-made, in both languages. Screenshots 5–8 use real Pexels photos and the icon is drawn, so they are not labelled. Do the same whenever these images are uploaded again.
- **Uploading images in Play Console:** an upload goes straight into the language that is open, and a new upload cancels one still in progress. Send one file at a time, in order.
- **Category:** Health & Fitness. **Contact email:** `SUPPORT_EMAIL`. **Website:** `https://cityrova.gr`.
- **Checks and redraws:**
  - `npm run check` runs `scripts/store-check.mjs`. It checks text lengths, the size and alpha of each image, 2–8 screenshots per language with sides 320–3840 px and at most 2:1, the changelog for the current versionCode, and that no text carries a `[DEV]` marker.
  - `npm run store-art` redraws the icon, the feature graphics and the eight screenshots per language from `cityrova-app/store-art/*.html` with a headless Edge or Chrome, and drops the alpha channel from emulator screenshots.
- **How the screenshots were taken (to take them again):**
  - Last taken 2026-12-24, with `wm size 1080x1920` and `wm density 370`. Save the plain screens in `store-art/raw-screens/{el,en}/`, then run `npm run store-art`. For a form with a date, also set the app's language (`cmd locale set-app-locales gr.cityrova.app --locales el-GR` or `en-GB`) and restart the app, or the date shows in the American format.
  - The website uses the same screens at 540×960 WebP, in `cityrova-backend/public/assets/img/screens/{el,en}/`. Check the picture descriptions in the page templates when a screen changes.
  - Use a debug build on the emulator, set to `wm size 1080x1920`.
  - Turn on system UI demo mode, with a clean status bar and the clock set to the emulator's time. The time zone is an evening one, with a 24-hour clock.
  - The data is a `[DEV]` set on the local development server: realistic names and texts on screen, while every account has an `e2e-…@cityrova.test` email and the bio `[DEV] store screenshot account`. The set is removed after the shots, with `cleanup_test_users`.
  - Never take screenshots against production, and never with real people's data.

### Release tracks

1. **Internal testing:** upload the `.aab` and add testers. Then:
   - Install from Play.
   - Check that `adb shell pm get-app-links gr.cityrova.app` shows `cityrova.gr: verified`.
   - Open a `/r/…` link from Chrome.
   - Tap a page's "Get it on Google Play" button on a phone without the app, install, sign in, and confirm the shared item opens (Install Referrer).
2. **Closed testing:** new personal developer accounts need at least 12 testers for 14 days before production access.
3. Run `PHONE_TEST_SHEET.md` on one phone from the internal-testing install. Then run its section C (the recorder) on a phone from each group in `GPS_DEVICE_MATRIX.md`, and fill in that file's Results table.
4. **Production:** staged rollout (e.g. 10 % → 50 % → 100 %).

## 5. What has been verified here

- Debug and release builds compile. The release build is minified with R8 (1.6 MB APK, unsigned, version 0.9.0; Phase 10 replaced the placeholder PNG icons with vectors).
- A local test copy signed with the debug key:
  - boots with the plugins intact;
  - talks to `https://cityrova.gr/api/v1`;
  - hides the API server setting.
- On the emulator, debug build:
  - App Links fired by intent open routes, walks, clubs, profiles and city pages;
  - a first launch with a referrer (debug intent extra) waits for sign-in, then opens the club.
- Not verified: Play-delivered Install Referrer (needs a Play install), App Link domain verification (needs the live domain and the Play signing key), any real device.

## 6. Version 0.8 (Phase 8)

- New in the app: direct messages, live location sharing for a walk, challenges, English.
- The location use is unchanged for the foreground-service declaration: still only during a walk the user started. Live location sharing reuses the points the recording already uploads.
- Verified on the emulator (debug build): messages, live location (sharing and following), challenges (list, join, create, leaderboard), the English and Greek interfaces.
- The iOS app has its own checklist: `IOS_RELEASE.md`.

## 7. Version 0.9 (Phase 9)

`versionCode 9`, `versionName "0.9.0"`. The app now covers the social side that only the website and the API had: sign-up, profiles, posts, people, group walks, clubs, pings, notifications, points and achievements.

- **Account in the app (step 1):** sign-up with the 18+ declaration and consents, a "check your email" screen with resend, "forgot password", and "sign out of all devices". Before this, accounts could only be created through the API.
  - Verified on the emulator (debug build, English and Greek): sign-up, username check, field errors, resend, sign-in refused until the email is verified, sign-in after the link, sign out of all devices (the server revoked the session), forgot password (email in the account's language), Back to sign-in, and the Terms link opening Chrome.
  - The release build still compiles and minifies with R8 after the Credential Manager libraries were added.
- **Profile and Safety Center (step 3):** editing the profile (photo, name, username, bio, city, public or private, age group), followers, following and follow requests, Mute, and a Safety Center with privacy zones on a map, muted and blocked people, safety tips, data export and in-app account deletion. Verified on the emulator in English and Greek.
  - **Data safety:** the profile photo was already listed (photos, user content). Account deletion is now also in the app, as Play prefers.
- **Posts (step 4):** reactions, comments with Report and Delete, Save and a Saved list, a post screen, new text and photo posts, editing and deleting your own posts, and the shared album of co-walk posts. Verified on the emulator in English and Greek.
  - **Data safety:** no new data types: posts, photos and comments are already listed as user content. Comments can be reported, as Play's user-generated content policy asks.
- **People (step 5):** every profile opens in the app (search, post authors, followers lists, conversations, walk companions), with its posts, Follow or Request to follow, Message, Mute, Report and Block. Verified on the emulator in English and Greek.
  - **Data safety:** no new data types. Search shows only what profiles already show, and a private profile shows its posts only to approved followers.
- **Discover (step 6):** group walks in the app (list, joining with the safety notice, the meeting point for people going, the walk chat, the album, thanking the organiser, and creating, editing and cancelling a walk, with requests and invitations), Walking Clubs (list, club feed, posting, members, admin tools), "People you may know" and curated routes. Verified on the emulator in English and Greek.
  - **Data safety:** no new data types. Walk chat and album photos are user content, already listed, with location and camera details removed. A meeting point is a public place the organiser picks; its coordinates go only to the people going. Suggestions use only follows and walks the viewer already takes part in.
- **Pings (step 7):** «Πάμε μια βόλτα;» invitations in the app: on the Feed for Walking Buddies only, answering "Μέσα!" or "Ίσως", the short chat, cancelling, reporting, and a setting for their notifications. Muting someone hides their pings. Verified on the emulator in English and Greek.
  - **Data safety:** no new data types. A ping holds a message and an optional area name the person types, never coordinates, and only Walking Buddies see it. Ping messages are user content, already listed, and can be reported.
- **Notifications (step 8):** a notifications screen with an unread count on the Feed, each opening what it is about, and push through Firebase Cloud Messaging. Push is built in only when `cityrova-app/android/app/google-services.json` is present (kept out of git), with `PUSH_DRIVER=fcm`, `FCM_PROJECT_ID` and `FCM_CREDENTIALS` on the server. Android 13 asks for permission from the notifications screen. The list was verified on the emulator in English and Greek; delivery to a phone was not.
  - **Data safety:** the push token is already listed (device or other IDs, only when push is enabled). It is removed when the person signs out on that phone, signs out everywhere, changes or resets their password, or deletes the account. Pushes carry names and walk titles, never locations, and the channel is private on the lock screen.
- **Points and achievements (step 9):** points for walks, walks with buddies, group walks and completed challenges, with daily caps, and 11 achievements that can be shared as posts. Verified on the emulator in English and Greek.
  - **Data safety:** no new data types. The points history and the achievements unlocked are app interactions, already listed; the table's row now names them. They are stored with the account and never shared. Points are shown only to their owner. Achievements show on the profile only when the person turns that on (off by default). Both are in the data export and erased with the account.
- **Google sign-in:** written (Credential Manager and `POST /auth/google`, with a completion form for new accounts), but hidden and **never run**: it needs the client ids above.
- **Data safety:** no new data. The sign-up asks for what the table above already lists (email, name, date of birth, optional city).
- **Close of the phase (step 10):** a brand-new account went through the whole app on the emulator, with no website step except opening the confirmation email's link: sign-up, a Home privacy zone, search and follow, a post, a reaction and a comment, joining a group walk and a club, creating a club walk, approving a follow request, a ping, the notifications for all of these, and two recorded walks. The first was fed at 29 km/h and was marked "Suspicious speed" with no points; the second, at walking pace, earned points and "First walk", and its line was cut at the Home zone.
  - The Data safety table above now spells out comments, ping messages and the push token. No new data types since 0.8.

## 8. Phase 10 (launch preparation)

The first upload is still **`versionCode 9`, `versionName "0.9.0"`**: nothing has gone to Play yet, and the store listing's "What's new" is `changelogs/9.txt`. When the version goes up, add `changelogs/<versionCode>.txt` in both languages, or `npm run check` fails.

**What changed for Play**
- **The store listing is ready:** texts, icon, feature graphic and screenshots in both languages (section 4, "Store listing").
- **The app's own icon:**
  - an adaptive launcher icon with a monochrome layer for themed icons;
  - the splash screen;
  - the status-bar icon for notifications.
  Before this, they were Capacitor's placeholders.
- **New in the app:**
  - people search that understands Greeklish and unaccented spellings;
  - editing your own comments and deleting your own ping messages;
  - tab bar icons;
  - a clear message when a notification's subject is gone;
  - the deletion date stated before an account is deleted;
  - map tiles without seams.
- **Data safety:** no new data types.
  - Edited comments and deleted ping messages are written into the table above.
  - Notifications are deleted 90 days after they are read, or after 180 days if never read.
  - A report keeps a copy of the reported text for moderators, erased with the reported person's account.
  - The privacy policy states the notification retention.

**What is ready for the owner**
- `OWNER_SWITCH_ON.md`: the upload key, mail, Firebase and Google sign-in, step by step. `npm run release-check` on the build computer and `preflight` on the server report what is set, missing or wrong.
- `SERVER_GUIDE.md` and `deploy/`: from an empty Ubuntu server to `preflight` passing, with backups and a tested restore.
- `PHONE_TEST_SHEET.md`: the run on a real phone, from the internal-testing install, before closed testing.

**Verified here:** the release build compiles and minifies with R8 (1.6 MB, unsigned). No release keystore was used.

**Still the owner's:**
- the accounts and the upload;
- content rating, Data safety and the foreground-service video in Play Console;
- the phone run;
- the 12 testers for 14 days on closed testing;
