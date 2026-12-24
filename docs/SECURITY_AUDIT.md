# CITYROVA security audit (Phase 7, updated in Phases 8, 9 and 10)

Date: 2026-12-06, updated 2026-12-08. Scope: the `/api/v1` API, the `/admin` panel, public web pages, and the apps' handling of links and settings. Phase 8 added direct messages, live location sharing, challenges, English and the iOS app; their checks are marked (Phase 8). Phase 9 brought the social screens into the Android app and added people suggestions, points and achievements; its checks are marked (Phase 9). Phase 10 added editing your own comments and ping messages, a new people search, notification retention, the production server kit and the release reports; its checks are marked (Phase 10).

The audit is mostly automated, so it re-runs with the test suite: `tests/Http/AccessAuditTest.php` and `tests/Unit/ReleaseUnitTest.php`. A manual review covers what the tests cannot reach.

## 1. Automated access audit (`AccessAuditTest`)

The test reads every route from the router itself: 220 routes, 163 under `/api/v1` and 30 under `/admin`. Nothing is listed by hand, so a new route that isn't covered fails the build.

| Check | What it proves |
|---|---|
| **Route guards** | Every API route except a short public list (health, cities, map config, and the sign-up, sign-in, refresh and password-reset endpoints) carries `ApiAuth`. Every `/admin` route except login/logout carries `AdminAuth` with a permission. Every route with an `{id}`, `{slug}`, `{username}` or `{token}` is either in the cross-user matrix or in an allowlist with a written reason (21 entries). |
| **Cross-user matrix** (92 calls) | User A owns one of everything: walk, route, moment, privacy zone, posts, comment, private club with a pending request, ping, private walk event with chat, media, draft team route; (Phase 8) a conversation with X and its message, a live walk shared with X, a buddies challenge X is invited to; (Phase 9) points and an unlocked achievement from A's walk. A stranger (B) and a user A has blocked (C) then try every read and write on A's objects, including sharing A's achievement as a post. Every call must answer 403 or 404. An md5 fingerprint of A's rows in 29 tables (Phase 9 added the points ledger, achievements and privacy settings) must be unchanged afterwards. Positive checks confirm the owner's calls still work, and (Phase 9) that `/points` is each person's own, that A's achievements stay off A's profile until A shows them, that no profile carries points, and that people suggestions never offer a person to someone they blocked (with a control: B, reaching A the same way, is offered A). |
| **Unauthenticated sweep** | Every protected API route answers 401 without a token. Each parameter placeholder is filled to match its route pattern. A forged `alg=none` token is refused. |
| **Admin RBAC** | A moderator account gets 200 on exactly the admin pages its role grants and 403 on the rest, computed from all `AdminAuth` permissions in each route's stack. |

### Findings and fixes

| # | Finding | Severity | Resolution |
|---|---|---|---|
| 1 | `GET /api/v1/clubs/{id}/posts` answered **200 with an empty list** to non-members of a private club. The post visibility filter hid the posts, so nothing leaked, but the endpoint relied on that filter alone. | Low (defence in depth) | `ClubService::requireContentAccess`: private club content is now **403 `clubs.members_only`** for anyone who isn't an active member. |
| 2 | `DELETE /api/v1/posts/{id}/save` answers 200 for any post id. | None | By design: it deletes only the caller's own bookmark, answers the same for any id (no existence oracle), and must keep working for a post that has since been hidden. Allowlisted with this reason. |

| 3 | (Phase 8) `DELETE /api/v1/live-locations/{id}` and `DELETE /api/v1/challenges/{id}/participation` answer the same for any id. | None | By design: each removes only the caller's own row (a share shown to them, their own participation). The test confirms a stranger's call leaves A's rows unchanged. Allowlisted with this reason. |
| 4 | (Phase 9) The app's post composer put a club's name into the page **without escaping** ("Posting to the club {name}"). Club names accept any text, so a club named with HTML would have run script in the app of any member who opened the composer. | High (stored XSS in the app's WebView) | The name is escaped like every other server value. A sweep of every `${…}` in the app's templates found no other server text inserted raw: the rest are ids, counts, fixed codes, or values passed through `esc()`. (Phase 10) `npm run check` now repeats this sweep on every build (`scripts/escape-check.mjs`), so the same mistake fails the check. |
| 5 | (Phase 9) Push payload ids were parsed with `Number()`, so a malformed value could become `NaN` or a fraction in an API path. Only the server sends pushes, and a bad id would only give a 404. | Low (hardening) | A push id now counts only as a whole positive number; anything else is ignored. |
| 6 | (Squads) `DELETE /api/v1/squads/{id}/membership` answers the same for any id. | None | By design: it removes only the caller's own squad row (leaving, or declining an invitation). Every other squad route is in the cross-user matrix: a stranger or a blocked person gets 404 and A's squad, its members and nudges stay unchanged. Allowlisted with this reason. |

No other call in the matrix succeeded across users.

## 2. Manual review

**SQL injection**
- All queries use PDO prepared statements.
- `ReleaseUnitTest` scans `src/` for every value spliced into SQL text and fails on any name not reviewed below. Each reviewed one is either:
  - a placeholder list built by `Database::in()`;
  - a fixed SQL fragment with named parameters (`$where`, `$vis`, `$box`, `$sets`, and (Phase 10) `$match` from `PeopleSearch::matchSql`, whose search words travel only as parameters);
  - a table name chosen by a `match` or a constant map.
- No request value reaches SQL text. Page sizes are cast to `int` through `Cursor::limit`.

**Authentication**
- Argon2id password hashes.
- JWT access tokens: HS256 only, 15 minutes; `alg=none` and other algorithms are refused.
- Refresh tokens rotate with reuse detection, which revokes the whole device family. Since 2026-12-24 a replaced token is still accepted while its replacement has never been used, because an app can close before it saves the new one; the replacement is then cancelled. A stolen token from just before the last renewal can therefore work until the owner's app renews next, and then both are signed out.
- Login is rate-limited per IP (30 in 10 min) and per email (8 in 15 min).
- The whole API is throttled per client (300 requests a minute).

**Web**
- CSRF tokens on every form.
- CSP without `unsafe-inline` for scripts. `frame-ancestors 'none'`. `no-store` on admin, account and API responses.
- (After launch) The vector map adds one host to the CSP: `connect-src` allows the map style's own host (`tiles.openfreemap.org` by default), for the style, tiles, fonts and icons. MapLibre's worker is a same-origin module file, so `script-src 'self'` covers it, with no `blob:`. Place names in the style are third-party data drawn on a canvas, never inserted as HTML; the map credits come from `.env` and are built as DOM nodes.
- HSTS and a `Secure`, `HttpOnly`, `SameSite=Lax` session cookie when `SECURE_COOKIES=true`.

**Media**
- Uploads are re-encoded with GD, which drops EXIF, GPS and XMP.
- They are served through HMAC-signed, expiring URLs.

**Location privacy**
- Public routes use the shareable polyline only: first and last 200 m removed, privacy zones cut.
- Walk meeting coordinates go only to people who are going.
- The city heatmap needs k ≥ 5 distinct walkers, waits 24 h, and exposes levels only.

**Deep links (`/api/v1/links/resolve`)**
- Signed-in only.
- Accepts paths or URLs on this site's hosts only.
- Anything private, removed or blocked is a plain 404, so a link reveals nothing.

**Share images (`/og/...png`)**
- Built only from what the public page already shows: no coordinates for walk meeting points, shareable line only.
- 404 once the page stops being public; the worker then deletes the file.

**Direct messages (Phase 8)**
- The recipient decides who may write (buddies by default, people they follow, or nobody). This is checked on every message, so it covers replies.
- A block either way hides the conversation from both people and stops all messages.
- Push names the sender and never carries the text.
- Opening new conversations is limited to 30 a day.
- A report sends moderators only the reported message.
- Routes can be reported (`target_type=route`) only when the reporter can open them: a public route or a featured one. A private route answers 404, as if it did not exist, so reports cannot probe for routes. Removing one takes down its `/r/` page and its place on the map.
- Messages are in the data export. Account deletion removes the person's conversations, with both sides' photos.

**Live location sharing (Phase 8)**
- Off by default; turned on per walk, for at most 10 chosen Walking Buddies.
- Viewers get only the walk's latest uploaded point, rounded to 4 decimals (~11 m). They never get the line walked.
- Inside one of the walker's privacy zones, viewers get no position. A point older than 3 minutes is shown as "waiting".
- A share ends when the walk ends or is cancelled, on a block either way, when they stop being buddies, or when housekeeping finds the walk quiet.
- Everyone else gets 404, as if no walk existed.

**Challenges (Phase 8)**
- A leaderboard shows name and progress only, never routes or places, and only to participants.
- Each person chooses whether to appear. The default is off for official challenges, which strangers join.
- Blocked people never see each other on a board.
- Buddies challenges are visible only to invited people; club challenges only to active members.
- Official challenges are created in `/admin` under the `challenges.manage` permission, with CSRF protection and an audit-log entry.

**Phase 9: the social app**
- **Sign-up in the app:** the same server checks as the API (18+ from the date of birth, consents recorded, email verification before sign-in). `/auth/username-available` is public by necessity and says only whether a username is taken (usernames are public anyway); it is limited to 60 checks a minute per IP.
- **New writes are rate-limited:** posts (30 an hour, shared with Achievement posts), reactions (300 an hour), comments (60 in 10 minutes), follows (100 an hour), on top of the API-wide limit.
- **Comments:** seen by whoever may see the post. The comment's author and the post's author can delete them; anyone else can report them.
- **People suggestions** use only what the viewer already sees: who follows them, group walks they went on, and people followed by people they follow. Never anyone blocked either way, muted, inactive, or already followed.
- **Points and achievements:** the points history is shown only to its owner, and no profile or public page carries points. Achievements show on a profile only when the person turns that on (off by default). Awards are written once per event (unique key) inside a lock on the person's row, with daily caps. Walks the server marks suspicious (faster than 3.5 m/s on average) earn nothing. Sharing an achievement looks it up only among the caller's own.
- **Notifications:** each item opens only what the viewer may already open. Pushes carry names and walk titles, never places, coordinates or message text, and the Android channel is private on the lock screen.
- **The app's HTML:** screens are built from template strings, and every server value goes through `esc()` (see finding 4). (Phase 10) `scripts/escape-check.mjs`, part of `npm run check`, fails when a `${…}` puts a server text field (a name, body, title, description, URL…) or `name()`/`cityName()` into a template outside `esc()`, `encodeURIComponent()` or `avatar()`. A field only tested (`a ? … : …`, a comparison) is not flagged. It checks itself first against samples it must catch, the Phase 9 club-name bug among them. It does not follow server text passed through `tr()` placeholders or helper functions; those still rely on review.

**Phase 10: people search**
- **What is searchable:** only the words of a person's display name and username, with their Latin and Greeklish spellings. Never the email, bio, city or anything else.
- **Who is found:** only active accounts, and never anyone who has blocked the searcher, or whom the searcher blocked (`PeopleSearchTest`). A private profile is found by name as before, and still shows only what a private profile shows.
- **Lifetime:** the words are rewritten on every name or username change, and deleted with the profile.
- **Limits:** a query has at most 4 words, and each word at most 32 spellings, so a long query cannot make an expensive search.

**Phase 10: your own words, editable**
- **Editing a comment** (`PATCH /comments/{id}`): only its author, and only while they can still see the post (a block from the post's author ends it). It has the same checks as a new comment (1–1,000 characters) and its own limit (60 edits in 10 minutes). Anyone else gets 404, as if the comment did not exist. An edit notifies no one; the comment shows "edited".
- **Deleting a ping chat message** (`DELETE /pings/{id}/messages/{messageId}`): only its sender, while the chat can still be read. The text is wiped, not hidden. Others learn of it through `deleted_ids` when their chat next refreshes, and get only the id.
- **Notifications are not kept forever** (Phase 10): housekeeping deletes them 90 days after they arrive once read, and after 180 days if never read. The privacy policy says so.
- **Report evidence:** a report now keeps a copy of the reported text as it was (up to 2,000 characters), so editing or deleting it afterwards cannot hide it from moderators. The moderation page shows that copy next to the current text when they differ. The copy is the reported person's own words, so account deletion clears it, like the reporter's details.

**English (Phase 8)**
- The language comes from `?lang=`, a cookie, or `Accept-Language`, and only `el` or `en` is accepted.
- `/admin` stays in Greek.

**Android app**
- `allowBackup=false`.
- Release builds allow HTTPS only (cleartext only in the debug network config, for `10.0.2.2` and `localhost`).
- The API server is fixed per build. The "API server" setting exists only in debug builds.
- `loggingBehavior: none`, so no request bodies reach logcat.
- App Links are verified through `/.well-known/assetlinks.json`, so other apps cannot claim the URLs.
- The debug-only `crv_referrer` intent extra is ignored in release builds (checked through `FLAG_DEBUGGABLE`).

**iOS app (Phase 8, not compiled yet: see `IOS_RELEASE.md`)**
- Location "When In Use" only. Background updates run only while a walk records, with the blue indicator shown.
- The walk database is excluded from backups and readable only after the first unlock.
- App Transport Security allows plain HTTP only for local networking (the simulator's debug server). Production is HTTPS.
- The sync uses an ephemeral URL session: no cookies or cache, the bearer token only.
- Universal Links are verified through `/.well-known/apple-app-site-association`. It lists the app only when `IOS_APP_IDS` holds well-formed `TEAMID.bundle` ids.

**Server (Phase 10, `deploy/` and `docs/SERVER_GUIDE.md`)**
- **Who may write what:** the code belongs to root. The site (PHP-FPM pool) and the worker run as `cityrova` and may write only to `storage/`; the worker's systemd unit makes everything else read-only. `.env` is `root:cityrova`, mode 640.
- **What the web server runs:** only `public/index.php`. Any other `.php` file and any dotfile under `public/` is refused (tried on Apache: `.env`, `.htaccess` and a stray `.php` file got 403).
- **The database** listens on the server only, and the app's login reaches its own database only.
- **Backups:**
  - root-only (folders 700, files 600);
  - they leave out `.env` and the Firebase key;
  - each counts only after its dump loads into a scratch database.
  The guide asks for the off-site copy to be encrypted, kept in the EU, and out of the web server's reach (pulled by another machine, or written to a bucket with versioning and a write-only key).

## 3. Production preflight

`php bin/console.php preflight` exits 1 unless all of the following hold:
- production env, debug off;
- HTTPS root URL;
- secure cookies/HSTS;
- a long JWT secret;
- well-formed App Link fingerprints;
- well-formed iOS app ids, if any are set (empty is a warning until the iOS app ships);
- SMTP mail with a host;
- (Phase 10) if push is on: a Firebase project id and a readable service-account key for that same project, whose private key loads. Only the key's state and project id are reported, never its contents;
- (Phase 10) well-formed Google client ids, if any are set;
- no development admin in `.env`;
- HTTPS map tiles, and an HTTPS vector map style unless it is switched off;
- writable storage;
- GD with FreeType, and the share-image fonts present.

Missing FCM push or Google sign-in is a warning. Run it on the server before every release. (Phase 10) `npm run release-check` does the same for the build computer: the upload key opens with its password (passed to `keytool` through the environment, never the command line or the output), and `google-services.json` is for `gr.cityrova.app`.

## 4. Not covered / follow-ups

- No external penetration test, and no dependency CVE feed for PHP. The backend has no Composer runtime dependencies.
- `npm audit` flags packages inside `@capacitor/cli`, which is a build-time tool and not shipped in the APK.
- Rate limits were tested for the documented endpoints only. A WAF or reverse-proxy limit is still advisable in production.
- Real-device checks: `PHONE_TEST_SHEET.md` (lock-screen privacy of pushes, privacy zones, links), with the recorder cases in `GPS_DEVICE_MATRIX.md`.
- (Phase 8) The iOS app has never been compiled or run; its review here is of the source only.
- (Phase 9, partly closed in Phase 10) Finding 4 was caught by a manual sweep; `scripts/escape-check.mjs` now repeats it on every `npm run check`. It does not follow server text through `tr()` placeholders or helper functions, so those still rely on review. Moving screens to a template helper that escapes by default would close the rest.
- (Phase 10) The nginx, PHP-FPM and systemd files and the server guide's commands have not run on Ubuntu yet; the first install is their test.
- (Phase 9) Google sign-in is written but has never run (no OAuth client ids yet), and push delivery to a real phone has not been verified (no Firebase project yet). Review both again once they run: rows B1–B5 and E1–E8 of `PHONE_TEST_SHEET.md`.
- (Phase 10) **The lock screen and push text.** The Android channel is private, so a secure lock screen hides what a notification says. But when the person has chosen to show sensitive content on the lock screen, Android shows it anyway. The app's notifications screen says the lock screen does not show the content, which then overstates it. Row E3 of the phone sheet records what a phone does; the sentence should be softened if a phone shows the text.
- (Phase 10) **No change-password screen in the app.** `POST /profile/me/password` exists but has no screen; people change a password by resetting it, which signs out every session (and removes push tokens). Not a weakness, but a person who suspects their password is known has only the reset path.
