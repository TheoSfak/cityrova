# CITYROVA: Implementation Status

_Last updated: 2026-12-08 (Phase 10 done; the public home page was redesigned after it. The launch waits for the owner's accounts and a run on a real phone)_

## Environment

| | Spec target | Local (XAMPP) | Notes |
|---|---|---|---|
| PHP | 8.3+ | 8.2.12 | Code avoids 8.3-only features; runs on both. Upgrade XAMPP or use 8.3 in production. |
| MariaDB | 10.11 / 11.4 LTS | 10.4.32 | No 10.5+ features used (no `INSERT … RETURNING`, no `SKIP LOCKED`). |
| Composer | PSR-4 + minimal libs | not installed | Built-in PSR-4 autoloader in `src/bootstrap.php`; `composer.json` declares the same mapping. |
| Extensions | | pdo_mysql, gd, fileinfo, openssl, curl, exif, mbstring | `imagick`, `sodium`, `intl` are missing. GD is enough for the EXIF-stripping re-encode in Phase 2. |

Local URL: http://localhost/cityrova (deployed with `deploy-xampp.ps1`; database `cityrova`).

## Phase 0: Audit & Setup ✅

- Repository layout as in spec §5.1 (`cityrova-backend/`: `public/`, `src/Core|Modules|Api/V1|Web|Workers`, `migrations/`, `config/`, `storage/`).
- Front controller `public/index.php`, one kernel for the site, `/api/v1` and `/admin`.
- Core: Router, Request/Response, PDO wrapper (`ATTR_EMULATE_PREPARES=false`, UTC), Validator, JWT (HS256), DB rate limiter, CSRF, hardened sessions, logger with scrubbing of secrets and coordinates, i18n (`lang/el.php`, `lang/en.php`).
- `.env` config (outside `public/`), `.env.example`, `.gitignore`.
- Migration runner `bin/migrate.php` (`schema_migrations` table).
- Job queue (`jobs` table) and PHP CLI worker `bin/worker.php` with retry, backoff and failure tracking.
- XAMPP sub-folder support: the root `.htaccess` blocks `src/`, `config/`, `.env`, etc. (verified 403) and routes the rest to `public/`.

## Phase 1: Foundation & Auth ✅ (CR-001 partial: server side done; Android client is Phase 4)

Migrations `0001`–`0004`: `jobs`, `rate_limits`, `audit_logs`, `cities` (10 launch cities), `users`, `user_profiles`, `user_privacy_settings`, `user_roles`, `privacy_consents`, `refresh_tokens`, `user_tokens`, `account_deletion_requests`.

**API `/api/v1`**
- `POST /auth/register`: 18+ check, consent recording (terms, privacy, age), Argon2id. Answers 202 whether or not the email already exists (enumeration-safe).
- `POST /auth/login`: generic error for wrong email or password, requires a verified email, per-IP and per-email limits.
- `POST /auth/google`: RS256 verification against Google JWKS (cached), audience/issuer/expiry/`email_verified` checks, account linking by verified email, `REGISTRATION_INCOMPLETE` flow for new users.
- `POST /auth/refresh`: rotation with reuse detection (revokes the whole device family).
- `POST /auth/logout`, `POST /auth/logout-all` (`token_version` bump invalidates live access tokens at once).
- `POST /auth/forgot-password`, `POST /auth/reset-password`, `POST /auth/resend-verification`, `GET /auth/username-available`.
- `GET|PATCH /profile/me`, `PATCH /profile/me/privacy`, `POST /profile/me/password`.
- `POST|DELETE /account/deletion-request` (in-app deletion with grace period and cancel).
- `GET /health`, `GET /cities`.
- Error envelope `{success:false, error:{code,message,request_id,fields?}}`, strict CORS for Capacitor origins, `Cache-Control: no-store`.

**Public website (Pure PHP SSR)**
- `/`: landing page with Google Play CTA, desktop QR code (built-in QR encoder, verified with OpenCV), Android smart app banner.
- `/privacy`, `/terms`, `/safety`, `/account-deletion` (web deletion via an emailed confirmation link, works for Google-only accounts too).
- `/verify-email`, `/forgot-password`, `/reset-password`.
- `/.well-known/assetlinks.json` (generated from `.env`; empty until signing fingerprints are set).
- `/robots.txt` (disallow everything outside production).
- CSP (`self` only, no inline scripts), `X-Frame-Options`, `nosniff`, Referrer-Policy, Permissions-Policy.

**Admin `/admin`**
- Session login with CSRF, session-id regeneration, idle timeout and rate limiting.
- RBAC (`super_admin`, `admin`, `moderator`) re-checked on every request.
- Dashboard, user search/detail, suspend/reactivate (revokes sessions), force logout, role management (keeps the last super_admin), audit log, job queue with retry. Every action is audit-logged.

**Workers:** `mail.send` (log driver writes `.eml` to `storage/mail`; SMTP driver ready), `account.delete` (anonymises after the grace period).

**Tests (at the end of Phase 1):** 35 passed, 0 failed. Unit tests cover JWT, validator, router, logger scrubbing, migrations, QR, JWK→PEM and Google Sign-In. End-to-end HTTP tests against localhost cover register, verify, login, profile, refresh rotation and reuse, logout-all, reset, in-app and web deletion through the worker, admin RBAC and CSRF, security headers and CORS.

### Known gaps / follow-ups
- **Legal texts are drafts.** Privacy Policy and Terms need review by a lawyer, plus the real legal entity name and address (`LEGAL_ENTITY_NAME`, `LEGAL_ADDRESS` in `.env`).
- **Google Sign-In** needs a real `GOOGLE_CLIENT_IDS`. It is verified only with locally signed test tokens, not a live Google token.
- **Email** uses the `log` driver locally; configure SMTP for staging and production.
- **Open Graph images** are not generated yet (Phase 7, with `/r`, `/walks`, `/clubs` previews).
- **Typeface:** the site uses system fonts. Self-hosting an open-licence Greek-capable font (e.g. Commissioner, OFL) is suggested.
- ~~Data export~~ and ~~purgeContent()~~: done in Phase 2. `purgeContent()` covers walk events since Phase 3, GPS sessions and routes since Phase 4, and personal heatmap cells since Phase 6 (it also queues a city heatmap rebuild).

## Phase 2: Social Core ✅ (server side and public web pages; the Android app screens come with the app build)

Migration `0005_social_core`: `media_files`, `user_follows`, `user_blocks`, `user_mutes`, `walking_clubs`, `walking_club_members`, `posts`, `post_media`, `post_reactions`, `comments`, `saved_posts`, `walk_pings`, `walk_ping_responses`, `walk_ping_messages`, `user_reports`, `moderation_actions`, `notifications`, `notification_devices`, `data_exports`.

**Privacy model**
- **One visibility rule** (`PostVisibility`), a single SQL fragment used by single-post reads and every feed:

  | Post visibility | Who can see it |
  |---|---|
  | public | Anyone if the author's profile is public, otherwise followers only |
  | followers | Accepted followers |
  | buddies | Mutual accepted follows |
  | private | Owner only |
  | club | Active club; public club, or active members |

  Blocked users (either way), suspended authors, and content removed by moderation are hidden from everyone.
- **Photos:**
  - The real MIME type is checked with finfo: JPEG, PNG or WebP only, up to 10 MB and 40 MP.
  - Originals are stored outside `public/` and processed by the `media.process` job, which re-encodes them with GD. This drops all EXIF/GPS/XMP data, applies the EXIF orientation, and writes a 2048 px full image and a 480 px thumbnail.
  - Photos are served only through `/media/{id}/{full|thumb}` with HMAC-signed, expiring URLs. Signatures are bound to the id, the variant and the expiry.
- **Profiles** seen by other people never include email or date of birth. Age is shown only as a range (`25-34`) and only if the owner opted in.

**API `/api/v1` (all need a Bearer token)**
- **Media:** `POST /media` (multipart, 202 + `processing`), `GET /media/{id}` (owner polls until `ready`).
- **People:**
  - `GET /users/search?q=` (blocked users excluded), `GET /users/{id}`, `GET /users/by-username/{u}`
  - `GET /users/{id}/posts|followers|following`
  - `POST|DELETE /users/{id}/follow|block|mute` (a private profile turns a follow into a request)
  - `GET /me/follow-requests`, `POST /me/follow-requests/{id}/accept`, `DELETE /me/follow-requests/{id}`, `DELETE /me/followers/{id}`
  - `GET /me/buddies|blocked|muted|saved-posts`
- **Posts:**
  - `GET /feed` (own posts, people you follow and your clubs; muted users hidden), `GET /feed/public?city_id=`, both cursor-paginated (`meta.next_cursor`)
  - `POST /posts` (text and/or up to 10 own photos; club posts and announcements)
  - `GET|PATCH|DELETE /posts/{id}` (delete also erases the photo files)
  - `PUT|DELETE /posts/{id}/reaction` (like/kudos/fire/heart)
  - `GET|POST /posts/{id}/comments` (replies), `DELETE /comments/{id}` (author or post owner)
  - `POST|DELETE /posts/{id}/save`
- **Walking clubs:**
  - `GET|POST /clubs`, `GET|PATCH /clubs/{id}`, `GET /clubs/{id}/posts`
  - `POST /clubs/{id}/join` (public clubs: you join at once; private clubs: a request that notifies the admins), `DELETE /clubs/{id}/membership`
  - `GET /clubs/{id}/members?status=active|pending`
  - `POST …/members/{u}/approve`, `PATCH …/members/{u}` (role), `DELETE …/members/{u}?ban=1`
  - The last admin cannot leave while other members remain; the last member leaving archives the club.
- **«Πάμε μια βόλτα;» (walk pings):**
  - `GET|POST /pings`, `GET|DELETE /pings/{id}`, `PUT /pings/{id}/response` (in/maybe/none)
  - `GET|POST /pings/{id}/messages?after_id=` (mini chat)
  - Only Walking Buddies see a ping, and those who allow pings get a notification. A ping has an area label, never coordinates. One active ping per user; it lasts 30–240 min (120 by default).
  - Only the creator sees who responded. The chat is open to the creator and responders until the ping expires, and readable for 24 h after that.
  - Pings from people you muted stay out of your list and send you no notification (Phase 9 step 7). Cancelling a ping tells everyone who answered (`ping_cancelled`), and the chat says whether it is still open (`meta.chat_open`, `last_id`, `poll_after_ms`).
- **Reports and notifications:**
  - `POST /reports`: users, posts, comments, clubs, pings and ping messages. One open report per reporter and target. A post or comment reported by 3 different people is flagged automatically.
  - `GET /notifications`, `GET /notifications/unread-count`, `POST /notifications/read`
  - `POST|DELETE /devices/push-token` (tokens are stored; FCM sending is Phase 3)
- **Data export:** `POST /account/export-request` (one per day). The worker builds a JSON file of profile, consents, posts with photo links, comments, reactions, graph, clubs, pings, reports and notifications. A download link `/account/export/{token}`, valid for 7 days, is emailed to the user. Expired files are removed automatically.

**Public website**
- `/@{username}` (public profiles only; private ones get a 404) and `/clubs/{slug}`. Both are server-rendered and show only public posts, using the same visibility rule with an anonymous viewer.
- Both have Open Graph tags (`og:image` = avatar) and a Google Play CTA with an install referrer (`user:{id}` / `club:{id}`) for deferred deep linking. Verified on desktop and mobile widths.

**Admin `/admin/moderation`** (`moderation.manage`)
- The queue groups reports by target, most-reported first, with a content preview and the owner.
- Actions: dismiss, remove/restore content, suspend the owner (also signs them out; staff accounts are protected). Every action is written to `moderation_actions` and the audit log.

**Workers:** `media.process`, `account.export`. Housekeeping also expires pings, deletes ping chats older than 7 days, and removes expired exports. The default worker queues are now `mail,media,default`.

**Account deletion:** `purgeContent()` now erases:
- media files and rows
- posts (with their comments and reactions)
- the user's comments and reactions elsewhere (counters are recounted)
- saves, follows, blocks and mutes
- club memberships (admin passes to the next moderator or member, otherwise the club is archived)
- pings, notifications, push devices and exports

Reports the user filed are kept but no longer linked to them.

**Tests:** `php cityrova-backend/tests/run.php`: **56 passed, 0 failed**.
- **Unit (21):** adds the worker handler map and Greek transliteration.
- **Integration (13, services against the dev database):**
  - EXIF/GPS stripping: a crafted JPEG with an APP1 Exif block and a GPS marker comes out with no APP1 segment and no marker; orientation 6 is applied.
  - The visibility matrix across 5 kinds of viewer.
  - Feeds and cursors, posts, clubs, pings, reports and auto-flagging, notifications, export, account-deletion purge.
- **HTTP (22, against http://localhost/cityrova):**
  - Multipart upload, then the served copy's worker, then a signed URL serving a JPEG without EXIF. A tampered signature or a swapped variant gives 404.
  - Follows, feed pagination, reactions, comments, profiles, clubs, pings.
  - Public pages: OG tags, Play referrer, private profiles get a 404.
  - Report → admin queue → removal, with CSRF.
  - Export download and expiry.

  Tests clean up their own users, files and jobs.

### Known gaps / follow-ups (Phase 2)
- ~~**Push notifications**~~: FCM delivery added in Phase 3.
- **Production worker** needs Supervisor/cron for `bin/worker.php` (queues `mail,push,media,default`); until it runs, photos stay `processing`.
- **Profile post count** on public pages counts all of the user's non-club posts, including followers-only ones. It shows a total, not what the visitor can see.
- **Comments are newest-first** with a cursor; the app may reverse them for display.
- **OG images** use the signed avatar URL, which expires (6 h). Generated share images are planned for Phase 7.
- **Orphaned uploads:** an upload that is never attached to a post or profile stays as a `ready` media row. A cleanup job for unattached media older than N days is a small follow-up.

## Phase 3: Group Walks & MVP Event Chat ✅ (server side and public walk page; the app screens come with the app build)

Migration `0006_group_walks`: `walk_events`, `walk_event_participants`, `walk_event_messages`, `walk_event_album`, an FK from `posts.walk_event_id`, and `notifications.pushed_at`.

**Group walks**
- **Visibility** (`EventVisibility`, one SQL fragment like the post rule):

  | Walk visibility | Who can see it |
  |---|---|
  | public | Everyone, including the public web page |
  | buddies | Walking Buddies of the organizer |
  | private | Invited people only (no feed post, no web page) |
  | club | Active members of an active club |

  The organizer and anyone going, waiting or invited always see it. Blocks (either way), suspended organizers and walks removed by moderation hide it from everyone.
- **Creating a walk:**
  - `public_place_confirmed` must be true: the meeting point is a public place, never a home.
  - The start must include a time zone, at least 15 minutes and at most 90 days ahead. Duration is 15–600 min, distance 100 m–100 km, capacity 2–200 (the organizer counts).
  - A club walk needs active membership. The slug is readable and unguessable (`anatoli-ston-koule-677662`).
  - Public, buddies and club walks also create a **Walk Invitation post** in the feed (`share_to_feed`, on by default). The post card carries a `walk_event` summary.
- **Meeting coordinates** go only to people who are going. Everyone else sees the place name.
- **Safety notice:** anyone who is not a Walking Buddy of the organizer gets `safety_notice` and must send `safety_ack=true` to join. The acknowledgement is stored.
- **Joining:**
  - Open walks: going at once.
  - Approval walks: a request (202) that notifies the organizer. An invitation counts as approval.
  - Capacity is checked under a row lock (409 `EVENT_FULL`).
  - Declined or removed people cannot rejoin. The organizer cannot leave; they cancel instead.
- **Invitations:** only people connected to the organizer (a follow either way, not blocked), up to 50 per call.
- **Changes:** only before the walk starts.
  - A new time or meeting point notifies everyone going and resets the reminder.
  - Capacity cannot go below the people already going.
  - Switching approval off admits waiting requests in order while there is room.
- **Cancel:** notifies everyone going, waiting or invited, and makes the chat read-only at once.
- **Worker housekeeping:** reminds everyone going one hour before (once), marks the walk completed after it ends, and asks participants for album photos.
- **«Thank the Organizer»:** once per participant, after the walk. The organizer's `thanks_received` count shows on walk details as a trust signal.

**MVP Event Chat**
- Everyone going (organizer included) is in the chat automatically.
- **Smart polling:**
  - The app calls `GET …/messages?after_id=` every `meta.poll_after_ms` (5000 ms, inside the spec's 4–6 s), only while the chat screen is open.
  - It stops when `meta.chat_open` is false. `before_id` pages back through history.
  - Each poll records `last_polled_at` and the read position, which drives `chat.unread_count`.
- **Messages:** text up to 1000 characters and/or one own photo, 30 per minute. The sender or the organizer can delete; the text and photo are erased and a tombstone stays.
- **Closes automatically (read-only) 48 h after the walk ends.**
- **Push (FCM):**
  - The `event.chat_push` job goes only to members who have not polled in the last 15 s, i.e. are not looking at the chat.
  - Bursts are coalesced: a job sends only if its message is still the newest 5 s later.
  - The text names the sender and the walk, never the message or a place. A collapse key replaces the previous tray entry.

**After-Party Album:** people going add their own photos (uploaded with `purpose=event`, EXIF already stripped). Rules:
- Uploads are open from the start of the walk until 14 days after it ends.
- Up to 10 photos per call and 30 per person.
- The uploader or the organizer can delete a photo; the file goes too.
- A photo can be attached only once, anywhere: post, album or chat.

**Push notifications (FCM HTTP v1)**
- `PushService` uses an OAuth token from a service-account RS256 assertion, cached until shortly before it expires.
- Messages are sent with Android priority HIGH, channel `social`, and a collapse key/tag per walk or ping.
- Tokens FCM reports as unregistered are removed.
- **Drivers** (`PUSH_DRIVER`): `fcm`, `log` (development: `storage/push/push.log` with masked tokens), `none`. Set `FCM_PROJECT_ID` and `FCM_CREDENTIALS` for `fcm`.
- **What gets pushed:** follows, comments and replies, club requests, pings (new, answered, cancelled) and every walk event. Each push carries the notification's id, its type, the ids it is about and, when there is one, the person's id (`actor_id`), so a tap opens the right screen (Phase 9 step 8).
- **Signing out stops pushes** (Phase 9 step 8): `POST /auth/logout` takes the phone's `push_token` and removes it; signing out everywhere (and anything else that revokes all sessions: password change or reset, suspension, account deletion) removes every push token of the account. Reactions stay in-app only. Each stored notification is pushed once (`pushed_at`), and not at all if it was already read.
- **Lock-screen text:** the actor's name and the walk title only. No coordinates, meeting points or message text.

**API `/api/v1`**
- `GET|POST /walk-events`
  - `GET` takes `scope=upcoming` (default; `city_id`, `club_id`), `mine` or `past`, with a cursor.
- `GET|PATCH /walk-events/{id}`, `POST /walk-events/{id}/cancel`
- **Joining and the roster:**
  - `POST /walk-events/{id}/join-requests` (join, or request: 202), `GET /walk-events/{id}/join-requests` (organizer)
  - `POST /walk-events/{id}/join-requests/{userId}` with `decision=approve|decline`
  - `DELETE /walk-events/{id}/participation`
  - `GET /walk-events/{id}/participants?status=going|pending|invited` (organizer, or people going), `DELETE /walk-events/{id}/participants/{userId}`
  - `POST /walk-events/{id}/invites` with `user_ids`, `POST /walk-events/{id}/thanks`
- **Chat:** `GET|POST /walk-events/{id}/messages`, `DELETE /walk-events/{id}/messages/{messageId}`
- **Album:** `GET|POST /walk-events/{id}/album`, `DELETE /walk-events/{id}/album/{photoId}`
- **Reports:** `POST /reports` also takes `event` and `event_message`. A chat message can be reported only by people in that chat.

**Public website:** `/walks/{slug}`, public walks only (others get a 404).
- Shows a date stamp, the meeting point → time → duration as a route line, the description, and spots taken.
- The place name is shown, never coordinates. Open Graph tags are included.
- A Play CTA with the `walk:{id}` install referrer, hidden for cancelled walks.
- Walk Invitation posts on `/@user` and `/clubs/…` link to it.
- Verified on desktop and mobile widths.

**Admin:** the moderation queue handles walks (remove/restore; restore returns them to scheduled, completed or cancelled as appropriate) and chat messages.

**Workers:**
- New jobs `push.notifications` and `event.chat_push` run on the new `push` queue. Default worker queues are now `mail,push,media,default`.
- Housekeeping also runs walk reminders and completion.

**GDPR:**
- **Export** adds organized walks (with the meeting point), participations, the user's chat messages with photo links, and album photos.
- **Account deletion:**
  - Walks the user organized are cancelled (participants are told) and deleted with their chat and album.
  - Their participations and messages go, and counts are recounted.

**Tests:** `php cityrova-backend/tests/run.php`: **77 passed, 0 failed**.
- **Unit (24):** adds the event visibility fragment's placeholder/parameter match, the FCM message shape, and Greek walk dates in Athens time.
- **Integration (26):** adds 13 Phase 3 tests:
  - Creation rules and the walk invitation post, and the visibility matrix with blocks and coordinates.
  - Safety ack, join, approval, invitations, capacity and leaving. Updates, the approval switch and cancellation.
  - List order and cursor, `mine` and `past`.
  - Chat: polling meta, unread, history, deletes, read-only after 48 h.
  - Chat push: only people off the chat screen, bursts coalesced, no message text.
  - Notification push once.
  - **FCM v1 through a fake transport:** a real RS256 assertion verified with the public key, bearer token, cached OAuth, and dead-token removal.
  - Album window and ownership, reminder/completion/thanks, reports and moderation, export and account deletion.
- **HTTP (27):** adds 5 Phase 3 tests:
  - Walk API with the 422 safety ack and the 202 request, and chat polling meta with the served worker draining the push queue.
  - Multipart album upload → worker → attach → delete.
  - `/walks/{slug}` without coordinates, with the Play referrer; private walks get a 404.
  - Admin moderation view of a reported walk.

  Tests clean up their users, files, push jobs and push-log lines.

### Known gaps / follow-ups (Phase 3)
- **FCM is verified only against a fake transport.** A real Firebase project, service-account JSON and a device are needed for an end-to-end push (`PUSH_DRIVER=fcm`).
- **Chat deletions while polling:** `after_id` polling returns new messages only. A message deleted after a client fetched it stays visible there until the chat is reopened (history reload shows the tombstone).
- **Club walks** have `web_url` set, but only public walks have a web page; club and buddies links open only in the app.
- **Route linking** (`walk_events.route_id`) is stored but unused until routes exist (Phase 4/6).
- **Production worker** must run the `push` queue too (`bin/worker.php` defaults include it).

## Phase 4: GPS Engine (CR-008, CR-009) ✅ server tested; Android debug build verified end to end on the emulator (not yet on a real phone)

Migration `0007_gps_engine`: `walking_sessions`, `walking_session_segments`, `walking_points` (monthly partitions, no FK), `walking_routes` (private + shareable Encoded Polylines, bbox), `user_privacy_zones`, and an FK from `posts.route_id`.

**API `/api/v1` (owner only)**
- `GET|POST /walk-sessions`: start is idempotent by `client_session_id`, and only one walk can be active at a time (409 `SESSION_ACTIVE`).
- `GET|DELETE /walk-sessions/{id}`
- `POST /walk-sessions/{id}/points:batch`:
  - Up to 500 points per batch, idempotent through `client_point_id`.
  - Every point is accounted for in the answer as stored, duplicate or rejected (`out_of_range`).
- `POST /walk-sessions/{id}/pause|resume`: takes an optional `at`, so a pause made offline arrives with its real time.
- `POST /walk-sessions/{id}/finish`: answers 409 `POINTS_MISSING` (with the server's count) or 202 `processing`, and queues the `walk.process` job on the new `gps` queue.
- `POST /walk-sessions/{id}/cancel`: discards the walk's points.
- `GET|PATCH /routes/{id}`: title and description.
- `GET|POST /safety/privacy-zones`, `DELETE /safety/privacy-zones/{id}`: up to 5 zones, radius 100–1000 m.

**Worker (`WalkProcessor`)**
- **Filtering:**
  - Points with accuracy above 50 m, jumps above 8 m/s, duplicate times, jitter under 3 m, and points outside the walk's time are dropped.
  - When 3 later points agree with each other, a bad anchor is outvoted.
- **Stats:**
  - Distance and active time are counted within segments only, never across a pause.
  - Pace is derived from them.
  - Validation results: `too_short` (no route is created), `suspicious` (the route stays private) or `valid`.
- **Polylines:**
  - A private polyline with one piece per segment.
  - A shareable polyline with the first and last 200 m removed (along the path and as a circle), every privacy zone removed, and any straight line that would cross a zone cut.
  - Both are simplified with Douglas–Peucker at 3 m. The bbox comes from the shareable path only.
- **Other outputs:**
  - The city is the nearest within 30 km, otherwise the profile city.
  - The route gets an unguessable 16-character slug and takes its visibility from the user's default.
- **Changing privacy zones:** queues `walk.remask`, which rebuilds every shareable route. The owner's title stays.
- **Housekeeping:**
  - A walk with no activity for 24 h is finished as `interrupted` at its last point.
  - Walks stuck in processing for more than 6 h are marked `failed`.
  - Monthly partitions are kept 2 months ahead by splitting `p_future`.

**GDPR:**
- Export includes walks with raw points (while they are kept), routes and zones.
- Raw points are deleted 90 days after the walk (`WalkSessionService::purgeOldPoints()`, in the worker's housekeeping; `walking_sessions.points_purged_at` marks it). Code that works a walk out again must not run on such a walk: `WalkProcessor::remaskUser()` masks it from `polyline_private` instead.
- Account deletion erases points, sessions, routes and zones.

**Tests:** `php cityrova-backend/tests/run.php`: **94 passed, 0 failed**. The run was repeated twice and the DB was clean afterwards.
- Unit adds 8: haversine, Google polyline reference vector, Douglas–Peucker, filtering, re-anchoring, masking, zone crossing, bbox.
- Integration adds 7.
- HTTP adds 2, including the served worker processing the `gps` queue and a check that the public profile HTML contains no coordinates.

**Android app (`cityrova-app/`)**
- **Stack:**
  - Capacitor 9.1 with AGP 9.4 (built-in Kotlin), Gradle 9.8, compileSdk/targetSdk 37, minSdk 26, and `play-services-location` 21.3.
  - Built with the Android Studio JBR 21: `npm run build:debug`.
  - The web layer is plain ES modules with no bundler, so `npm run sync` copies the UMD `@capacitor/core` build to `www/vendor/capacitor.js`.
- **Native (`gr.cityrova.app.walk`):**
  - **`WalkStore.kt`:**
    - SQLite buffer (`session`, `point`, `op`, `kv`). The access token is kept here, `allowBackup=false`.
    - Live estimate with the same rules as the server: accuracy ≤30 m, speed ≤8 m/s, step ≥3 m. It re-anchors after 3 straight "jumps", so a stale first fix cannot freeze it.
  - **`WalkTrackingService.kt`:**
    - Foreground service of type `location`, with an ongoing silent notification (Greek/English strings).
    - FusedLocationProvider sampling every 3 s while moving, and every 10 s when the last 6 fixes are within 8 m.
    - Restarts itself (`START_STICKY`) and recovers an active walk when the app relaunches.
  - **`WalkSync.kt`:**
    - Creates the server session, sends points in batches of 200 with `client_point_id = <client session>-<seq>`, then replays pause/resume/finish/cancel in order with their real times.
    - Finish carries `point_count`, and `POINTS_MISSING` triggers a full resend.
    - On 401 it emits `authRequired`. Only JS refreshes tokens, because refresh rotation has reuse detection.
  - **`WalkRecorderPlugin.kt`:** `configure`, `setToken`, `start`, `pause`, `resume`, `finish`, `cancel`, `status`, `syncNow`; events `walkUpdate` and `authRequired`.
- **Web UI (`www/`, Greek):**
  - Login.
  - Recorder: live distance, time, pace, points and sync state.
  - My walks.
  - Walk detail: canvas with the private path in grey and the shareable path in bougainvillea, title edit, delete.
  - Settings: API base URL.
- **Networking:**
  - CapacitorHttp is disabled. It hung without opening a connection, so the app uses WebView `fetch` on origin `http://localhost`, which the backend CORS already allows.
  - Cleartext is allowed only in the debug build and only for `10.0.2.2` and `localhost`.
  - Android 17 (API 37) needs `ACCESS_LOCAL_NETWORK` to reach a LAN or emulator host. It is declared in the **debug manifest only**, and after each fresh install it must be granted with `adb shell pm grant gr.cityrova.app android.permission.ACCESS_LOCAL_NETWORK`.
  - `loggingBehavior` is `none`. With `debug`, Capacitor printed request bodies, including the login password, to logcat.
- **Verified on the Pixel_8 emulator (API 37)** against XAMPP with `adb emu geo fix` feeds along Heraklion harbour:
  - Login, then a walk start. The foreground service ran with a location type and the notification showed.
  - Points kept syncing with the screen off.
  - Reinstalling mid-walk and relaunching recovered the same walk.
  - Pause and resume closed segment 1 and opened segment 2. Fixes fed while paused were not recorded.
  - Finish returned 202, then the `gps` worker ran. Result: `completed`/`valid`, 712 m in 505 s, 93 of 127 points accepted (32 jitter, 1 jump, 1 duplicate), 281 m shareable.
  - The app showed the result card, the walk in "Οι βόλτες μου" and the detail canvas with both ends masked and a gap at the pause. A title saved through PATCH.
  - Cancel stopped the service, and the server session became `cancelled` with its points deleted.
  - logcat contained no password, token or `Bearer` text. The test user was removed afterwards.
- **Fixed during the emulator run:**
  - The finish screen stayed on "processing" because it read the last finished id after native had already synced the finish. It now reads the id before calling `finish()`, and after 3 minutes it says the walk will appear in "Οι βόλτες μου".
  - The live distance stayed at 0 after a stale first fix. Fixed by the re-anchor rule above.
- **Not done / not verified:**
  - Not tested on a real phone: real GPS noise, battery, Doze and OEM background killers.
  - No release build: signing, R8, a production HTTPS API base and the Play listing are still to come.
  - No privacy-zone screen in the app yet; the API exists. Password reset happens on the website. (Corrected in Phase 9: there is no sign-up page on the website either. Privacy zones are in the app since Phase 9 step 3.)
  - Notification permission denial is untested.
  - `npm audit` flags `tar` inside `@capacitor/cli`, which is a dev-only tool.

## Phase 5: Co-Walking, Walk Moments, Live Cheers & Story Cards (CR-004, CR-005 cheers, CR-011) ✅ server tested; Android debug build verified end to end on the emulator (not yet on a real phone)

**Plan**
1. **Migration `0008_social_walks`:**
   - `walk_session_companions`, `walk_moments`, `walk_cheers`.
   - `post_media.added_by_user_id`, for the shared co-walk album.
   - `walking_sessions.live_distance_meters` / `live_updated_at`, for the cheers banner.
2. **Co-Walking:**
   - The owner tags 1–10 Walking Buddies during or up to 7 days after a walk. Suggestions come from buddies who went on a group walk that overlaps it.
   - A tagged buddy accepts or declines. The first acceptance creates **one** `co_walk` post (or turns the walk's route post into one), with the companions and a shared album that accepted companions can add photos to.
   - Blocking removes tags between the two people.
3. **Walk Moments:**
   - A photo (already EXIF-stripped by the media pipeline) and/or a caption, with a vibe tag. Up to 30 per walk.
   - The phone's position is stored rounded to 4 decimals. Others only ever see a pin snapped onto the **shareable** polyline, and only when the moment is within 40 m of it. Otherwise the photo shows with no pin.
4. **Live Cheers:**
   - The walker opts in at start or mid-walk. Buddies see `GET /live-walks`: name, live distance and time, with **no coordinates and no city**.
   - Buddies send `POST /walk-sessions/{id}/cheers` (rate-limited). The walker gets a discreet notification, pushed with a collapse key, and a cheer count in the app.
5. **Publishing routes and the public page:**
   - `POST /routes/{id}/publish|unpublish` sets the route's visibility and creates or updates the walk's feed post. Only valid routes can be published.
   - `/r/{slug}` is server-rendered: an SVG of the shareable path only, stats, moment photos and pins, Open Graph tags, and a Play CTA with the `route:{id}` referrer. Public routes of public profiles only.
6. **Story Card (app):** an HTML5 canvas at 1080×1920:
   - shareable path, distance, time, vibe tag, a moment photo and the `CITYROVA` watermark;
   - shared through `@capacitor/share` + `@capacitor/filesystem`, with the `/r/{slug}` link when the route is public;
   - photos load through CORS on `/media/…` for the app origins only.
7. **App screens:**
   - an "Αρχική" (Home) tab: live-walk banners with Cheer, pending tags, and the home feed with route/co-walk cards;
   - a cheers toggle and a moment button in the recorder;
   - companions, moments, publish and story card on the walk detail.
8. **GDPR:** export and deletion cover tags, moments and cheers.
9. **Tests:** unit, integration and HTTP for every rule above; an emulator run with a second account driven through the API.

**Done**
- **Server:**
  - Migration `0008_social_walks` (applied).
  - `CompanionService`, `MomentService`, `CheerService`, `WalkPostService`, `Geo::snap`, `RouteSvg`.
  - `SocialWalkController` with 16 routes, plus `/r/{slug}` (`PublicProfileController::route`, view `public/route.php`).
  - The worker syncs the walk's post after processing.
  - Notification types `cowalk_tag`, `cowalk_accepted` and `walk_cheer` (pushed, collapse key `walk-{session}`; at most one unread cheer notification per buddy and walk).
  - CORS on signed `/media/…` URLs for the configured app origins only.
  - Export and account deletion cover tags, moments and cheers.
  - The owner's route data carries `web_url` while the route is public.
- **Privacy rules enforced in code and tests:**
  - Live walks carry no coordinates and no city; the distance is rounded to 100 m.
  - Only buddies who are not blocked see a live walk or can cheer; anyone else gets 404.
  - Moment positions are rounded to 4 decimals and shown to the owner only. Others get a pin snapped onto the shareable line within 40 m, or none.
  - The feed, the public page and the Story Card use the shareable line only. The public page holds no coordinates and no polyline text.
- **Android app (0.5.0):**
  - A new **Αρχική** (Home) tab:
    - live-walk banners with four cheer types (polled at the server's `poll_after_ms`);
    - co-walk invitations with accept/decline;
    - the home feed, with route and co-walk cards that draw the shareable line and moment pins.
  - **Recorder:**
    - a "notify my Walking Buddies" switch, before the start or mid-walk (native `setLiveCheers` + `PATCH`);
    - a cheer toast with vibration (polled every 20 s);
    - a **Στιγμή** (Moment) sheet: photo, vibe, caption, and the last fix.
  - **Native:** `WalkSync` sends `live_distance_meters` with each batch, and `status()` returns `liveCheers` and `lastFix`.
  - **Walk detail:** cheers received, moments (add/delete), companions (picker of buddies with group-walk suggestions first; remove), publish/update/unpublish with visibility and text, and the **Story Card**.
  - **Story Card:** a 1080×1920 canvas, shared as a PNG through `@capacitor/filesystem` + `@capacitor/share`, with the public link when the route is public.
  - In development, signed media URLs on `localhost` are rewritten to the API host, because the emulator reaches the server at 10.0.2.2.

**Tested**
- `php tests/run.php`: **108 passed, 0 failed**.
  - Unit: `SocialWalksUnitTest` (3).
  - Integration: `SocialWalksTest` (8).
  - HTTP: `SocialWalksApiTest` (3) — live cheers, co-walking into the buddy's feed, a moment with a photo, publish, `/r/{slug}`, the `web_url` link, and CORS for the app origin only.
- **Emulator run (Pixel 8, Android 17 image), with a second account driven through the API:**
  - The buddy's live walk showed on Home as "2,30 km", with no place. A real tap on 🔥 stored the cheer.
  - The buddy tagged the app user. The invite card appeared; tapping accept put the shared co-walk post in the feed with the line drawn.
  - Recorded a walk with live cheers on:
    - the server received the phone's running distance;
    - the buddy saw it and cheered, and the app showed the toast within 20 s;
    - switching off mid-walk sent `PATCH`, the buddy's list went empty, and cheers got 409.
  - Added a moment with a JPEG mid-walk: uploaded, stored with a 4-decimal position, and processed by the media worker.
  - Finished; the walk was processed. In the walk detail:
    - tagged the buddy from the picker, and the buddy accepted;
    - published it as public (the `/r/{slug}` page returned 200 with one pin and no coordinates);
    - the Story Card drew the moment photo through CORS, the shareable line with the snapped pin, stats, vibe and companion, and opened Android's share sheet.

**Not done / known gaps**
- Not yet run on a real phone.
- On the emulator the photo was set through DevTools, so the native file chooser and camera were not exercised.
- No app screen yet for companions adding photos to the co-walk album (the API is done and tested).
- Feed cards in the app show reactions and comments as counts only; reacting and commenting stay on the web for now.
- The walker learns about cheers by polling while the app is open. Device push delivery (FCM) for `walk_cheer` / `cowalk_tag` is queued server-side but not yet wired in the app.

## Phase 6: Heatmaps & Curated Routes (CR-010) ✅ server tested; Android debug build verified on the emulator (not yet on a real phone)

**Plan**
1. **H3 in pure PHP:** a port of Uber H3's cell indexing (Apache-2.0): `latLngToCell`, `cellToLatLng`, `cellToBoundary`, `cellToParent`, validation. Cells are stored as `BIGINT UNSIGNED`.
2. **Migration `0009_heatmaps_curated`:**
   - `user_heatmap_visits` (one row per walk and res-10 cell, with its res-9 city cell, local date, passes and an `is_shareable` flag);
   - `city_heatmap_aggregates` (per city, res-9 cell and period: `all` or a month);
   - `curated_routes` + `curated_route_photos`;
   - `user_privacy_settings.contribute_city_heatmap` (default on);
   - media purpose `curated`;
   - `system_state` (for the daily schedule).
3. **Personal heatmap:**
   - Filled by the GPS worker for each valid walk. The private path is sampled every 10 m.
   - A cell is shareable only if the shareable path passes it, so the 200 m start/end trims and privacy zones are never shareable.
   - `GET /heatmap/personal`: period day/week/month/year/all, resolution 8–10, the owner's own lines, stats. Owner only.
4. **City heatmap pipeline (k ≥ 5, 24 h delay):**
   - A full rebuild per city, from shareable cells only, of completed valid walks by active users who have not opted out, processed at least 24 h ago.
   - A cell is published only with ≥ 5 distinct walkers.
   - The public output is a level 1–5 (a percentile of walk counts), never a count.
   - Runs daily after 03:00 Athens time, queued from housekeeping. It is also queued on opt-out and account deletion. The thresholds cannot be configured below 5 walkers or 24 h.
5. **Curated routes:**
   - *Team* routes: an admin uploads a GPX (no DTD/entities, no network, 5 MB / 50 000 points), with description, difficulty, time and photos.
   - *Community* routes: an admin features a user's public route by link, using its shareable line only. It drops out automatically if the author unpublishes it, goes private, is blocked by the viewer or leaves.
   - App API: list, detail, and discovery by bounding box.
6. **Public Web City Explorer:**
   - `/explore` and `/explore/{city}`: Leaflet map with the published city cells and curated routes, as inert JSON.
   - `/sitemap.xml`; the curated route page at `/r/{slug}`.
   - Tiles are configurable (default OSM), and the CSP allows only that tile host.
7. **Admin:** curated routes (create from GPX, feature by link, edit, photos, cover, delete) and the heatmap status page with "rebuild now". Permission `routes.curate`; every write is audited.
8. **App:** a **Χάρτης** (Map) tab (my areas / the city / curated) and a settings switch for taking part in the city map.
9. **GDPR:** export lists each walk's heatmap cells; deletion removes them and rebuilds the city map.

**Done**
- **Server:**
  - `Support/H3` + generated `H3Tables`; `Support/Gpx`; `HeatmapService`; `CuratedRouteService`.
  - `MapController` (6 API routes); `ExploreController`; admin `CuratedController` (12 routes); `HeatmapCityJob` on the `default` queue.
  - The worker records cells in `WalkProcessor::persist` and re-masking updates them. Opt-out, export and account deletion are wired up.
  - Leaflet 1.9.4 (BSD-2) vendored for the site and the app; licence file included.
- **Privacy rules enforced in code and tests:**
  - The personal map is owner only.
  - Start/end trims and privacy-zone cells never reach the city map.
  - The city map needs ≥ 5 distinct walkers and a 24 h delay, gives levels only (no counts, no ids), and honours opt-out and deletion.
  - Community curated routes expose only the shareable line, and only while public; blocked viewers do not see them.
  - Curated photos go through the EXIF-stripping media worker before they show.
- **Fixed on the way (core):** API errors thrown outside a controller (401 from `ApiAuth`, 404, 500) were sent without CORS headers. The app WebView could not read an expired-token 401, so it never refreshed and showed "no connection". `Cors::apply` now runs for those responses too; a regression test is in `AuthFlowTest`.
- **Android app (0.6.0):**
  - **Χάρτης** (Map) tab, with three segments:
    - *Οι περιοχές μου* (My areas): period chips, own cells shaded by walk count, own routes (tap → walk detail), stats.
    - *Η πόλη* (The city): city picker defaulting to the profile's city, else the latest walk's; level legend; privacy note; curated overlay.
    - *Επιλεγμένες* (Curated): list with cover, km, time and difficulty; tapping a route zooms to it and opens a sheet with description and photos.
  - Settings: the "Συμμετοχή στον χάρτη της πόλης" (take part in the city map) switch (`PATCH /profile/me/privacy`).
  - Tiles come from `GET /map/config`.

**Tested**
- `php tests/run.php`: **125 passed, 0 failed**.
  - Unit: `H3Test` (3, against 268 reference cases from the official h3-js 4.5.0), `HeatmapUnitTest` (3).
  - Integration: `HeatmapCuratedTest` (7). Real walks run through the worker for 7 users. It covers: personal map and filters, privacy zone and re-mask, the 24 h delay, k = 5 (6 publish, 4 do not), opt-out, account deletion, team GPX route with a photo through the media worker, featuring and automatic removal of a community route, bounding box, export.
  - HTTP: `ExploreApiTest` (4). It covers: the admin GPX upload over multipart with CSRF and entity rejection, `/explore` pages with CSP and map JSON, the sitemap, the `/r/` page, the map API with auth and validation, and deletion.
- **Emulator run (Pixel 8), with a labelled dev-only demo set created by a scratch script and removed afterwards (5 test walkers on the same Heraklion streets, a `[DEV]` team route):**
  - *My areas*: 30 cells, 3 own routes with start dots, OSM tiles, stats "3 walks · 3,93 km · 30 areas".
  - *The city*: 7 published res-9 cells at levels 2/4/5, the legend, the curated route on top. Defaulted to Heraklion from the latest walk.
  - *Curated*: list → zoom → detail sheet.
  - The settings switch saved `contribute_city_heatmap = 0` (rebuild queued) and back to 1.
- **Browser:** `/explore/heraklion` rendered the cells, route and curated card, with no console or CSP errors.

**Not done / known gaps**
- Not yet run on a real phone.
- **Tiles:** the default is the public OSM tile server, which sees visitors' IP addresses and is not meant for production traffic. Production must set `MAP_TILE_URL` to a provider with an agreement, and the privacy policy must name it.
- **No curated routes are seeded.** Real routes must be written and uploaded by the team; demo data is never seeded.
- Curated photos are stored under the admin who uploaded them. If that admin's account is deleted, the photos go with it.
- A community route that dropped out because its author unpublished it (or made the profile private) comes back on its own when the author makes it public again; there is no prompt to re-review it. A route an admin removed stays out until it is featured again.
- Walks flagged `suspicious` (vehicle speed) are kept out of the personal map as well as the city map.
- The city heatmap is a full rebuild per city. That is fine for current volumes; incremental aggregation will be needed at scale.
- No push notification or in-app "new curated route" announcement.

## Phase 7: Deep Linking, Hardening & Google Play Release (CR-012) ✅ server tested; Android debug and release builds verified on the emulator; Play submission is the owner's step

**Plan**
1. **Security / IDOR audit:** an automated test that reads every route from the router; a cross-user matrix (stranger and blocked user against one owner's objects); an unauthenticated sweep; admin RBAC per role. Fix what it finds and write `docs/SECURITY_AUDIT.md`.
2. **Deep links:** `GET /api/v1/links/resolve` for App Link paths and Play Install Referrer values, under the same visibility rules as the rest of the API.
3. **Open Graph previews:** a generated 1200×630 share image per public route, walk, club, profile and city page.
4. **App:**
   - Android App Links (`autoVerify`) for `/r/`, `/walks/`, `/clubs/`, `/@`, `/explore/`;
   - a native Install Referrer plugin;
   - a shared-content view;
   - a link that waits for sign-in.
5. **Release:** per-build API server and link host, signing from an untracked `keystore.properties`, R8, version 0.7.0, HTTPS only, a production preflight command.
6. **Docs:** `docs/SECURITY_AUDIT.md`, `docs/GPS_DEVICE_MATRIX.md`, `docs/PLAY_RELEASE.md`.

**Done**
- **Security audit (`tests/Http/AccessAuditTest.php`):**
  - Reads 187 routes from the router (134 API, 27 admin). Every API route is behind `ApiAuth` except 11 public ones; every admin route except login/logout carries `AdminAuth`.
  - Every route with an id/slug is either in the 73-call cross-user matrix or in an allowlist with a reason (19).
  - Stranger and blocked user get 403/404 on everything, and a fingerprint of the owner's rows in 21 tables stays unchanged.
  - Every protected API route answers 401 without a token, and an `alg=none` token is refused.
  - A moderator gets exactly the admin pages the role allows.
  - **Finding fixed:** `GET /clubs/{id}/posts` answered a non-member of a *private* club with 200 and an empty list. Nothing leaked, but it relied on the post filter alone. It now answers 403 (`ClubService::requireContentAccess`).
  - Unsave answering 200 for any id is by design (own bookmark only, same answer for any id) and is allowlisted with that reason.
- **SQL guard:** `ReleaseUnitTest` scans `src/` and fails if any value other than the reviewed fragments is spliced into SQL text (placeholder lists, fixed SQL with named parameters, table names from a `match`).
- **Deep links:**
  - `DeepLinkService` and `LinkController`:
    - Accepts a path or URL on this site's hosts (`APP_URL` + `APP_LINK_HOSTS`), base path removed; or a referrer `type:id`, raw, URL-encoded, double-encoded or as a `referrer=` query.
    - Organic Play installs are ignored.
    - Anything the viewer can't open (private, removed, blocked) is a 404.
  - `RouteService::publicById`.
  - The Smart App Banner now carries the page's Play referrer too, so tapping it on a shared page keeps the deep link.
- **Open Graph images (`OgImageService`, `OgImageController`, `og.render` job):**
  - GD + FreeType (DejaVu Sans Condensed, bundled with its licence in `resources/fonts/`), drawn at 2× and scaled down.
  - **What each image shows:**
    - route: its shareable line on a grid;
    - walk: a date card, the meeting point *name* and city only;
    - club or person: the avatar (circle crop, from the EXIF-stripped media), else initials;
    - city: the published heatmap levels and curated routes.
    - `og-default.png` for the rest of the site.
  - **Serving:**
    - The image is drawn by the worker, never during a page request. Until then `/og/{type}/{id}.png` sends the site image with a 5-minute cache.
    - Then the image is cached as `immutable` for its version (`?v=` hash of the public data). A changed title or line is a new file, and the old one is deleted.
    - 404 once the page is not public.
  - **Cleanup:**
    - Housekeeping sweeps images whose page stopped being public, plus stale half-drawn files.
    - Account deletion removes the profile image at once.
  - Pages set `og:image` with width, height and alt, and `twitter:card summary_large_image`.
- **Hardening:**
  - `php bin/console.php preflight` fails on any development setting:
    - environment, debug, non-HTTPS or sub-folder `APP_URL`, `SECURE_COOKIES` off (no HSTS), a short JWT secret;
    - missing or malformed App Link fingerprints;
    - mail to the log, a dev admin in `.env`;
    - HTTP tiles, unwritable storage, no GD FreeType, missing fonts.
    - Missing FCM push is a warning.
  - `storage/og`, `keystore.properties`, `*.jks` and `*.keystore` are git-ignored.
- **Android app 0.7.0 (versionCode 7):**
  - **`@capacitor/app`:** `appUrlOpen` and `getLaunchUrl`.
  - **Native `LinksPlugin`:**
    - `config()` returns the build's API server and link host. They come from gradle (`cityrovaApiBase`, `cityrovaLinkHost`, `cityrovaDebugApiBase`).
    - `installReferrer()` uses `installreferrer:2.2`, on first launch only.
    - Debug builds also accept a `crv_referrer` intent extra for testing.
  - **App Links:** an `autoVerify` intent filter on `https://${linkHost}` for the five path prefixes.
  - **Shared-content view, opened from a link or a referrer:**
    - route: map with the shareable line, km, time, difficulty, description;
    - walk: when, meeting point name, places, organiser, safety notice with "Το κατάλαβα" (I understand), join or request;
    - club: description, members, join or request;
    - person: bio, counts, follow or request;
    - city: opens the city map.
    - Unknown or private links show a plain "not found or not available to you".
  - A link received before sign-in is kept and opens right after login; the login screen says so.
  - **Release builds:**
    - API `https://cityrova.gr/api/v1`, and no "API server" setting.
    - HTTPS only. R8 + resource shrinking (1.3 MB APK).
    - Signing from `android/keystore.properties` (example file provided).
  - Settings has a "Διαγραφή λογαριασμού" (Delete account) link to `/account-deletion` (Play's account-deletion requirement).
  - The boot no longer waits on native calls one by one: config, launch URL and referrer run in parallel, each with an 8 s limit.
- **Docs:**
  - `docs/SECURITY_AUDIT.md`: method, findings, manual review, preflight, gaps.
  - `docs/GPS_DEVICE_MATRIX.md`: devices, 12 test cases, emulator results; real devices still to be run.
  - `docs/PLAY_RELEASE.md`: signing, server, bundle build, App content and Data safety answers, listing, tracks, what was verified.
- **Test infrastructure:** `http()` moved to `tests/Support/http.php`. Test files run alphabetically, so the new `AccessAuditTest` would otherwise have run before the file that defined it.

**Tested**
- `php tests/run.php`: **140 passed, 0 failed**.
  - HTTP: `AccessAuditTest` (4), `ShareLinksApiTest` (3).
    - `links/resolve`: auth, private 404, foreign 422, Play referrer.
    - Page tags and banner referrer.
    - The image endpoint: default with a 5-minute cache → served worker draws → own PNG 1200×630, `immutable`; old version cached 1 h; 404 for private walk, private profile, missing route, unknown type.
  - Integration: `ShareLinksTest` (5).
    - Referrer parsing; path rules (foreign host, `javascript:`, `intent:`).
    - Resolving each type for owner, stranger and blocked viewer.
    - OG specs without meeting coordinates; queued once; redraw on change; deleted on unpublish; sweep and account deletion.
  - Unit: `ReleaseUnitTest` (3): preflight pass and each failure, SQL guard. A planted `{$id}` splice made it fail as intended.
- **Emulator (Pixel 8, API 37), with a labelled `[DEV]` demo set (test walkers, a team route, a club and a public walk) created by a scratch script and removed afterwards:**
  - Fresh install started with a referrer `club%3A134` → login screen with the "Συνδέσου για να ανοίξει ο σύνδεσμος…" (sign in to open the link) notice → after sign-in, the club opened → "Γίνε μέλος" (Join) → "Είσαι μέλος." (You're a member.)
  - With the app running, `am start -a VIEW -d https://cityrova.gr/...`:
    - walk: join is blocked until the safety box is ticked, then "Είσαι μέσα" (You're in), 2 going;
    - curated route: map, 2,17 km, ~30 min, easy;
    - profile;
    - `/explore/heraklion`: city map;
    - an unknown `/r/` slug: the error view.
  - The delete-account link opens the browser at `/account-deletion`.
  - `pm get-app-links` lists `cityrova.gr` with `autoVerify`. It shows `none`: verification needs the live domain.
  - **Release build** (signed locally with the debug key, for the emulator only): starts with the plugins intact after R8, calls `https://cityrova.gr/api/v1`, and Settings has no server field.
- `npm audit --omit=dev`: 0 vulnerabilities. The `tar` advisory is in the build-time Capacitor CLI only.

**Not done / known gaps**
- **Google Play submission is the owner's step, see `docs/PLAY_RELEASE.md`:**
  - upload key and Play App Signing, then the signing key's SHA-256 into `ANDROID_SHA256_FINGERPRINTS`;
  - production server and `preflight`;
  - listing graphics and screenshots;
  - content rating, Data safety, the foreground-service (location) declaration video;
  - internal → closed testing (12 testers for 14 days on new personal accounts) → production.
  - No keystore was created here.
- **Not verified:**
  - App Link domain verification and a real Play-delivered Install Referrer (both need the live domain and a Play install);
  - any real phone: the GPS device matrix has only the emulator row.
- The emulator's WebView runs very slowly on cold start (resources load after ~9 s). The boot timeouts make sure a slow native answer can't hold the app up.
- Share images use the bundled DejaVu font, not the site's web font. Avatars of private-profile users never appear (no public page).
- No external penetration test. Production should add a reverse-proxy rate limit in front of the API throttle.

## Phase 8: Post-MVP Scale (Direct Messages, Live Location Sharing, iOS, English, Challenges) ✅ server tested; Android debug build verified on the emulator; iOS app written but never compiled (needs a Mac)

**Plan**
1. **Server:** migration `0010_post_mvp.sql`; services, API and push for direct messages, live location sharing and challenges; English for the site, API, emails, push and share images; an admin page for official challenges.
2. **Access audit:** extend `AccessAuditTest` to the new objects.
3. **Android app 0.8.0:** messages, following a buddy's walk on a map, challenges, and the whole interface in English as well as Greek.
4. **iOS:** Universal Links from the server, and a Capacitor iOS project with Swift versions of the native plugins. Marked clearly as not compiled, since there is no Mac here.
5. **Docs and tests:** this section, the security audit, the Play checklist, a new iOS checklist.

**Done**
- **Migration `0010_post_mvp.sql`:**
  - `users.locale` (`el`/`en`);
  - `allow_messages_from` becomes buddies / following / nobody (default buddies);
  - media purpose `dm`, report targets `dm_message` and `challenge`;
  - tables `dm_conversations`, `dm_members`, `dm_messages`, `live_location_shares`, `challenges`, `challenge_participants`.
- **Direct messages (`DirectMessageService`, `MessageController`, `dm.push` job):**
  - one conversation per pair, text and one photo per message;
  - **who may write** is the recipient's setting, checked on every message (so replies too); a block either way hides the conversation from both and stops messages; 30 new conversations a day;
  - **delivery:** the app polls `GET …/messages?after_id=` (every 5 s in an open thread); unread count for the badge; read receipt; mute; clear my copy; delete my own message;
  - **push:** only to a recipient who isn't reading the thread and hasn't muted it, once per burst (5 s delay), naming the sender and never the text, in the recipient's language;
  - **report** by members only; moderators see only the reported message;
  - **export and account deletion:** messages are in the export; deletion removes the person's conversations, with both sides' photos.
- **Live location sharing (`LiveLocationService`, `LiveLocationController`):**
  - off by default; the walker picks up to 10 Walking Buddies for one walk (`PUT /walk-sessions/{id}/live-location`);
  - viewers see only the walk's latest uploaded point, rounded to 4 decimals (~11 m), never the line;
  - nothing inside the walker's privacy zones; "waiting" when the point is older than 3 minutes;
  - ends when the walk finishes or is cancelled, on a block either way, when they stop being buddies, or when housekeeping finds the walk quiet;
  - anyone else gets 404, as if no walk existed. A viewer can stop following (deletes only their own view).
- **Challenges (`ChallengeService`, `ChallengeController`, `ChallengeAdminController`):**
  - kinds: **official** (set in `/admin`, open to all, optionally one city's walks), **club** (set by club admins, for active members), **buddies** (anyone, for the Walking Buddies they invite, up to 30);
  - metrics: distance, walks, active minutes, active days and longest streak (days in Athens time);
  - progress is recomputed from the walks after every processed or deleted walk, so it can't drift; only completed walks that passed validation, started inside the dates, count;
  - **leaderboard:** name and progress only, top 50, participants only; each person chooses to appear (default off for official, on for club and buddies); blocked people never see each other;
  - a notification on completion; limits of 366 days and 10 open challenges created per person;
  - **admin:** `/admin/challenges` under `challenges.manage`, with CSRF, Athens time to UTC, km to metres, status changes, audit log.
- **English:**
  - **Site:** chosen by `?lang=`, then a cookie, then `Accept-Language`. Pages carry hreflang alternates, `Content-Language`, `Vary: Accept-Language` and `og:locale`. English home, privacy, terms and safety pages.
  - **API:** messages follow the app's `Accept-Language`, and the account remembers it in `users.locale`.
  - **Emails and push** are written in the recipient's language (`Lang::using`).
  - **Share images:** a default image per language.
  - `/admin` stays Greek.
- **iOS links on the server:**
  - `GET /.well-known/apple-app-site-association` is built from `DeepLinkService::APP_PATHS`, the same list the Android manifest uses (a test compares them).
  - It lists apps from `IOS_APP_IDS` (`TEAMID.bundle`) only when they are well-formed.
  - The preflight warns while the list is empty and fails on a malformed id.
- **Access audit:** 214 routes (157 API, 30 admin); 88 cross-user calls, including A's conversation, live walk and buddies challenge; 21 allowlisted routes; fingerprint over 26 tables.
- **Android app 0.8.0 (versionCode 8):**
  - **Home:** chips for Messages (with an unread badge) and Challenges, and a "following" card when a buddy shares a walk.
  - **Messages:** inbox and thread with polling, older messages, photo, mute, clear, delete own, report, "Seen". The composer hides when the other person can't receive messages.
  - **Live location:**
    - In the recorder, "Show where I walk" opens a sheet to pick buddies; the button shows how many can see you.
    - The follow view is a map with the walker's dot, refreshed every 20 s, with hidden, waiting and ended states.
  - **Challenges:** lists (mine, available, finished); detail with join, appear on the leaderboard, leave, cancel, invite, leaderboard; a "new challenge with Walking Buddies" form.
  - **Profiles:** a "Message" button when the person accepts messages from you.
  - **Settings:** "Who can message me" and "Language" (phone default, Ελληνικά, English).
  - **Report and block (required by Apple 1.2 and Google Play's UGC policy):**
    - **Report** opens one sheet everywhere: nine reasons, optional details, sent to `POST /reports`. The thank-you offers to block the person too.
    - It is on other people's posts (a "⋯" menu, which also has Block), profiles, clubs, group walks, people's routes (shared link and featured on the map), Walking Buddies challenges, and direct messages.
    - It is hidden on the person's own things, on official challenges and on team routes.
    - **Block** is on profiles, in the post menu and in a message thread. It asks first, explains what blocking does, then calls `POST /users/{id}/block`.
    - **Settings → Blocked people** lists them, each with "Unblock".
  - **Server:** a new report type, `route`. A public route or a featured community route can be reported. Moderators see its title and description and can remove or restore it; removal takes down its `/r/` page and its place on the map. Admin labels and moderation routes include it.
  - **Language handling:**
    - All texts go through `tr()`; Greek is the source, `www/i18n-en.js` holds the English.
    - `scripts/i18n-check.mjs` fails on a missing translation, mismatched placeholders, Greek left outside `tr()` or an unused entry (329 texts). It runs before every build.
    - Dates and numbers follow the language.
- **iOS app (not compiled):**
  - **Project:** `cityrova-app/ios`, made by `npx cap add ios` (Capacitor 9, Swift Package Manager, iOS 16+).
  - **Swift plugins** behind the same JavaScript interface as Android:
    - `WalkRecorderPlugin`, `WalkStore` (SQLite, same schema), `WalkSync` (same upload order) and `WalkTracker`. The tracker uses Core Location with "When In Use" only, background updates only during a walk, and the blue indicator.
    - `LinksPlugin`.
  - **Project settings:**
    - associated domains for Universal Links;
    - permission texts in Greek and English;
    - per-build API server and link host.
  - **Web layer:** knows the platform (device name on sign-in, the simulator's localhost in debug, the iOS wording of the recording notice).
  - **`scripts/native-check.mjs`** compares both apps' plugin methods with what the web layer calls, and checks the iOS plist, entitlements and Xcode target. A planted missing method made it fail as intended.
- **Docs:** `docs/IOS_RELEASE.md` (new); `docs/SECURITY_AUDIT.md`, `docs/PLAY_RELEASE.md` (0.8, Data safety notes) and `docs/GPS_DEVICE_MATRIX.md` (iPhone row) updated.
- **Tests:** `php tests/run.php <TestName>` runs one file.

**Tested**
- `php tests/run.php`: **160 passed, 0 failed**.
  - **Integration, `PostMvpTest` (11):** includes route reports: private routes and your own cannot be reported; one open report per person; the moderator sees the title; removal hides the public page; restore brings it back.
  - **Integration, `PostMvpTest` (10):**
    - messages: who may write, blocks, thread and read state, push rules, photo, report, export, deletion;
    - live location: rules, and each way a share ends;
    - challenges: metrics and Athens streaks; buddies, official and club challenges;
    - English: header, `using()`, emails, share images.
  - **HTTP, `PostMvpApiTest` (7):**
    - the English site and API;
    - `apple-app-site-association`;
    - the message, live-location and challenge APIs end to end;
    - the admin challenges page.
  - **Unit, `ReleaseUnitTest` (5):** the iOS preflight check; the association file; the Android manifest paths equal `APP_PATHS`.
  - **HTTP, `AccessAuditTest` (4):** extended to the new objects.
- **Emulator (Pixel 8, Android debug build, phone in English), with two `[DEV]` test users created by a scratch script and removed by the test cleanup afterwards:**
  - **English:**
    - Home showed the chips with a badge of 2 and the shared-walk card.
    - The thread received a reply by polling and showed "Seen".
    - The follow map showed the dot with "Walking · since 14:44 · 1.50 km".
    - Joining the invited challenge showed the leaderboard with my row highlighted.
  - **Greek:**
    - Switched in Settings; the whole interface, tabs included, turned Greek.
    - "Who can message me → Nobody" was saved on the server.
    - Challenge progress read "0,00 km από 20,00 km".
    - A new "[DEV] 5 βόλτες" challenge was created with local-day dates and an invited buddy.
    - A profile's "💬 Μήνυμα" opened the existing conversation.
    - A walk started, was shared with a buddy ("Σε βλέπουν 1 Walking Buddies"), then cancelled; the share ended on the server.
  - **After the platform-aware change:** Android still shows its own recording notice, and the session is named "CITYROVA Android".

**Not done / known gaps**
- **iOS:**
  - Never compiled or run: there is no Mac here, and no Swift toolchain with the iOS frameworks exists on Windows.
  - No push on iOS (needs APNs).
  - No deferred deep links (the App Store has no install referrer).
  - Recording stops while the app is closed mid-walk.
  - Owner steps are in `docs/IOS_RELEASE.md`.
- **Report and block:**
  - Comments have no Report button: neither the app nor the website shows comment text yet, only counts. The API accepts comment reports for when they are shown.
  - Reporting a featured route from the map sheet has not been tried on the emulator; it uses the same sheet as the route link, which was.
- **Product gaps:**
  - The app has no in-app notice when the privacy policy or terms change.
  - `/admin` is Greek only.
  - The English texts have not been reviewed by a native speaker.
- **Not verified:**
  - Messages, live location and challenges have run only on the emulator, with simulated positions, not on a real phone.
  - Live location latency depends on the walker's phone uploading (every 20 s while recording), so a viewer's dot can be up to about 40 s old.
- **How messages are delivered:** by polling, not a socket. This is fine at the current scale.

## Phase 9: The full social app on Android ✅ server tested; Android debug and release builds verified on the emulator; Google sign-in and push delivery wait for the owner's accounts

**Why:** Phases 2 and 3 built the social core on the server and the website, and left the app screens "for the app build". Phases 4–8 built the walking side of the app, but most of those social screens never came. An audit of every API path the app calls (2026-12-06) found the gaps below. iOS is on hold and the Play submission comes later, by the owner's decision.

**Correction:** Phase 4 says "Registration and password reset happen on the website". That is wrong: the website has a password reset page but no sign-up page. Until Phase 9 step 1, nobody could create an account except through the API; the app now has sign-up.

**Plan.** Each step ends with `npm run check`, the server tests and an emulator run in Greek and English. Server changes come with migrations and tests first.

1. **Account (blocks release).**
   - In-app sign-up: email, password, display name, username (checked live with `/auth/username-available`), date of birth (18+), city, and acceptance of the terms and privacy policy.
   - Then a "check your email" screen with resend.
   - "Forgot password" from the login screen.
   - "Sign out of all devices" in Settings.
   - Google Sign-In through a native plugin and `POST /auth/google`. It needs the owner's Google OAuth client ids (`GOOGLE_CLIENT_IDS`); until then the button stays hidden.
2. **Navigation as in the spec (§3.1):** Feed, Discover, Walk, Map, Profile. "My walks" and Settings move into Profile.
3. **Profile and Safety Center (blocks release).**
   - My profile: photo, bio, counts, my posts, my walks, my clubs. Editing name, bio, photo, city and visibility.
   - Followers and following lists; accepting or declining follow requests.
   - Safety Center:
     - privacy zones (home, work) set on a map, using `/safety/privacy-zones`;
     - muted and blocked people;
     - data export (`/account/export-request`);
     - account deletion.
   - The Settings text that points to a Safety Center that does not exist goes away.
4. **Posts in the feed.**
   - Reactions (like, kudos, fire, heart) and comments, each comment with Report and with Delete for its author.
   - Save, and a "Saved" list. Post detail.
   - A new photo or text post. Edit and delete your own posts.
   - Shared co-walk posts let the people tagged add photos to the album (Phase 5 gap).
5. **People:**
   - Search;
   - every profile reachable in the app (not only through shared links), with its posts, Follow, Message, Mute, Report and Block.
6. **Discover.**
   - **Group walks:** list and filters; create (meeting point on a map, public places only); join or request; the organizer approves and invites; the event chat with polling while open; the after-walk album; "Thank the organizer".
   - **Clubs:** list, create, club feed, members, admin tools (approve, roles, remove).
   - **Curated routes and people.**
7. **"Πάμε μια βόλτα;" pings:** create (2 hours, area not address), buddies' pings on the feed, "Μέσα!" and the short chat.
8. **Notifications.**
   - A notifications screen with an unread badge; each item opens what it is about.
   - **Push:** the Capacitor push plugin registers the phone with `/devices/push-token` and opens the right screen on tap. It needs the owner's Firebase project: `google-services.json` in the app, `FCM_PROJECT_ID` and `FCM_CREDENTIALS` on the server. Without them the server's `log` driver is used for testing, and delivery to a phone cannot be verified.
9. **Points and achievements (spec §4.8; server work too).**
   - An append-only `points_ledger`, written once per event (idempotency key) with daily caps.
   - A few achievements (first walk, 10 km, first group walk, first co-walk…).
   - Shown on the profile, and as an Achievement post when the person chooses.
10. **Close the phase:** update the access audit for any new routes, the Play Data safety notes (comments, notifications), the security audit, and this file.

**Owner steps for this phase:**
- Google OAuth client ids (Android and web) for Google Sign-In.
- A Firebase project, with `google-services.json` and a service-account key, for push.

**Done when:** a new person can install the app, create an account, set privacy zones, find and follow people, post, react, comment, join or create group walks and clubs, send pings, see notifications, and record walks, all without the website.

### Step 1: Account ✅ (Google sign-in written, not run)

**Done**
- **Sign-in screen:** "Forgot your password?", and "Create account" below it.
  - When the email is not verified yet, the error comes with "Send the link again".
  - Back on the sign-up, email and password screens returns to sign-in. Elsewhere it leaves the app, as before.
- **Sign-up** (`POST /auth/register`):
  - name, username, email, password (10+ characters), date of birth, city ("I will choose later" is allowed), and three boxes: 18 or older, the terms, the privacy policy. The terms and privacy links open the site in the phone's browser, in the app's language.
  - The username is checked while typing (`/auth/username-available`, after a short pause) and kept lowercase.
  - The form checks everything before sending, and shows the server's messages under the field they belong to.
  - The date picker stops at the latest date of birth that is 18 today; the server checks again.
- **"Check your email" screen:**
  - it does not say whether the email already had an account, as the server does not;
  - "Send the link again" (`/auth/resend-verification`);
  - "Sign in" with the email filled in.
- **New password:** asks for the email (`/auth/forgot-password`). The answer is the same whether an account exists or not. The link opens the site's reset page.
- **Settings → "Sign out of all devices":** asks first, then calls `/auth/logout-all` and signs out here too.
- **Google sign-in:**
  - The Android `Links` plugin gains `googleSignIn()`, using Credential Manager's "Sign in with Google" sheet. `config()` says whether the build has a client id (`-PcityrovaGoogleClientId`).
  - The button shows only then. The id token goes to `POST /auth/google`.
  - A new person gets a short form for date of birth, city and the three boxes (`REGISTRATION_INCOMPLETE`).
  - The iOS plugin answers "not available", so `native-check` still passes.
  - The release ProGuard rules keep Credential Manager's Play services provider.
- **Fixed on the way:** the `hidden` attribute now always wins in the app's CSS. Before, a hidden `.row` or `.button` (the curated-route Report button for your own route, for example) could still show.

**Tested**
- `php tests/run.php`: **161 passed, 0 failed**. New in `AuthFlowTest`: the requests the sign-up screen sends: the username check (taken, free, malformed), an English error under the date of birth for a 17-year-old, sign-up with no city, and "send again" answering the same for a pending account and an unknown email.
- `npm run check`: 372 texts, all translated; native check passes.
- Debug and release builds compile. The release build is minified with R8.
- **Emulator** (Pixel 8, cold boot with 3 GB, debug build), with one `[DEV]` account made through the new screens and removed afterwards:
  - **English:**
    - sign-in screen without a Google button;
    - sign-up: the username check (taken, then free), the errors for an empty form;
    - a full sign-up to "Check your email"; "Send the link again" showed "We sent it again";
    - sign-in refused with "Verify your email first" and the resend button;
    - after opening the link from the dev mail folder, sign-in reached home;
    - "Sign out of all devices": the confirm dialog, then sign-in; the server showed no live sessions and an `auth.logout_all` audit entry;
    - "Forgot your password?": the confirmation, and a reset email in English whose link opens the reset page;
    - Back from the password screen returned to sign-in.
  - **Greek:**
    - the sign-in and sign-up screens in Greek; cities sorted by their Greek names;
    - "Nikos.Walk" typed became "nikos.walk", shown as available;
    - the Terms link opened Chrome and did not tick its box.

**Not done / known gaps**
- **Google sign-in has never run.** It needs the owner's OAuth clients (see `docs/PLAY_RELEASE.md` §3): a web client id in `GOOGLE_CLIENT_IDS` and in the build, and an Android client with the signing key's SHA-1.
- **Links in emails open the website, not the app.** Verifying the email and setting a new password happen in the browser; the person then comes back to the app and signs in.
- **The emulator needs `adb shell pm grant gr.cityrova.app android.permission.ACCESS_LOCAL_NETWORK` again** after its app data is cleared (debug builds only, to reach the computer's server). This is already in `GPS_DEVICE_MATRIX.md`.

### Step 2: Navigation ✅

**Done**
- **Five tabs, as in the spec (§3.1):** Feed, Discover, Walk, Map, Profile. Walk is the highlighted middle button.
  - "My walks" and Settings moved into Profile; Challenges moved into Discover; Messages stays on Feed and is also in Profile.
- **Back:**
  - The app keeps the screens below the current one. "‹ Back" buttons and the phone's Back key return to the screen you came from: a profile, club or group walk opened in Discover goes back to Discover, a walk opened in Profile goes back to Profile.
  - Choosing a tab starts afresh. Opening a screen that is already below (Messages from a thread, the list after leaving a challenge) goes back to it instead of piling up.
  - Back closes an open sheet first. On a screen with nothing below it, Back goes to Feed; on Feed it leaves the app.
  - Every back button now reads "‹ Back", since where it leads depends on how you got there.
- **Profile tab:** photo (or initial), name, @username, city, bio, posts/followers/following counts, whether the profile is public or private, the 3 latest walks, and links to all walks, Messages and Settings.
- **Discover tab**, from what the server already offers:
  - **people search** as you type (`/users/search`, 2+ characters); a result opens the person's profile with Follow, Message, Report and Block;
  - the next 5 **group walks** you may see (`/walk-events`), with time, meeting place, pace and how many go;
  - 5 **Walking Clubs** (`/clubs`), with city, members and "You are a member";
  - **Featured routes** (opens the Map on its "Featured" layer) and **Challenges**.
  - Creating group walks and clubs, joining, and the full lists come in step 6.
- City names now follow the app's language everywhere (profiles, clubs, walks, challenges, the map's city picker).
- The empty Feed now points to Discover instead of "follow friends on the website".

**Tested**
- `npm run check`: 391 texts, all translated. `php tests/run.php`: **161 passed, 0 failed** (no server change in this step).
- **Emulator** (debug build), with `[DEV]` data from a scratch script (a signed-in user with two walks, a second person, a club and a group walk), removed afterwards:
  - **English:**
    - the five tabs;
    - Discover listed the group walk ("Πλατεία Λιονταριών · Relaxed pace · 1 going") and the club ("Heraklion · 1 member");
    - searching "e2e_emunav" found the second person; their profile, the club and the group walk each opened, and the phone's Back returned to Discover each time;
    - Featured routes opened the Map on "Curated"; Challenges opened, and Back returned to Discover;
    - Profile: two recent walks; walk → Back → Profile; All my walks → walk → "‹ Back" → list → Back → Profile; Settings → "‹ Back" → Profile;
    - Feed → Messages → Back → Feed, with the app still open; Back on Feed left the app.
  - **Greek:** the tabs (Ροή, Ανακάλυψη, Βόλτα, Χάρτης, Προφίλ), "1 συμμετέχει", "Ηράκλειο · 1 μέλος", the Profile texts and Greek dates.
- **Found and fixed during the run:** Back from a screen just above Feed went to Feed and then closed the app. The meeting place was blank in the list. The search box was too narrow. "1 members" is now "1 member".

**Not done / known gaps**
- Followers, following and posts on the Profile are counts only; the lists, editing the profile and the Safety Center are step 3 (done below).
- Discover shows the first 5 of each list, with no city filter or "more" yet (step 6).
- The tab bar has text labels only, no icons.

### Step 3: Profile and Safety Center ✅

**Done**
- **Profile tab:**
  - Photo, name, @username, city, bio. The post, follower and following counts are buttons: followers and following open their lists, posts scrolls to "My posts". Counts of 1 now read "1 post", "1 follower".
  - "N people want to follow you" when follow requests are waiting.
  - "Edit profile", the 3 latest walks, then All my walks, Messages, **Safety Center** and Settings.
  - My Walking Clubs (`/clubs?mine=1`) and **My posts**, 10 at a time with "More" (the same post cards as the feed, route drawn).
- **Followers and following lists** (`/users/{id}/followers|following`, paged): each person opens their profile. On my own lists, "Remove" a follower (`DELETE /me/followers/{id}`) and "Unfollow", each after a confirmation.
- **Follow requests** (`/me/follow-requests`): Accept or Decline per person; the row then says "Follows you" or "Declined".
- **Edit profile** (`PATCH /profile/me`):
  - photo: picked from the phone, previewed at once, uploaded on save (`POST /media`, purpose `avatar`), then the app waits up to 20 s for it to be processed; "Remove photo" too. The screen says the photo is public and that its location and camera data are removed;
  - name, username (kept lowercase, checked while typing against the other accounts), bio with a 300-character counter, city (or none);
  - **who sees the profile**: public or private, each explained. Going from private to public with requests waiting asks first, since the server then accepts them all;
  - age: hidden, or the age group shown.
  - The server's field messages show under their fields.
- **Mute** on other people's profiles, next to Report and Block, with a confirmation; a muted profile says so and offers "Unmute".
- **Safety Center** (Profile → Safety Center, and from Settings):
  - **Privacy zones** (`/safety/privacy-zones`): the list with Delete (asks first: shared routes are worked out again); "+ New zone" opens a map where the pin in the centre is the zone's centre, with "My location", the existing zones drawn faintly, home / work / other, an optional name and a 100–1000 m radius slider drawn as a circle. Up to 5.
  - **Muted** people with "Unmute", and **Blocked** people with "Unblock" (moved here from Settings).
  - **Meeting people:** four short tips (public place, tell someone and use "Share where you walk", no address in messages, leave and report; 112 in danger) and a button to the site's safety guide.
  - **Your data:** "Request my data" (`/account/export-request`); a second request the same day gets a clear "already requested today".
  - **Delete account, in the app** (`POST /account/deletion-request`): a sheet asks for the password (or "DELETE" for a Google-only account), then the app is signed out and the sign-in screen shows the deletion date.
- **Signing in to an account waiting for deletion** (after sign-in and at app start): a screen with the date, "Cancel deletion" (`DELETE /account/deletion-request`, then Feed) and "Sign out". No tab bar; Back leaves the app.
- **Settings:** the blocked list, the link to the website's deletion page and the outdated "privacy zones are set in the Safety Center" line are gone; a "Safety Center" row replaces them.
- **Fixed on the way:** the app kept the signed-in person's id after signing out, so signing in as someone else could show the previous person's profile. It is now forgotten on sign-out and sign-in.

**Tested**
- `php tests/run.php`: **161 passed, 0 failed**. `AuthFlowTest`'s in-app deletion test now also checks what the app relies on: with a deletion pending, `/profile/me` answers with the date while the person's profile is 404, and the profile is back after cancelling.
- `npm run check`: 488 texts, all translated; native check passes.
- **Emulator** (debug build), with `[DEV]` data from a scratch script (a private account with a buddy, two follow requests, someone followed, a club, a post and a walk), removed afterwards:
  - **English:**
    - Profile: counts, "2 people want to follow you", the club, the post;
    - requests: Accept and Decline (the database showed one accepted, the other gone);
    - followers and following lists; Unfollow with a real tap on the confirmation (database checked);
    - Edit profile: a photo chosen in Android's photo picker, new name and bio, public, age group; the confirmation about waiting requests; the profile showed the new photo (processed by the worker, EXIF stripped, public) and the waiting request was accepted;
    - a username someone else has: "Someone else already has it" while typing, and the server's message under the field on save;
    - a new privacy zone: Android's location prompt, then "My location" moved the map to the emulator's GPS position; the zone was saved there with a 300 m radius, and Back returned to the Safety Center;
    - "Request my data": the export was built and emailed; a second request gave the "already requested today" message;
    - Mute from a profile (real tap on the confirmation), listed in the Safety Center, Unmute;
    - Delete account: a wrong password gave "Wrong password."; the right one scheduled the deletion (status `pending_deletion`, no live sessions) and showed the date on the sign-in screen; signing in again opened the "being deleted" screen; Back left the app and reopening came back to it; "Cancel deletion" opened Feed and the account was active again.
  - **Greek:** the follow requests screen, the Safety Center, deleting a zone with a real tap on its confirmation, Settings → Safety Center → Back → Settings → Back → Profile, "1 ανάρτηση".
- **Found and fixed during the run:**
  - The username field made the edit form wider than the screen, so the page slid sideways. Fixed in the CSS; the page is now exactly the screen's width.
  - People rows with two buttons squeezed the names into narrow columns. The username now sits under the name, and the buttons move to their own line when there is no room.
  - "1 posts" and "1 followers" (from step 2).

**Not done / known gaps**
- **Account deletion for Google-only accounts** (typing DELETE) is written but was not run on the emulator: there is no Google sign-in yet. The server side is tested.
- **Android's photo picker allows choosing several photos** for the profile photo; the app uses the first one.
- The followers and following lists of **other people** are not opened from their profiles yet (step 5).
- The deletion grace period (14 days by default, `auth.deletion_grace_days`) is not stated before deleting; the exact date is shown right after.
- Nothing here was tried on a real phone.

### Step 4: Posts ✅

**Done**
- **Post cards** (Feed, Profile → My posts, Saved, the post screen):
  - the author opens their profile; club name, time, "edited", and on my own posts who sees them;
  - text and route map open the post; up to 4 photos with "+N" (all of them on the post screen, where a photo opens full size);
  - **reactions** 👍 🙌 🔥 ❤️ with counts: one per person, tap another to switch, tap again to remove (`PUT`/`DELETE /posts/{id}/reaction`);
  - "Comment", "1 comment", "N comments" and **Save** / "Saved" (`POST`/`DELETE /posts/{id}/save`);
  - "⋯": on my posts **Edit post** and **Delete post** (asks first; the photos, reactions and comments go with it); on other people's posts the existing Report, Mute and Block menu.
- **Post screen** (`/posts/{id}`): the full card, then the comments (30 at a time, oldest at the top, "Older comments" above), each with its author, time, **Delete** for whoever may delete it and **Report** for other people's comments (the report sheet, titled "Report comment"). A box at the bottom adds a comment (up to 1000 characters). The card's comment count follows.
- **Shared co-walk album** (Phase 5 gap): on a co-walk post, the owner and every confirmed companion see "Shared album" with "Add photos" (the phone's picker, up to 10 at a time, "N of 30 photos of yours"). Each photo is uploaded, processed by the worker and added (`POST /posts/{id}/album`). Whoever added a photo, and the post's owner, can remove it with × (asks first; `DELETE /posts/{id}/album/{media}`).
  - Server: post blocks now say `can_add_photos` and `album_limit`, so the app shows the tools only to the people the server lets add. `SocialWalksTest` checks it for the owner, a companion and a stranger.
- **New post** (Feed → "✏️ New post"): text with a 2000-character counter, up to 10 photos with previews and ×, who sees it (Everyone, My followers, Only my Walking Buddies, Only me; my default from the privacy settings is preselected). Photos are uploaded one by one and processed before the post is made. The screen says location and camera details are removed.
- **Edit post:** text and who sees it (a club post keeps its club). Photos are fixed once posted, and the screen says so.
- **Saved** (Profile → 🔖 Saved, `/me/saved-posts`, 10 at a time with "More"): only I see it.

**Tested**
- `php tests/run.php`: **161 passed, 0 failed**.
- `npm run check`: 529 texts, all translated; native check passes.
- **Emulator** (debug build, the worker running), with `[DEV]` data from a scratch script (an account, a buddy whose co-walk post tags them, someone with a three-photo post and two comments), removed afterwards with every file it made:
  - **English:**
    - reactions: 🔥 then ❤️ then off, each checked in the database; Save, and the post in Saved;
    - a comment typed on the post screen, then deleted with a real tap on the confirmation (the comment count on the post went back to 0);
    - Report on someone else's comment: the report was stored as `comment`, `spam`, against the right person;
    - the shared album: a photo chosen in Android's photo picker was added (stored without its EXIF data), × appeared only on it, and removing it deleted the row and the files;
    - a photo opened full size;
    - "Write something or choose a photo." on an empty post; a post with text and a photo; edited to "Everyone" with new text ("edited" shown); deleted from Profile with a real tap on the confirmation (photos removed too).
  - **Greek:** the post screen with the shared album and comments, the composer, and the "⋯" menu on my own post.
- **Found and fixed during the run:**
  - The full-size photo pointed at `localhost`, which is the phone itself on the emulator. It now goes through the same address rewrite as the thumbnails.
  - The comment count on the post card did not change after adding or deleting a comment.
  - "N of 30 photos of yours" did not drop after removing a photo.
  - The Edit button in the "⋯" menu said "Processing" in English: the Greek «Επεξεργασία» means both. It now says «Επεξεργασία ανάρτησης» / "Edit post".
  - Typed text in the composer was semi-bold (inherited from its label); text boxes are now in the normal weight.
  - "Up to 10 photos in a post." never showed, and an old error stayed after typing; both fixed.

**Not done / known gaps**
- **Unsaving from the Saved list** keeps the card there until the list is opened again (so a mistaken tap can be undone).
- **Comments cannot be edited**, only deleted: the server has no edit for comments.
- Comment and reaction notifications already come from the server; showing them in the app is step 8.
- Nothing here was tried on a real phone.

### Step 5: People ✅

**Done**
- **Every profile opens in the app.** Before, another person's profile opened only from a shared link. It now opens from:
  - search results;
  - post and comment authors, and the people tagged on a co-walk post ("with …");
  - followers and following lists;
  - a conversation (new "Profile" button);
  - the companions on a walk's detail screen, the organizer of a group walk, and names on a challenge leaderboard.
  - Tapping your own name opens your Profile tab.
- **A person's profile:**
  - photo, name, @username, city, age group, "Follows you", and bio;
  - posts, followers and following counts. The lists open from the counts, with the person's name under the title;
  - **Follow** / **Request to follow** / **Requested** / **Following**. Cancelling a request and unfollowing ask first;
  - **Message** when the server allows it, with the Walking Buddies notice;
  - **Mute**, **Report** and **Block**, and "Open their page" when they have a public web page;
  - their **posts**, 10 at a time with "More", with reactions, comments and Save.
  - A private profile that you do not follow shows a notice instead. The notice is worded differently while your request is pending, and the counts cannot be opened.
- **Search** (Discover → Find people): by name or @username, from 2 characters, as you type. Each result shows "Follows you" and a follow button that works in place.
  - Back from a profile returns to the same search and results.
  - Tapping the Discover tab starts a new search.
- **Navigation:** going back to a screen already open below collapses the trail to it, and the screen comes back under the tab it had. Example: a profile from the Feed → Message → the conversation's Profile button returns to that profile under Feed.
- **Server:**
  - `GET /users/search` now says, for each person, whether the profile is private, whether it is you, how you follow them (`none`, `pending` or `accepted`) and whether they follow you. The follow states for all results come from one query.
  - A profile's post count is now the number of posts the viewer may see, the same rule as their post list. Before, it counted everything.
    - Example: "1 post", but "No posts yet" for a stranger looking at a followers-only post.

**Tested**
- `php tests/run.php`: **163 passed, 0 failed**. Two new tests in `SocialCoreTest`:
  - search says how the viewer stands with each person;
  - the post count follows what the viewer can see: 3 for themselves, 2 for a follower, 1 for a stranger.
- `npm run check`: 537 texts, all translated; native check passes.
- **Emulator** (debug build). `[DEV]` data from a scratch script, removed afterwards with every file it made:
  - an account;
  - a public person who follows it and has posts and a follower;
  - a private person with a followers-only post;
  - a Walking Buddy whose co-walk post tags the account;
  - one more person.
- **English:**
  - **search:** results with Follow, Request to follow, Following and "Follows you";
  - **follow requests:** a request, then cancelled with a real tap on the confirmation; a follow from the list; each checked in the database;
  - **a public profile:** counts, "Follows you" and posts; followers → a person → Back three times, staying under Discover;
  - **following a Walking Buddy:** the Message button appears; the conversation, then its Profile button. Unfollowing them, confirmed with a real tap, made Message go away;
  - **a private profile:** the notice, the posts count shown as "–", and Request to follow, stored as `pending`. After the request was approved in the database, the followers-only post and the counts showed;
  - **your own name** on the co-walk post opened the Profile tab;
  - **Back from a profile** kept the search, with the on-screen Back and with the phone's Back button.
- **Greek:** search results and a profile with posts.
- **Found and fixed during the run:**
  - **Post count:** a profile said "1 post" above "No posts yet" after unfollowing. The server now counts only what the viewer can see.
  - **Wrong tab:** going back to an earlier screen through the trail showed it under the wrong tab. Example: profile → conversation → Profile switched to Feed.
  - **Lost search:** Back to Discover lost the search and its results.

**Not done / known gaps**
- **Not tried on the emulator:** opening a person from a walk's companions, a group walk's organizer and a challenge leaderboard. No walk, group walk or challenge was seeded. The code is the same `show('user', id)` as the screens that were tried.
- **Co-walk posts:** a tagged companion who stops following the post's owner can no longer see a followers-only co-walk post, even though it shows their walk. This is the existing visibility rule, unchanged here.
- **Search** needs 2 characters, and shows no "suggested people". Suggestions come with Discover (step 6).
- **WebView crash:** Android System WebView 147 on the emulator crashed once (SIGILL in WebView's own memory-trim code) after Home was pressed. This is not the app's code. The app needed relaunching and a new sign-in. Watch for it on real phones.
- Nothing here was tried on a real phone.

### Step 6: Discover ✅

**Done**
- **Discover** is now a hub, top to bottom:
  - Find people (step 5);
  - **"Ίσως γνωρίζεις" (People you may know):** up to 5 people, each with the reason and a Follow button that works in place. The section hides itself when there is nobody to suggest;
  - **group walks:** the next 5 you can see, "All ›" and "＋ New group walk";
  - **Walking Clubs:** 5, with "All ›";
  - **curated routes:** 3 for your city, each opening its route screen, and "On the map ›";
  - Challenges.
- **Group walks:**
  - **The list:** Upcoming (with a city filter), Mine and Past, 20 at a time with "More". Each card says where you stand: you organise it, going, waiting for approval, invited, cancelled; and for a past walk, "You organised it" or "You were there". New chat messages are counted on the card.
  - **A walk:** date, place name, people, duration, distance, pace, organiser (opens their profile) and club (opens the club).
    - The meeting point on a small map, only for the people going. The server gives its coordinates to nobody else.
    - **Join** shows the safety notice first, when the server asks for it (the organiser is not your Walking Buddy), and needs the box ticked. A walk with approval says "Ask to join", then "Waiting for approval" with Cancel request. An invitation shows "I'm coming".
    - **Chat**, **Who is going**, **Leave** (asks first), Open page and Report.
    - **After the walk:** "Thank the organiser" and the **walk album**. People who went add photos and remove their own (asks first). A walk that has happened says "Who came" and offers no Leave.
  - **The organiser:**
    - **Edit walk**: everything but the city and who sees it. The meeting point is sent only if the pin moved;
    - **Cancel walk** (asks first; everyone going is told);
    - "N requests to join ›", which opens **People and invitations**: approve or decline requests; invite people you follow or who follow you (an invitation counts as approval); remove someone (asks first).
    - Once a walk is cancelled or over, those tools go and the screen is just "Participants".
  - **New group walk:** title, description, date and time, duration, distance, pace, most people, approval, city, who sees it (everyone, your Walking Buddies, only people you invite, or the members of one of your clubs), and posting an invitation to the feed.
    - **The meeting point:** move the map until the pin is on the spot, and name the place.
    - **The walk is not created until you tick that the place is public** (a square, a park, a museum entrance), not a home.
  - **The walk chat:** like a conversation, with polling while it is open; each message shows who wrote it (tap for their profile), Delete for your own, Report for others, and photos. After it closes it says so.
- **Walking Clubs:**
  - **The list:** All or Mine, search by name (from 2 characters), a city filter, and "＋ New Walking Club".
  - **A club:** picture, description, members (opens the list), Join or Ask to join, its upcoming walks, its posts (or a notice for a private club you are not in), Leave or Cancel request (asks first; the last member is warned), Open page and Report.
  - **Members** post to the club through the post composer; staff can mark a post as an announcement ("📣 Announcement" on the card). Members also start a club walk, with the club already chosen.
  - **Admin tools:** approve or decline requests, change a role (asks first), remove a member and optionally ban them (two questions), edit the club (picture, name, description, open or private; going private asks first). Moderators manage members only.
- **The feed:**
  - a walk invitation card opens the walk and says when it was cancelled, has happened or is under way;
  - a club's name on a post opens the club.
- **Server:** `GET /users/suggested?limit=` (10 by default, at most 20). It lists, in this order:
  - people who follow you;
  - people you went on a group walk with (both going, the walk over, not cancelled or removed);
  - people followed by those you follow, most shared follows first.
  - It leaves out you, anyone you follow or asked to follow, muted and blocked people (either way) and closed accounts.
  - Each person comes with the reason, the count of shared follows, and the same follow state as search. It uses only follows and walks the viewer already takes part in.

**Tested**
- `php tests/run.php`: **164 tests**. The full run gave 163 passed and 1 failed; the failing test then passed after the fix below (7 passed, 0 failed in `HeatmapCuratedTest`). One new test in `GroupWalksTest`, covering people suggestions:
  - the order of the three reasons;
  - a pending follow request does not count;
  - the exclusions and the follow state;
  - someone you follow leaves the list;
  - a new account gets an empty list.
- `npm run check`: 671 texts, all translated; native check passes.
- **Emulator** (debug build). `[DEV]` data from a scratch script, removed afterwards with every file it made: an account, five people, three walks (open, with approval, and one that took place two hours earlier with a chat and an album photo), a public club with an announcement, and a private club the account runs, with a member and a request.
- **English:**
  - **the feed:** the invitation cards open the walk under the Feed tab;
  - **joining:** the safety notice; joining with it ticked (database: going, notice accepted); the meeting map appears after joining;
  - **chat:** sending, and a message from another person arriving by polling within 7 seconds, with their name and Report;
  - **Discover:** suggestions with all three reasons; following from a suggestion (database: accepted);
  - **a walk with approval:** Ask to join, then Cancel request with a real tap on the confirmation;
  - **the past walk:** Thank (database, and the organiser's notification); adding an album photo through Android's photo picker (database: ready, location and camera details removed); removing it with a real tap on the confirmation;
  - **creating a walk:** refused until the public place box was ticked; created with a moved pin (database: the new coordinates, 10:00 Athens stored as 08:00 UTC, and the feed invitation);
  - **as organiser:**
    - editing (most people and approval);
    - inviting two people;
    - approving one request and declining another (two requests made on the server);
    - removing an invitation and cancelling the walk, both with real taps on the confirmation.
    - The database showed each state, and the notifications for the invitations, requests, approval and cancellation.
  - **clubs:**
    - joining the public club and seeing its announcement;
    - posting to it;
    - in the private club: approving a request, making a member moderator, then removing and banning another member, all confirmed with real taps. The server then refused that person's new request;
    - editing the description, a club walk (created for the club, then listed on the club with its post), and creating a club.
- **Greek:** the feed (with the cancelled walk's card), Discover with the suggestions, the walks list and Past, the cancelled walk, a club and its members.
- **Found and fixed during the run:**
  - **A walk that had happened** said "You are going." and offered Leave. It now says "Who came", and its card says "You were there".
  - **The album** showed on upcoming and cancelled walks. It now shows once the walk has started.
  - **The Edit buttons** on a walk and a club read "Processing" in English, because they shared a Greek word with the upload status. They now say "Edit walk" and "Edit club".
  - **A cancelled walk** still offered the organiser requests, invitations and Remove, and its feed card looked like a live invitation.
  - **A test** (`HeatmapCuratedTest`) failed in the first hour of a Monday: its walk, an hour old, fell in the previous week. It now asks for the week and month around the walk's own date. Step 6 did not change that code.

**Not done / known gaps**
- **Curated routes on Discover were not seen with data:** the development database has no curated routes for Heraklion. Only the empty message was seen.
- **Not tried on the emulator:**
  - a photo in the walk chat (the same upload code as the album and conversations), and deleting a chat message;
  - a club picture;
  - the moderator's view of the members;
  - leaving a club as its last member;
  - the club name search and the Mine filter.
- **Invitations:** a person whose invitation is withdrawn keeps the invitation notification. What it opens then was not tried.
- Nothing here was tried on a real phone.

### Step 7: «Πάμε μια βόλτα;» pings ✅

**Done**
- **The Feed:**
  - a "🚶 Πάμε μια βόλτα;" shortcut next to New post;
  - an "Up for a walk?" section above the live walks, with your own open ping first, then your Walking Buddies' pings. It hides itself when there are none.
  - Each card shows who, the message, the area and city, until when, and how many said "Μέσα!" or "Ίσως".
  - On a buddy's ping you answer in place: "Μέσα!" or "Ίσως", the chosen one marked with ✓. Tapping it again takes the answer back. "Chat" appears once you have answered.
- **New ping:**
  - what you say (2–200 characters) and an optional area, with "an area, not an address" under it;
  - the city (your own by default) and how long it stays open: 1, 2 (default), 3 or 4 hours;
  - it says who sees it: only Walking Buddies, people you follow who follow you back.
  - If you already have an open ping, the screen says so and links to it. The server allows one at a time.
- **A ping's screen:**
  - the author (opens the profile), the message, area, city and until when (or Ended, Cancelled);
  - **for its author:** who answered, with "Μέσα!" or "Ίσως" (only the author sees this), and **Cancel invitation** (asks first; everyone who answered is told);
  - **for a buddy:** the answer buttons, what you said, and Report invitation;
  - **the chat**, for the author and those who answered: polling every 5 seconds while open, each message with the sender's name (opens the profile) and Report. Without an answer it says to tap "Μέσα!" or "Ίσως" first. Once the ping ends or is cancelled, the chat stops taking messages and stays readable for a day.
  - New answers and the end of the ping show up while the screen is open (every 20 seconds).
- **Settings:** "Tell me when a Walking Buddy asks “Up for a walk?”" (`allow_walk_pings`). With it off, pings still show on the Feed but send no notification.
- **Muting** someone now also hides their pings. The mute question and the Muted list say so.
- **Server:**
  - pings from people you muted stay out of `GET /pings`, and their new pings do not notify you;
  - cancelling a ping notifies everyone who answered (`ping_cancelled`, pushed; Greek and English text);
  - `GET /pings/{id}/messages` returns `meta.chat_open`, `last_id` and `poll_after_ms`.

**Tested**
- `php tests/run.php`: **165 tests: 165 passed, 0 failed**. New checks:
  - in `SocialCoreTest`, a new test for muting: the muted buddy's ping is not in the list and sends no notification; the other buddy gets both; unmuting brings it back;
  - the existing ping test now also checks the chat state before and after a cancel, the cancel notification for the person who answered, and that a cancelled ping leaves the list;
  - in `SocialApiTest`, the chat's `meta` over HTTP, open and then closed after a cancel.
- `npm run check`: 709 texts, all translated; native check passes.
- **Emulator** (debug build). `[DEV]` data from a scratch script, removed afterwards: an account, two Walking Buddies with open pings and a one-way follower.
- **English:**
  - **the Feed:** both buddies' pings; "I’m in!" on one (database: the answer, and the author's notification);
  - **answers:** changing to "Maybe", then taking it back, which closes the chat and shows the notice;
  - **chat:** a buddy's message arriving by polling within 7 seconds; sending one with the keyboard (database: stored);
  - **a new ping:** refused empty, with the error clearing on typing; sent with an area and 1 hour (database: 60 minutes, the area, the city; notifications to the two buddies only, not to the one-way follower). Opening the form again said a ping is already open, and linked to it;
  - **as author:** two answers ("Μέσα!" and "Ίσως") and a message appearing while the screen was open; cancelling with a real tap on the confirmation (database: cancelled; both who answered notified); the chat closed at once;
  - **a ping running out** while open: it turned to "Ended" with the chat closed;
  - **Report invitation** (database: the report);
  - **Settings:** turning the switch off (database), a buddy's new ping then sending no notification while still showing on the Feed, and turning it back on;
  - **muting** a buddy from their profile, which took their ping off the Feed.
- **Greek:** the Feed with a ping, a ping's screen and the new-ping form.
- **Found and fixed during the run:**
  - the chosen answer was marked only by an outline. It now has a ✓;
  - the answer line said "Going." It now says "You said “I’m in!”" or "You said “Maybe”";
  - an old error stayed on the new-ping form after typing;
  - after cancelling, the chat could take up to 5 seconds to stop taking messages;
  - the mute question said only posts are hidden.

**Not done / known gaps**
- **Notifications** for pings are stored and pushed, but there is no notifications screen yet (step 8), and tapping a push does not open the ping yet. After a ping ends it leaves the Feed, so for now its chat (readable for a day) can only be reached from a screen already open.
- **The chat** has no Delete for your own messages: the server has no route for it.
- **The area** is free text: the app asks for an area, not an address, but cannot check it.
- Nothing here was tried on a real phone.

### Step 8: Notifications ✅ (push delivery to a phone not verified: needs the owner's Firebase project)

**Done**
- **The bell:** 🔔 at the top of the Feed with the unread count (99+ above 99). It refreshes with the Feed's live-walks check, every 30 seconds while the Feed is open. Screen readers hear "Notifications, unread: N".
- **The notifications screen:** newest first, 30 at a time with "More":
  - the person's picture (or an icon when there is nobody, such as a walk reminder), what happened with their name in bold, and how long ago;
  - unread ones have a coloured edge. Opening the screen marks them all read, so the bell's count goes, and the edges stay for that visit.
  - **Each opens what it is about:**
    - a follower or an accepted request opens the person; a follow request opens Follow requests;
    - a reaction, comment or reply opens the post;
    - a club request opens the club's members, with the requests; being accepted opens the club;
    - a ping, an answer to yours or a cancelled ping opens the ping;
    - a walk request opens the walk's participants; walk invitations, approvals, reminders, changes, cancellations, thanks and the after-walk album open the walk;
    - a co-walk tag or shared location opens the Feed (where they are answered); a confirmed co-walk or a cheer opens your walk;
    - challenge invitations and completions open the challenge.
  - With none yet, it says what will show up there.
- **Push (Android):**
  - the official `@capacitor/push-notifications` plugin (9.0.2);
  - on only in builds made with the owner's Firebase file (`cityrova-app/android/app/google-services.json`, kept out of git). Gradle then sets `cityrova_push`, and `Links.config()` reports `push: true`. Without the file the app never asks Firebase for a token: the debug build used here has push off and does not crash;
  - its own "Social" channel, private on the lock screen: names and walk titles show only once the phone is unlocked;
  - the notifications screen offers "Turn on notifications" (Android 13's permission question), says how to turn them on when Android says no, and says the lock screen hides what they say and no locations are sent;
  - with permission, the phone's token is sent to `POST /devices/push-token` after signing in and at every launch;
  - **tapping a push** marks that notification read and opens what it is about, the same as the list. Direct messages open the conversation and walk chat messages the walk chat. A tap that starts the app is kept until sign-in is done. Any other type opens the notifications screen.
  - **signing out** from Settings sends the phone's token with the sign-out, and the server stops pushing to that phone.
- **Server:**
  - every push now carries `actor_id`;
  - `POST /auth/logout` removes the given `push_token`;
  - revoking all sessions (sign out everywhere, password change or reset, suspension, account deletion) removes all the account's push tokens, so a signed-out phone shows nothing.
- **iOS:** `Links.config()` reports `push: false`. Push on iOS needs an APNs key and a Firebase iOS app (iOS is on hold).

**Tested**
- `php tests/run.php`: **166 tests: 166 passed, 0 failed**. New checks:
  - `AuthFlowTest`: a new test, where signing out with the phone's token removes that phone's push token and keeps the other phone's; and in the sign-out-everywhere test, the push token is gone;
  - `GroupWalksTest`: the push names who it is about (`actor_id`).
- `npm run check`: 750 texts, all translated; native check passes.
- **Emulator** (debug build without Firebase). `[DEV]` data from a scratch script, removed afterwards. The test account received 10 real notifications from the services: two followers, a reaction and a comment on its post, a club request, a walk join request, a walk reminder, a buddy's ping, an answer to its own ping, and a follow request.
- **Greek:**
  - the bell showed 10;
  - the list showed all 10 with names, the walk's title and the reminder icon; opening it marked all read in the database;
  - each of the 10 opened the right screen: Follow requests, both pings, the walk, its participants with the request, the club's members with the request, the post (twice) and both profiles. Back returned to the list each time;
  - a new follower made on the server showed on the bell within 30 seconds, with the spoken label.
- **Push taps**, run through the same handler the plugin calls (there is no Firebase here): a buddy's ping, a new follower (which was marked read), a walk chat message, and an unknown type, which opens the notifications screen.
- **English:** the list (all texts) and the bell's label.
- **Signing out:** a test push token registered for the account was removed from the server by a real tap on Sign out in Settings.
- No crash with the push plugin installed and push off (logcat checked).
- **Found and fixed during the run:** the bell's spoken label read "1 νέες" in Greek. It now says "Ειδοποιήσεις, χωρίς ανάγνωση: 1".

**Not done / known gaps**
- **Push delivery to a phone was not verified.** It needs the owner's Firebase project:
  - `google-services.json` in `cityrova-app/android/app/`;
  - `PUSH_DRIVER=fcm`, `FCM_PROJECT_ID` and `FCM_CREDENTIALS` on the server.
  - Then the permission question, token registration, a real push in the tray, a tap from a closed app, and the lock-screen privacy all need a run on a phone.
- **Without Firebase:** the in-app list and the bell work. The server's `log` driver writes pushes to `storage/push/push.log`.
- **A password change in the app** removes this phone's push token too (all sessions are revoked). The app registers it again at the next launch.
- **Old notifications:** they are never deleted. One about something that is gone (a deleted post, a removed walk) opens that screen's "not found" message.
- **Direct messages and walk chat messages** are pushed but never stored, so they do not appear in the list. Each screen already shows what is unread.
- Nothing here was tried on a real phone.

### Step 9: Points and achievements ✅ (spec §4.8)

**Done**
- **Migration `0011_points_achievements.sql`:**
  - `points_ledger` with the spec's columns (§6.6) plus `local_day`, the Athens day the daily cap applies to. `idempotency_key` is unique: each event is written once.
  - `user_achievements` (person, code, when, the Achievement post if shared).
  - `user_privacy_settings.show_achievements`, off by default.
  - `posts.achievement_code` for Achievement posts (the post type already existed).
- **Points (`PointsService`): supportive, never a competition.** Points are earned by walking, not by posting or reacting. Only their owner sees them: there is no leaderboard and no endpoint for someone else's points.

  | Event | Points | Daily cap |
  |---|---|---|
  | A validated walk | 10, plus 2 per full km, at most 40 a walk | 80 |
  | A walk with a Walking Buddy who confirmed the tag (the walker and each buddy, once per walk) | 10 | 20 |
  | A group walk the person was going to and recorded a validated walk during (30 minutes either side) | 20 | 40 |
  | The organiser, once per group walk, when someone else earned the line above | 15 | 30 |
  | A completed challenge | 25 | 50 |

  - **Append-only:** the code only inserts. A capped event is still written, with 0 points, so it counts for achievements and is never paid later. Points earned are kept when a walk is deleted later. Rows are removed only with the account (GDPR erasure).
  - **Concurrency:** each award locks the person's row, so two awards at once cannot both fit under a cap.
  - **Where points come from:** the GPS worker after processing a walk; a buddy confirming a co-walk tag (counted once the walk is processed and valid); a group walk ending (walks processed later count too); a challenge being reached (reaching it again after a deleted walk pays nothing more).
  - Too short, suspicious or unprocessed walks, and suspended or deleted accounts, earn nothing.
- **Achievements (`AchievementService`): 11, each unlocked once and never taken back:**
  - first walk, 10 walks, 50 walks, 10 km, 50 km, 100 km, 7 days in a row (Athens days);
  - first walk with company, first group walk, first walk organised, first challenge.
  - Walk-based ones count completed, validated walks. The rest count ledger events, capped ones included.
  - A new one sends an `achievement_unlocked` notification. It is pushed with the achievement's name in the reader's language.
  - Walks recorded before this version unlock achievements when the person opens the screen, without a notice. They earn no points (points start with this version).
- **API:**
  - `GET /points`: total, today, and history newest first (cursor);
  - `GET /achievements`: every achievement with progress, unlock date, the live Achievement post, and the profile setting;
  - `POST /achievements/{code}/post`: an Achievement post with optional text and the usual visibility (default: the person's default). Once while the post exists (409 `ALREADY_SHARED`); after it is deleted it can be shared again. A locked or unknown code is 404;
  - `PATCH /profile/me/privacy` takes `show_achievements`;
  - profiles (`GET /users/{id}`) carry `achievements`: always to the owner; to others only when the owner shows them and the viewer may see the profile's content (a private profile: approved followers);
  - posts carry `achievement`.
- **Website:** a public Achievement post on a public profile page says "New achievement: …".
- **Export and deletion:** the export has `points` and `achievements`. Account deletion erases both.
- **App:**
  - **Profile → "🏅 Achievements and points"**, with "7 of 11 · 135 points" under it.
  - **The screen:**
    - the total and today's points, "Only you see your points", and "How you earn points" with the table above;
    - the 11 achievements: unlocked ones with their date and "Share in a post" or "See the post"; locked ones greyed, with a progress bar ("12.60 of 50.00 km", "6 of 7 days");
    - the "Show them on my profile" switch;
    - the points history with "More". A row opens the walk, group walk or challenge it was for; a capped one says "+0, daily limit reached".
  - **Sharing:** a sheet with a few words (optional) and who sees it, then the new post opens.
  - **Feed and posts:** an Achievement post shows the badge and its name.
  - **Someone else's profile:** "Achievements" with their badges, when they show them.
  - **Notifications:** "New achievement: 10 kilometres!" with its icon. A tap, or a tap on its push, opens the screen.

**Tested**
- `php tests/run.php`: **176 tests: 176 passed, 0 failed**. New:
  - `PointsTest` (8 tests, against the database):
    - walk points: the formula, once per walk (processing again or re-masking does not pay twice), the cap written as 0, nothing for too short, suspicious or unprocessed walks, and history paging;
    - co-walks: the walker once per walk and each buddy, whether the tag is confirmed before or after processing; the cap;
    - group walks: only people going who walked during it; not someone who left, nor a walk on another day; the organiser bonus once; a walk processed after the end;
    - challenges: paid once, also when reached again after a deleted walk;
    - achievements: unlock once with a notice, the English push "New achievement: "First walk"!", catalogue order, progress, kept after every walk is deleted, earlier walks counted on opening without a notice;
    - profiles: hidden by default; shown with the setting; a private profile only to approved followers; never points;
    - Achievement posts: once, 409, 404 for locked, unknown or someone else's, visibility, again after deletion;
    - export, account deletion, and nothing for a suspended account.
  - `PointsApiTest` (2 tests, over HTTP): the three routes, sign-in required, no route for someone else's points, the setting, the profile field, the notification, a code with SQL in it (404), and the public profile page.
  - `AccessAuditTest`: `POST /achievements/{code}/post` is allowlisted, as it looks up only the caller's own achievements.
- `npm run check`: 809 texts, all translated; native check passes.
- **Emulator** (debug build). `[DEV]` data from a scratch script, removed afterwards: walks recorded with real GPS points through the server's processing, a co-walk confirmed by a buddy, a group walk the buddy organised, a completed challenge, and the buddy's shared Achievement post.
- **English:**
  - the buddy's Achievement post in the Feed;
  - the notifications: 5 "New achievement" lines, each opening the screen;
  - the screen: 135 points, 5 of 11, the progress bars;
  - the switch saved on the server;
  - sharing "10 kilometres" with text: the post opened, and the screen then offered "See the post";
  - history rows opened the group walk, the challenge and the walk;
  - the Profile line "5 of 11 · 135 points";
  - the buddy's profile showed their 3 achievements; the stranger's showed none (they keep them hidden).
- **Greek:**
  - three more walks made on the server: the bell went to 2 within 30 seconds; "Νέο επίτευγμα: 10 βόλτες!" and "… 7 μέρες στη σειρά!";
  - the screen at 7 of 11, with the three capped walks as "+0, όριο ημέρας" and "17,72 από 50,00 km";
  - a simulated push tap opened the screen;
  - deleting the shared post brought back "Κοινοποίηση σε ανάρτηση";
  - turning the switch off saved on the server;
  - the buddy's badges.
- **Found and fixed during the run:**
  - the share link said "Sharing" (an existing text that means the noun); it is now "Share in a post";
  - "First walk you organised" read wrongly on someone else's profile; it is now "First walk organised" (Greek "Πρώτη διοργάνωση βόλτας"), in the app and in pushes;
  - the switch sat too close to the heading.
- **Found and fixed in review:** a public Achievement post without text would have shown as an empty card on the website's profile page. It now names the achievement.

**Not done / known gaps**
- **Points start with this version.** Walks recorded before it earn no points, though they count for achievements.
- **The numbers are a first proposal:** points, caps and goals live in `PointsService::RULES` and `AchievementService::CATALOG`. Changing a goal does not lock anything already unlocked.
- **Recorded on the phone:** the walks were real GPS points processed by the server, but none was recorded with the app's recorder in this run. The recorder itself was verified in Phase 4.
- **No share image:** an Achievement post has no Story Card or Open Graph image of its own.
- iOS has none of this yet (on hold).

### Step 10: Close the phase ✅

**Access audit** (`tests/Http/AccessAuditTest.php`)
- The audit now counts 218 routes (161 API, 30 admin). Phase 9 added `/users/suggested`, `/points`, `/achievements` and `/achievements/{code}/post`.
- The share route moved from the allowlist into the cross-user matrix: B and the blocked C try to share A's "first walk" and get 404. The matrix now has 90 calls; 21 routes stay allowlisted.
- The fingerprint now also covers A's points ledger, achievements and privacy settings: 29 tables, all unchanged after the matrix.
- Positive checks:
  - A's audit walk earns an achievement.
  - `/points` shows each person only their own.
  - A's achievements stay off A's profile while hidden, and no profile carries points.
  - People suggestions never offer A to C, whom A blocked. A control proves the check can fail: B and C both follow X, who follows A; B is offered A, C is not.

**Security review** (`docs/SECURITY_AUDIT.md`, now "updated in Phases 8 and 9")
- **Fixed, high:** the post composer inserted a club's name into the page without escaping. A club named with HTML would have run script in a member's app. It is escaped now. A sweep of every `${…}` in the app's templates found no other raw server text.
- **Hardened:** push payload ids count only as whole positive numbers.
- **Rate limits reviewed:** posts and Achievement posts, reactions, comments, follows and the public username check all have limits.
- The outdated follow-up "comments have no Report button" is gone (step 4 added it). A new follow-up: nothing lints the app's templates for unescaped values.

**Play** (`docs/PLAY_RELEASE.md`)
- Version 0.9.0: `versionCode 9`, `package.json` and the app's `VERSION`.
- The Data safety table now spells out:
  - comments: who sees them, who can delete them, and that anyone else can report them;
  - ping messages: Walking Buddies only;
  - the push token: when it is removed, and what a push carries.
- In-app account deletion and the fuller Report and Block lists are written in.
- The release build compiles and minifies with R8: 1.8 MB, unsigned. No release keystore was used.

**Phase acceptance run** (emulator, debug build, English)
- A brand-new account went through the done-when list with no website step, apart from opening the confirmation link in the email:
  - **Sign up:** sign-up in the app, with the live "Available." username check. Then "Check your email", the link, and sign-in. The new account starts private.
  - **Privacy zone:** a Home zone set from "My location" in the Safety Center.
  - **People:** found Niki by username in Discover and followed her.
  - **Posts:** a heart and a comment on her post, then a followers-only post of their own.
  - **Group walks and clubs:** joined Niki's group walk after the safety notice; the exact meeting point appeared only then. Joined Kostas's club, then created a club walk from it.
  - **Follow request and ping:** approved Niki's follow request from its notification, then sent a ping to Walking Buddies.
  - **Notifications:** Niki's reaction, comment and "I'm in!" arrived as notifications. The comment one opened the post.
  - **Walks:** two walks recorded with the app's own recorder.
    - The first, fed at 29 km/h, was marked "Suspicious speed" and earned nothing.
    - The second, at walking pace (510 m), earned 10 points, "First walk" and its notification. Its line was cut at the Home zone and at both ends.
- **Greek:** the changed recorder labels checked with a temporary user.
- All `[DEV]` data was removed afterwards (0 test users left), and the app follows the device language again.

**Found and fixed during the run**
- **Page wider than the phone:** the composer's hidden photo input took the full width (a general form rule overrode its 1 px). The page grew to 515 px on a 411 px phone, so it zoomed out and taps missed. File inputs are now left out of that rule, and the photo picker keeps its input inside. This fixes every screen with a photo picker.
- **"Paused" on the pause button:** in English the button read "Paused", because the state and the action shared one Greek word. It is now "⏸ Pause" and "▶ Resume" (Greek "⏸ Παύση", "▶ Συνέχεια"); the state still says "Paused".
- **GPS counter label:** the recorder's GPS counter was labelled "points", which now clashes with Phase 9's points. It reads "GPS fixes" (Greek "σημεία GPS").
- **Pace rounding:** pace could read "11′60″". It now rounds first, so it reads "12′00″".

**Checks**
- `npm run check`: 810 texts, all translated; native check passes.
- Full server suite: 176 passed, 0 failed. `AccessAuditTest` (4 tests) carries the new checks.

**Not done / known gaps** (for the phase)
- **Google sign-in** is written but has never run. It needs the owner's OAuth client ids.
- **Push delivery** to a phone is not verified. It needs the owner's Firebase project. The in-app list and a simulated push tap were verified.
- **Search** matches the start of a username or of a word in the name. "niki" finds "Νίκη" only when typed in Greek. (Fixed in Phase 10 step 1.)
- **Real devices:** everything above ran on the emulator. The real-device runs in `GPS_DEVICE_MATRIX.md` and the Play submission are the owner's steps.
- **iOS** has none of Phase 9 (on hold).

## Phase 10: Open gaps, then launch preparation ✅ server tested; Android debug and release builds verified on the emulator; the Play launch waits for the owner's accounts and a real-phone run

**Why:** the spec's roadmap ends at Phase 8, and Phase 9 came from an audit of the app. Phases 7–9 left a list of "not done" items that need no outside account. The Play launch is blocked on the owner's accounts (upload key, Firebase, Google OAuth), but everything around them can be prepared. By the owner's decision (2026-12-07), Phase 10 closes the gaps first and then prepares the launch.

**Plan.** Each step ends with `npm run check`, the server tests and an emulator run in Greek and English. Server changes come with migrations and tests first.

*Part A: open gaps*

1. **People search the way people type.**
   - "niki" and "nikh" find "Νίκη"; "Νικη" finds "Νίκη" (accents and case ignored); a search also matches a word inside a username (after `_`, `.` or a digit).
   - A normalised search key per profile, kept up to date on every profile change and backfilled by a migration. Latin spellings come from a Greeklish transliteration table.
   - Blocking, privacy and the 2-character minimum stay as they are.
2. **Your own words, editable.**
   - Editing your own comment (a server route, an "edited" mark, the app's comment menu). Only the author can edit; the post's author can still delete.
   - Deleting your own message in a ping chat (a server route and the app), as the walk chat and direct messages already allow.
3. **Notifications and account housekeeping.**
   - Housekeeping deletes read notifications after 90 days and unread ones after 180.
   - A notification about something that is gone (a withdrawn invitation, a deleted post, a removed walk) opens a clear message instead of a bare "not found".
   - Account deletion states the grace period and the exact date before the person confirms, not only after.
4. **App polish and an escaping check.**
   - Icons in the tab bar, with the text labels kept.
   - `npm run check` fails when an app template inserts a server text field without `esc()` (the kind of bug found in Phase 9 step 10).

*Part B: launch preparation*

5. **Production server kit.**
   - `deploy/`: web server config (Apache and nginx), PHP-FPM settings, the worker and housekeeping as systemd services or cron, log rotation.
   - Backups: a nightly database and storage backup script, and a tested restore into a scratch database.
   - A step-by-step server guide from an empty VPS to `preflight` passing.
6. **Owner switch-on guide.**
   - The exact steps, and what goes where, for the upload key and Play App Signing, the Firebase project (push), and the Google OAuth clients (sign-in).
   - `preflight` reports which of them are configured and which are missing.
7. **Store listing.**
   - Greek and English texts within Play's limits.
   - Phone screenshots from a `[DEV]` set on the emulator, a 1024×500 feature graphic and a 512×512 icon.
8. **One real-phone test sheet.**
   - The device matrix (`GPS_DEVICE_MATRIX.md`) and every "not tried on a real phone" item from Phases 7–9 in one run sheet, with pass and fail columns.
9. **Close the phase:** update the access audit for any new routes, the security audit, the Play notes and this file.

**Owner steps for this phase:** none to start. Steps 6 and 8 end in instructions for the owner: creating the accounts, then running the sheet on a phone.

**Done when:**
- the gaps above are closed and verified on the emulator in Greek and English;
- someone with the owner's accounts can go from an empty server to an internal-testing upload by following the docs alone, with every step that needs no account already done.

### Step 1: People search the way people type ✅

**Server**
- **New table:** migration `0012_people_search.sql` adds `user_search_terms`, one row per search word of a profile. Its key `(term, user_id)` serves the search, and the rows go with the profile (foreign key).
- **The search words:** `PeopleSearch` (`src/Modules/Social/PeopleSearch.php`) builds them.
  - It takes every word of the display name, and the username both whole and split at `_`, `.` and digits.
  - Each word is lower-cased, with accents removed and final ς as σ.
  - A Greek word also gets its Latin spellings, the standard one and the common Greeklish ones (η as i or h, ω as o or w, θ as th or 8, χ as ch, x or h, μπ as mp or b, ου as ou or u…). They are capped at 32 per word.
- **Kept current:** `UserService::create` and `updateProfile` rebuild a profile's words whenever the name or username changes, and leave them alone otherwise.
- **PHP migrations:** the Migrator now also runs `.php` migrations, in the same name order as the SQL files. Each one returns a callable. `0013_people_search_backfill.php` fills the table for every existing profile. `PeopleSearch::rebuildAll()` does the same after a change to the spellings.
- **The search** (`GraphService::search`, `GET /users/search`):
  - Each word of the query must start one of the person's words, so "nik" finds Νίκη and Νίκος, and "νικος παπ" finds Νίκος Παπαδάκης.
  - A Greek query also looks for its standard Latin spelling: "Γιάννης" finds "Giannis".
  - A leading "@" is ignored, and `_` and `.` stay inside a query word, so a whole username matches itself.
  - Order: the exact username first, then people with a word that is exactly the first query word (Μαρία before Μαριάννα), then by username.
  - Unchanged: blocks either way, active accounts only, at least 2 characters.
- **Tests:**
  - new `tests/Integration/PeopleSearchTest.php` (6 tests): spellings, accents and capitals, words inside usernames, Latin from Greek, the order, renames, blocks, the words removed with the profile, and `rebuildAll`;
  - `SocialCoreTest` now renames people through `UserService`, so it also covers the update;
  - `ReleaseUnitTest` lists `$match` and `$exactIn` as reviewed SQL fragments.

**App:** no change was needed: the search field already sends what is typed, without a leading "@".

**Emulator** (debug build; `[DEV]` people made through `UserService`, removed afterwards)
- **English, typed on the keyboard:**
  - "niki" and "nikh" found Νίκη Σταυράκη;
  - "giannis" found Giannis Kritikos;
  - "babin" and "xrist" found Χρήστος Μπαμπινιώτης;
  - "8eod" found Ελένη Θεοδώρου.
- **Greek queries** (set in the field with the same input event as typing; adb cannot type Greek):
  - "nik" found Νίκη and Νίκος;
  - "Γιάννης" found Giannis Kritikos;
  - "ΝΙΚΗ" found Νίκη;
  - "νικος παπ" found Νίκος Παπαδάκης;
  - "θεοδ" found Ελένη Θεοδώρου.
- **Greek interface:** "nik" listed both with "Ακολούθησε"; "kwst" showed "Δεν βρέθηκε κανείς." (nobody of that name existed).
- **Afterwards:** no test users and no search words without a profile.

**Checks**
- `npm run check`: unchanged (810 texts).
- Full server suite: 182 passed, 0 failed (176 before, plus the 6 new search tests).

**Not done / known gaps**
- **Not ranked by closeness:** results are matched, not ranked by how close the people are (followed by people you follow, same city…). People you may know stay on Discover.
- **Spellings without Greek letters:** a Latin name is found only by its own spelling. "Nikos" written in Latin letters is found by "nikos" and by "Νίκος" (its standard spelling), not by "nikh" or other Greeklish forms.
- **Raw SQL renames are not indexed:** a name changed by SQL outside `UserService` (development scripts only) is not searchable until `PeopleSearch::rebuildAll()` runs.
- Nothing here was tried on a real phone.

### Step 2: Your own words, editable ✅

**Server**
- **Migration `0014_edits_and_report_evidence.sql`:**
  - `comments.edited_at`;
  - `user_reports.content_snapshot`, a copy of the reported text (up to 2,000 characters).
- **Editing a comment:** `PATCH /comments/{id}` (`PostService::editComment`).
  - Only the author can edit, and only while they can still see the post. A deleted or removed comment cannot be edited. Anyone else, the post's author included, gets 404.
  - Same checks as a new comment (1–1,000 characters). Limited to 60 edits in 10 minutes.
  - Saving the same text changes nothing. A real change sets `edited_at`. It notifies no one.
  - Comments now carry `edited_at` and `can_edit`. The post's author keeps `can_delete`.
- **Deleting a ping chat message:** `DELETE /pings/{id}/messages/{messageId}` (`PingService::deleteMessage`).
  - Only the sender can delete, while the chat can still be read (until a day after the invitation ends). Anyone else gets 404, or 403 for a buddy who has not answered the invitation.
  - The text is wiped and the message leaves the chat for everyone.
  - `GET /pings/{id}/messages?after_id=` now also returns `deleted_ids`: messages up to `after_id` that their sender has deleted, so an open chat can remove them.
- **Report evidence:** before this, moderators saw only the current text, so editing or deleting reported words afterwards hid them.
  - `ReportService::create` now keeps a copy of the reported text.
  - The moderation page shows it, under «Το κείμενο άλλαξε ή διαγράφηκε μετά την αναφορά. Όπως ήταν τότε:», when it differs from the current text.
  - Account deletion clears the copies of the person's words.
- **Also changed:**
  - the data export includes `edited_at` for comments;
  - a new language entry, `pings.message_not_found`, in Greek and English.
- **Tests:**
  - New `tests/Integration/OwnWordsTest.php` (3 tests):
    - only the author edits; the post's author cannot edit but still deletes;
    - "edited", the same text, empty and too long, no notification;
    - no editing after a block or a delete;
    - the report copy survives an edit and is cleared with the account;
    - only the sender deletes a ping message; it is gone for everyone and in a report's copy; `deleted_ids`; nothing after the read window.
  - `SocialApiTest` checks both routes over HTTP. It also checks the moderation page shows a reported comment both as reported and as it is now.
  - `AccessAuditTest`: the cross-user matrix gains both routes (92 calls), and the ping chat fingerprint now includes the message text.

**App**
- **Comments:** your own comment has «Αλλαγή» / "Edit".
  - It opens the text in place with «Αποθήκευση» and «Άκυρο».
  - Saving redraws the comment with «επεξεργάστηκε» / "edited" next to its time.
  - An empty text shows «Γράψε ένα σχόλιο».
  - («Επεξεργασία» already means "Processing" in the app, for photos, so the button uses «Αλλαγή».)
- **Ping chat:** your own messages have «Διαγραφή».
  - It asks «Να διαγραφεί το μήνυμα για όλους;» and removes the message.
  - A message another person deletes disappears from an open chat at its next refresh (every 5 seconds).

**Emulator** (debug build; a `[DEV]` user and buddy with a post, comments and a ping chat, removed afterwards)
- **English:**
  - Edit opened the comment with the keyboard; the added text was saved; "edited" showed. Cancel restored the comment.
  - In the ping chat, Delete showed only on my message and Report on the buddy's.
  - A message the buddy wrote and then deleted (through the server) left my open chat within one refresh.
  - My own delete asked "Delete the message for everyone?" and removed it, and the server wiped the text.
- **Greek:**
  - The same comment edit showed «Αλλαγή», «Αποθήκευση», «Άκυρο» and «επεξεργάστηκε». Saving an empty text showed «Γράψε ένα σχόλιο».
  - A message sent in Greek was deleted after «Να διαγραφεί το μήνυμα για όλους;».
  - After the app was reopened, the messages deleted earlier stayed gone.
- **Afterwards:** no `[DEV]` users left; the language was set back to the phone's.

**Checks**
- `npm run check`: i18n ok, 812 texts.
- Full server suite: 185 passed, 0 failed (182 before, plus the 3 new tests).

**Not done / known gaps**
- **No edit history:** an edited comment shows only that it changed, not what it said before. Only a report keeps the earlier text, for moderators.
- **Posts:** a report on a post now also keeps its text; post editing itself is unchanged.
- **Placeholder in ping chats:** a deleted ping message disappears. Direct messages show «Το μήνυμα διαγράφηκε» in its place instead.
- Nothing here was tried on a real phone.

### Step 3: Notifications and account housekeeping ✅

**Server**
- **Old notifications are deleted:** `NotificationService::housekeeping()` runs with the worker's housekeeping.
  - Read notifications go 90 days after they arrived; unread ones after 180 days (`KEEP_READ_DAYS`, `KEEP_UNREAD_DAYS`).
  - It deletes in batches of 5,000 until nothing old is left, so a large backlog never holds the table for long.
  - Migration `0015_notification_retention.sql` adds an index on `notifications.created_at` for it.
  - The privacy policy (Greek and English, section 6) now says how long notifications are kept.
- **The deletion date before confirming:**
  - `GET /profile/me` now carries `deletion_grace_days` and `deletion_date_if_requested` (the UTC date a deletion asked for now would happen on). Both come from `AccountDeletionService::graceDays()` and `dateIfRequestedNow()`, the same values `schedule()` uses.
  - The web confirmation page (`/account-deletion/confirm`) now says "…after 14 days, on 21/12/2026" before the button, not only after.
- **Tests:**
  - New `tests/Integration/HousekeepingNotesTest.php` (3 tests): which notifications go and which stay (read at 89 and 91 days, unread at 179 and 181), the unread count after, a backlog deleted in small batches within one sweep, and that the date stated is the date `schedule()` then sets.
  - `AuthFlowTest` checks the web confirmation page states the date.
  - `ReleaseUnitTest` lists `$tooOld` (fixed age conditions built from the two constants) as a reviewed SQL fragment.

**App**
- **Notifications about something gone:** tapping a notification first checks that what it is about can still be opened.
  - When the answer is 403 or 404, the notification stays in the list, dimmed, with a sentence under it instead of opening a screen with a bare "not found". For example «Αυτή η ανάρτηση δεν υπάρχει πια: διαγράφηκε ή δεν μπορείς πια να τη δεις.» or «Αυτή η πρόσκληση για βόλτα δεν υπάρχει πια.»
  - There is a sentence for posts, walk invitations, walks, group walks, clubs, challenges, conversations and people.
  - Any other failure (no connection) opens the screen as before, which shows its own error.
  - A tapped push about something gone opens the notification list with the same sentence on top.
- **Account deletion:** the confirmation sheet now says «…θα διαγραφούν οριστικά σε 14 ημέρες, στις 21 Δεκεμβρίου 2026» (the date in bold) before the password is asked for.

**Emulator** (debug build; a `[DEV]` user with three notifications from a `[DEV]` buddy: a follow, a comment on a post since deleted, a walk invitation since removed by moderation; removed afterwards)
- **English:**
  - The invitation and the comment notifications stayed in the list, dimmed, with "This walk invitation is no longer here." and "This post is no longer here: it was deleted, or you can no longer see it."
  - The follow notification opened the buddy's profile as before.
  - The delete sheet said "…permanently deleted in 14 days, on 21 December 2026"; it was cancelled.
- **Greek:** the same two sentences in Greek, and the sheet said «…σε 14 ημέρες, στις 21 Δεκεμβρίου 2026».
- **Afterwards:** no `[DEV]` users left; the language was set back to the phone's.

**Checks**
- `npm run check`: i18n ok, 820 texts.
- Full server suite: 188 passed, 0 failed (185 before, plus the 3 new tests).

**Not done / known gaps**
- **One extra request per tap:** the check before opening asks the server once, so a notification opens a little later on a slow connection.
- **Push taps not tried:** the push path uses the same check, but push needs the owner's Firebase project, so it was not tried.
- **Retention is not configurable:** 90 and 180 days are constants, not settings.
- Nothing here was tried on a real phone.

### Step 4: App polish and an escaping check ✅

**App: tab bar icons**
- Each tab now has a line icon above its label: Feed (posts one under another), Discover (a compass), Walk (two footprints), Map (a folded map) and Profile (a person). They are inline SVG in `index.html` in the text colour, so there are no image files and they follow the selected state.
- **Walk**, the main action, has its icon in a bougainvillea disc that rises out of the bar. When it is selected, the disc gets a white ring.
- The labels stay. A label too long for its column is cut with "…", though none is in Greek or English.
- The bar is taller than before, so its height is now one value (`--tabs-h`). The page's bottom space and the chat composer's resting place are measured from it.

**App: the escaping check**
- New `scripts/escape-check.mjs`, run by `npm run check` between the language and native checks.
- It reads every `${…}` in the template strings of `www/*.js`, skipping strings, comments and regular expressions, and following templates inside templates.
- It fails when a `${…}` uses a server text field (`name`, `display_name`, `username`, `body`, `text`, `title`, `description`, `caption`, `bio`, `message`, `area_label`, `meeting_point_label`, the `*_url` fields and others) or `name()`/`cityName()` outside `esc()`, `encodeURIComponent()` or `avatar()` (which escapes what it inserts).
- A field that is only tested (`m.caption ? … : ''`, `a.slug === b`, `!u.bio`) never reaches the page and is not flagged. A line that is safe for another reason says why in an `esc-check:` comment. There is one: `linkHead()` escapes the route title itself.
- Before scanning, it checks itself against samples it must catch (the Phase 9 club-name bug, nested templates, `||` fallbacks, URLs in `src`) and samples it must leave alone.
- **Result on the app:** 1,573 template values, nothing unescaped. Undoing the Phase 9 fix (`esc(club.name)` back to `club.name`) makes it fail on that line.

**Emulator** (debug build; a `[DEV]` user and buddy with posts and a 12-message conversation, removed afterwards)
- **English:**
  - the Feed showed all five icons, Feed selected;
  - in a full conversation, the message box sat 30 px above the bar and clear of the Walk disc.
- **Greek:**
  - no label was cut off, «Ανακάλυψη» included;
  - the selected Walk tab showed its ring and underline;
  - the map ended above the bar.
- **Afterwards:** no `[DEV]` users left; the language was set back to the phone's.

**Checks**
- `npm run check`: i18n ok (820 texts), escape ok (1,573 template values), native ok.
- Full server suite: 188 passed, 0 failed (no server change in this step).

**Not done / known gaps**
- **What the check cannot see:**
  - server text passed into `tr()` placeholders, or built into HTML inside a helper function and returned, is not followed;
  - a server text field outside its list (a new field name) is not known to it.
  Both still rely on review.
- **Icons only on Android so far:** the iOS app shares `www/`, so it gets the same icons once it is built, but iOS has not been compiled (see `IOS_RELEASE.md`).
- Nothing here was tried on a real phone.

### Step 5: Production server kit ✅ (the backup scripts and the Apache config tested here; the rest waits for the first Ubuntu install)

**`deploy/`: the server's config files**, for Ubuntu 24.04. Repository at `/srv/cityrova`, user `cityrova`, domain `cityrova.gr`.
- **nginx** (`deploy/nginx/cityrova.conf`):
  - port 80 answers only Let's Encrypt and moves everything else to `https://cityrova.gr`; `www` moves too;
  - TLS 1.2 and 1.3 only;
  - uploads up to 13 MB (a 10 MB photo and its form);
  - dotfiles refused, `/assets/` served from disk with a week's cache;
  - every other path goes to `index.php`, the only PHP file that runs.
  - `cityrova-bootstrap.conf` is the HTTP-only site used once, before the certificate exists.
- **Apache** (`deploy/apache/cityrova.conf`): the same, as an alternative. It uses `public/.htaccess` and hands `index.php` to PHP-FPM; `CGIPassAuth` passes the bearer token through.
- **PHP** (`deploy/php/`):
  - a pool of its own running as `cityrova` (up to 20 processes, a 60-second limit, a slow-request log after 5 seconds, errors to `storage/logs/php-error.log`, never on screen);
  - an ini file: no PHP version header, UTC, opcache.
- **systemd** (`deploy/systemd/`):
  - `cityrova-worker.service` (restarts on failure, finishes its job on stop, read-only except `storage/`). The worker runs the five-minute housekeeping itself, so there is no cron.
  - The nightly backup: `cityrova-backup.service` and `.timer`, at 03:30 and at the next boot if one was missed.
  - Log cleanup: `cityrova-logs.service` and `.timer`. Daily app logs go after 30 days, and `php-error.log` is emptied past 50 MB.
- `.gitattributes` keeps Unix line endings for `deploy/` and `*.sh`, also in a Windows checkout.

**Backups**
- **`deploy/backup.sh`** makes `/var/backups/cityrova/<UTC time>/`:
  - the database (`mariadb-dump --single-transaction`: consistent, without locking the site);
  - the uploaded photos;
  - `tables.tsv`, `manifest.txt` and `SHA256SUMS`.
  - A backup counts only after its dump loads into a scratch database, which gives each table's row count. A failure renames the folder `-FAILED` and exits non-zero.
  - Folders older than 14 days are deleted.
  - Root-only files; `.env` and the Firebase key are left out.
- **`deploy/restore.sh`:**
  - `--check` loads a backup into a scratch database and compares every table, the newest migration and the photo count with the record;
  - `--into DATABASE` and `--photos DIR` restore for real, and refuse a target that is not empty.
  - Every mode checks the archives' checksums first.

**`deploy/update.sh`**
- In order, stopping at the first failure:
  1. fetch (nothing new: stop);
  2. backup;
  3. `git pull --ff-only`;
  4. `preflight`, before anything touches the database;
  5. migrations;
  6. reload PHP-FPM and restart the worker;
  7. the health check.
- On a failure it says how to go back. At the end it lists installed config files older than the repository's copies.
- The checkout belongs to root, so the site cannot rewrite its own code. Git runs as root and the PHP commands as `cityrova`.

**`docs/SERVER_GUIDE.md`**
- **Steps 1–9**, from an empty server to `preflight`:
  1. DNS;
  2. system and firewall;
  3. packages, with a check of the ten PHP extensions;
  4. the code and who owns what;
  5. the database;
  6. `.env` (every production value), PHP-FPM, migrations and the first admin;
  7. the certificate and the site (nginx; Apache as an alternative);
  8. the worker and timers;
  9. preflight, the health check and four checks from outside.
- **Backups:** off-site copies, stressed, with a pulled and a pushed way, encrypted and in the EU; a monthly restore test.
- **Also covered:** restoring onto a new server, updating, and where each log is.
- **It says plainly what was tested and what was not.** It also warns that OpenStreetMap's own tile server is not for an app's traffic (`MAP_TILE_URL`).
- `cityrova-backend/README.md` now points to it. `bin/console.php` lists `preflight` in its help.

**Tested here** (Windows, XAMPP: MariaDB 10.4, Apache 2.4.58, the dev database with 58 tables, 10,407 rows and 82 photos)
- **Backup:**
  - took 8 seconds and recorded 58 tables, 10,407 rows, 82 photos and migration `0015`;
  - every table's count matched the live database.
- **`restore.sh --check`:** passed.
- **`--into` a new database:**
  - `CHECKSUM TABLE` matched the live database on all 58 tables;
  - `--into` the same, now full, database was refused.
- **`--photos`:** all 82 files byte-identical to the originals; a second run was refused.
- **Failure cases:**
  - one changed byte in `db.sql.gz` failed the checksum;
  - one changed count in `tables.tsv` failed the comparison and named the table;
  - a dump of a missing database left a `-FAILED` folder and a non-zero exit;
  - a 20-day-old folder was pruned.
  - No scratch database was left behind.
- **Apache:** `httpd -t` passed. The site, run on spare ports with the paths swapped for local ones:
  - http moved to https and kept the query;
  - the Let's Encrypt file was served;
  - `www` moved to the bare domain;
  - an asset was served with its cache header;
  - `index.php` was handed to the FastCGI proxy (no socket on Windows to finish it).
  - **Found and fixed:** `.env` under `public/` was served. Now `.env`, `.htaccess` and other `.php` files get 403.
- **`update.sh`,** on a clone of the repository behind `main`, with `systemctl` replaced by a stub:
  - with development settings it stopped at preflight, said the database had not changed, gave the way back, and never touched the services;
  - with production settings it went through backup, pull, "Ready for production", "Nothing to migrate", reload and restart (the stub recorded both), and a health check against the XAMPP site;
  - a second run said "nothing to do";
  - a broken health URL failed with the way back.
- **Checks:** `npm run check` ok (no app change); full server suite 188 passed, 0 failed.

**Not done / known gaps**
- **Not run on Linux:** the nginx, PHP-FPM and systemd files and the guide's commands (no Linux machine here; WSL and Docker were not installed). The first Ubuntu install is their test, and the guide asks for corrections.
- **Backups are on the same server until the owner sets up the off-site copy.** The guide shows how but cannot do it.
- **Map tiles:** the default tile server must be replaced before launch (a provider and its key: the owner's choice).
- No emulator run: nothing in the app changed.

### Step 6: Owner switch-on guide and the account report ✅ (the reports tested here; the console steps wait for the owner's accounts)

**`docs/OWNER_SWITCH_ON.md`**
- **What goes where,** for each thing only the owner can do:
  1. the upload key and Play App Signing (making the key, `keystore.properties`, the first upload, the fingerprints from Play Console into `ANDROID_SHA256_FINGERPRINTS`);
  2. mail (SMTP and the SPF, DKIM and DMARC records);
  3. Firebase push (Analytics off, `google-services.json` into the app, the service-account key to `/etc/cityrova/fcm.json` and deleted from the download folder, the project id);
  4. Google sign-in (consent screen with the legal page URLs, the web client shared by the app and the server, Android clients for the app signing and upload keys' SHA-1).
- An "at a glance" table: where each value comes from, where it goes, and whether it is a secret.
- Each part ends with what both reports should show, and how to try it on a phone. It says what the reports cannot see.
- `SERVER_GUIDE.md`, `PLAY_RELEASE.md` and `SECURITY_AUDIT.md` point to it. `PLAY_RELEASE.md` no longer describes the worker as two queues under cron.

**`preflight`: "Your accounts"** (`Preflight::run`, `bin/console.php`)
- **Two parts in the output:** "Server" (this server's settings, as before) and "Your accounts". In the second, each account is `set`, `missing` or `wrong`, with a reason:
  - Play app signing;
  - mail;
  - Firebase push;
  - Google sign-in;
  - Apple Universal Links.
- **Wrong always fails.** Missing fails only where the launch needs it: the Play key and mail. Push, Google sign-in and Apple are optional, and missing is a warning.
- **New checks:**
  - **Mail:** `SMTP_HOST` must be set with `MAIL_DRIVER=smtp`.
  - **Google sign-in:** each id in `GOOGLE_CLIENT_IDS` must look like `…apps.googleusercontent.com`.
  - **Firebase push**, when it is on: `FCM_PROJECT_ID` must be a project id, and `FCM_CREDENTIALS` must be a readable service-account key whose private key loads, for that same project. Before, an existing file of any kind passed.
- **`Preflight::serviceAccount()`** reports only the file's state and project id, never its contents.

**`npm run release-check`** (new `cityrova-app/scripts/release-check.mjs`): the build computer's side.
- **Upload key:** `keystore.properties` complete, the keystore present, and the alias opening with the password. `keytool` gets the password through the environment, never on the command line, and the script never prints it.
- **Firebase:** `google-services.json` is JSON and names `gr.cityrova.app`.
- **Google sign-in:** `cityrovaGoogleClientId`, looked up like Gradle does (the environment, `~/.gradle`, `android/gradle.properties`) and well-formed.
- **What it prints:** the upload key's SHA-256 and SHA-1, the Firebase project id and the client id, which the server must match. It exits 1 when the release cannot be signed or something is wrong.

**Tested**
- **Unit tests (3 new or updated):**
  - every account in every state: 21 cases, including a key for another Firebase project, an empty project id, a malformed client id and an SMTP driver without a host;
  - the development defaults: every account missing, none wrong, exactly two failing;
  - `serviceAccount()` against real files: no path, no file, not JSON, another kind of Google key, no private key, a broken key, and a good one with a freshly made RSA key.
  - Turning off the project comparison in the code made the test fail, as it should.
- **`preflight` on the XAMPP copy:** "Server" and "Your accounts" printed, all five accounts `missing`, exit 1.
- **`release-check` on this computer:** all three `missing`, the upload key blocking, exit 1.
- **`release-check` on a copy of the android folder** with a throwaway test key (2 days, deleted afterwards):
  - everything `set`, the fingerprints read from the key, exit 0;
  - a wrong password, another package and a malformed id: all three `wrong`;
  - empty password fields and a file that is not JSON: `wrong`; a client id from the environment: `set`;
  - a missing keystore: `wrong`.
  - The password never appeared in the output.
- **Checks:** `npm run check` ok; full server suite 190 passed, 0 failed.
- **No emulator run:** the app's screens did not change.

**Not done / known gaps**
- **None of the console steps were tried:** there are no accounts yet. The menu paths are as of December 2026, and the guide asks for corrections.
- **What neither report can see:** the Android OAuth clients, whether the consent screen is published, and real push delivery. Only a phone shows those (step 8).

### Step 7: Store listing ✅ (ready to paste into Play Console; uploading it is the owner's step)

**Texts** (`cityrova-app/fastlane/metadata/android/{el-GR,en-US}/`, the layout `fastlane supply` reads)
- **Title:** «CITYROVA: Βόλτες με παρέα» (25 of 30) and "CITYROVA: Walks with company" (28).
- **Short description:** 80 and 79 of 80.
- **Full description:** about 2,200 and 2,000 of 4,000. It covers recording walks privately, sharing a route without its start and end, «Πάμε μια βόλτα;» pings, group walks, clubs, the city map and the Safety Center.
- **"What's new":** `changelogs/9.txt`, for versionCode 9.
- **Honest by construction:**
  - The texts use the app's own words ("Up for a walk?", "I'm in!").
  - They do not promise Google sign-in, which works only once the owner switches it on. The public home page does still say "sign in with your Google account in one tap"; that line becomes true at switch-on.
  - They say that background location is used only while recording a walk the user started.

**Graphics**
- **Store icon and feature graphic:** drawn from `cityrova-app/store-art/icon.html` and `feature.html` (the site's mark on navy, with the tagline in each language) by `npm run store-art` (`scripts/store-art.mjs`, headless Edge or Chrome).
  - The icon is a 512×512 32-bit PNG.
  - The feature graphic is a 1024×500 24-bit PNG.
  - The script writes PNGs itself (no image library), and drops the alpha channel the emulator's screenshots carry.
- **Six phone screenshots per language,** 1080×1920:
  1. the feed with a ping and a live walk;
  2. a group walk;
  3. Discover;
  4. the city map;
  5. a walk with its private and shareable line;
  6. a club.
- **How the screenshots were taken:**
  - On the emulator, with a debug build, the size set to 1080×1920 (Play's 2:1 limit) and demo mode for a clean status bar.
  - The emulator was set to an evening time zone with a 24-hour clock, so the times on screen agree.
  - Data came from the `[DEV]` set (the owner's choice: hidden marker). Names and texts on screen look real, while every account has an `e2e-…@cityrova.test` email and the bio `[DEV] store screenshot account`.
  - No screen showing that bio was used.
  - The set was removed afterwards: 0 test users left, and the city map was rebuilt. The emulator's size, time zone, clock format and language were restored.

**The app's own icon** (it was Capacitor's placeholder until now)
- **Launcher:** an adaptive icon with the mark on navy (vector, `mipmap-anydpi-v26`, min SDK 26), plus a monochrome layer for Android 13 themed icons. The placeholder PNGs are deleted.
- **Splash:** navy with the mark, through the Android 12+ splash screen and a layer-list for older versions.
- **Notifications:** a white status-bar mark (`ic_stat_cityrova`), tinted bougainvillea, set as Firebase's default notification icon and colour.
- **Checked on the emulator:** the splash, and App info shows the round navy icon with the mark.

**Map tile seams fixed** (found while taking the screenshots)
- **The problem:** at screen densities such as 2.625, Leaflet's tiles left hairline white seams between them.
- **The fix:** `outline: 1px solid transparent; mix-blend-mode: plus-lighter` on the tiles, in the app (`app.css`) and on the website (`site.css`). Each half alone was tried and left a faint seam.
- **Checked:** seams gone on the emulator in both map views, in the rebuilt app.

**`npm run check` now includes `scripts/store-check.mjs`.** For each language it checks:
- **Texts:** the lengths, the changelog for the current versionCode, LF line endings, and no `[DEV]` marker.
- **Images:**
  - the icon is 512×512 with alpha;
  - the feature graphic is 1024×500 without alpha;
  - there are 2–8 screenshots, each side 320–3840 px, at most 2:1, without alpha, and within Play's file-size limits.
- It caught the emulator's alpha channel on all 12 screenshots before `store-art` flattened them. The flattened shots are pixel-identical to the originals.

**Docs:** the store listing section of `PLAY_RELEASE.md` now points to the fastlane folder. It lists what each file holds and how to redraw the art and retake the screenshots.

**Tested**
- `npm run check` ok, including the store check; full server suite 190 passed, 0 failed.
- The debug build was installed and walked through on the emulator in Greek and English, for all twelve screenshots.
- The release build compiles and minifies with R8 after the icon resources changed.
- The XAMPP copy is deployed, and the site serves the seam fix.

**Not done / known gaps**
- **Nothing is uploaded to Play:** there is no developer account yet.
- **The launcher icon is not seen in a launcher.** App info shows it, but a launcher home screen or app drawer does not (the emulator's gestures do not open the drawer).
- **Not tried on a real phone:** the themed (monochrome) icon and the notification icon. Both go on the step 8 sheet.
- **The Google sign-in claim on the home page** stays until switch-on.

### Step 8: One real-phone test sheet ✅ (the sheet is written; running it is the owner's step, on a phone)

**`docs/PHONE_TEST_SHEET.md`**: everything still to try on a real Android phone, in one pass.
- **What it gathers:**
  - the twelve recorder cases of `GPS_DEVICE_MATRIX.md`;
  - every "not tried on a real phone" item from Phases 4–10;
  - the phone checks at the end of each part of `OWNER_SWITCH_ON.md`.
- **Layout:** a header for the phone, Android version, build and server, then 56 rows: 53 tests, and three notes on what to do when something fails or at the end. Each row says what to do and what should happen, with Pass, Fail and Notes columns. The sections are:
  - **A, install and first launch:** the launcher icon, the themed icon, the splash, the language, the sign-up and reset emails opened on the phone;
  - **B, Google sign-in:** a new account, signing in again, an existing email account, deleting a Google-only account, and what error 10 means;
  - **C, the recorder:** G1–G11 in order, plus the maker's battery settings;
  - **D, walk extras:** Moments with the camera, the Story Card share sheet, cheers, co-walks, sharing where you walk;
  - **E, push:** the permission, the status-bar icon, lock-screen privacy, a tap from a closed app, a tap on something deleted, a ping, an invitation and a cheer, a password reset removing the token, and where to look when nothing arrives;
  - **F, photos and social screens:** the profile photo picker, camera posts, chat photos and deleting a message, club pictures, the meeting point, report and block, editing a comment, Greeklish search;
  - **M, maps:** the tile seams and mobile data;
  - **H, stability and account:** the WebView crash seen on the emulator, the largest font size, the data export, signing out everywhere, deleting the account;
  - **L, links:** App Link verification, each link type, and the install referrer.
- **What each row needs:** the sheet says which sections need the Play install (Google sign-in, App Links and the referrer check the signature), and which need the owner's accounts switched on. It also says what the second account is for.
- **After the run:** how the results go into the matrix's Results table (C1–C12 and L1–L3 are G1–G12).
- **Several phones:** the matrix still asks for a phone from each maker group before the production track. Each one needs section C; the rest needs only one phone.
- **Linked from:** `PLAY_RELEASE.md` (release tracks), `OWNER_SWITCH_ON.md` (after all four), `GPS_DEVICE_MATRIX.md` and `SECURITY_AUDIT.md`.

**Each row checked against the app.** Writing the expected results from the code, not from memory, corrected several first drafts:
- data export and account deletion are in the Safety Center, not Settings;
- the app shows no version number;
- a Google sign-in with an existing account's email links to that account;
- a Story Card is shared through Android's share sheet, not saved by the app;
- co-walking needs Walking Buddies.

**Found and fixed: the push button said "Unmute" in English.**
- **The bug:** the notifications screen's «Ενεργοποίηση ειδοποιήσεων» (turn on notifications) used the same Greek text as unmuting a conversation, so English showed "Unmute".
- **The fix:** the push card now has its own text, «Άνοιξε τις ειδοποιήσεις» / "Turn on notifications". The conversation keeps "Unmute".
- **Checked:** the translation check passes, and both English texts resolve. The card itself appears only in a build with Firebase, so it was not seen on the emulator.

**Found, not changed (for the owner to decide):**
- **No change-password screen in the app.** The API has one (`POST /profile/me/password`), and the website has only "forgot password". A signed-in person changes the password by resetting it.
- **Lock-screen privacy depends on the phone's own setting.** Push notifications use a channel marked private, which hides their text on a secure lock screen. But when the person chose "show sensitive content", Android shows it. The app's sentence «Στην κλειδωμένη οθόνη δεν φαίνεται το περιεχόμενο» may then be too strong. Row E3 records what the phone does.

**Tested**
- `npm run check` ok; full server suite 190 passed, 0 failed.
- **No emulator run:** the sheet is for a phone. The only app change is one text, shown only with Firebase.

**Not done / known gaps**
- **Nothing on the sheet has been run:** that needs a phone, and for most sections the owner's accounts.
- **iPhone:** not on this sheet. `IOS_RELEASE.md` has its own cases for when the iOS app is built.

### Step 9: Close the phase ✅

**Access audit** (`tests/Http/AccessAuditTest.php`)
- The audit now counts 220 routes (163 API, 30 admin). Phase 10 added two:
  - `PATCH /comments/{id}`;
  - `DELETE /pings/{id}/messages/{messageId}`.
- Step 2 put both into the cross-user matrix: B and the blocked C try to edit A's comment and delete A's ping message, and get 403 or 404. The matrix now has 92 calls; 21 routes stay allowlisted.
- The fingerprint of A's 29 tables already covers both: it reads every column of A's comments, `edited_at` included, and the text and deletion mark of A's ping messages. Both are unchanged after the matrix.
- No other route was added in Phase 10; the audit would fail on an uncovered one.

**Security review** (`docs/SECURITY_AUDIT.md`, now "updated in Phases 8, 9 and 10")
- **People search:** what is searchable (name and username words only, never the email or bio), who is found (active accounts only, never across a block either way), when the words are rewritten and deleted, and the limits that keep a long query cheap.
- **The Phase 9 follow-up** about unescaped templates is marked partly closed: `escape-check.mjs` repeats the sweep on every check, and what it cannot follow is stated.
- **New follow-ups:**
  - the lock-screen sentence, which may overstate what Android hides (row E3 of the phone sheet);
  - the app has no change-password screen.
  - Google sign-in and push now point to their rows on the phone sheet.
- The earlier Phase 10 steps had already added the comment and ping-message rules, notification retention, report evidence, the server kit, `preflight` and `release-check`.

**Play** (`docs/PLAY_RELEASE.md`, new section 8)
- **Version:** the first upload is still `versionCode 9`, "0.9.0", since nothing has gone to Play. A version bump needs a changelog in both languages, or the check fails.
- **What changed for Play:** the listing, the icons, and the new features. No new data types; the Data safety table now notes edited comments, deleted ping messages and the report copy.
- **What is ready for the owner,** and what is still theirs: the accounts, the console forms, the phone run, closed testing, and a map tile provider.
- **Release build:** it compiles and minifies with R8, now 1.6 MB (was 1.8 MB) since the placeholder PNG icons became vectors.

**Docs followed end to end**
- A link check over the root, `cityrova-backend/README.md` and `docs/`: every link resolves, and every repository path they name exists.
- The only paths that don't exist yet are the owner's own files, which the docs say to create (`keystore.properties`, `google-services.json`).
- **The chain:**
  1. `SERVER_GUIDE.md` (empty server to `preflight`);
  2. `OWNER_SWITCH_ON.md` (the four accounts);
  3. `PLAY_RELEASE.md` (bundle, console, listing, tracks);
  4. `PHONE_TEST_SHEET.md`.

**Phase acceptance run** (emulator, debug build, Greek then English, with a `[DEV]` set)
- **Search:** "nikh", "stavrak" and «Νικη» find Νίκη Σταυράκη; "zzqx" finds no one.
- **Editing a comment:** Eleni's comment was edited from its "Αλλαγή" / "Edit" button. It shows the new text and «επεξεργάστηκε» / "edited".
- **A ping chat:** answered Niki's ping with «Μέσα!», sent a message, then deleted it after the confirmation («Να διαγραφεί το μήνυμα για όλους;»). The chat was empty again, and the server row's text was wiped and marked deleted.
- **Account deletion:** before the password is asked for, the Safety Center states "in 14 days, on 22 December 2026", in Greek and English. Cancelled; all accounts stayed active.
- **Tab bar icons, the map seam fix and the store screens** were seen in step 7's screenshot run on the same build.
- **Not run again:** the notification whose subject is gone (verified in step 3).
- All `[DEV]` data was removed afterwards (0 test users left), and the app follows the device language again.

**Checks**
- `npm run check`: 821 texts, all translated; escape, native and store checks pass.
- Full server suite: 190 passed, 0 failed.
- The XAMPP copy is deployed.

**Done-when, checked**
- **The gaps are closed:** search, own words, notifications and housekeeping, tab icons and the escape check. Each was verified on the emulator in Greek and English, at its step and again in this run.
- **From an empty server to an internal-testing upload:** every step that needs no account is done, and each that needs one has its instructions and a report that says set, missing or wrong. Following the docs on a real server is the owner's first use of them (the Linux files have not run here).

**Not done / known gaps** (for the phase)
- **The owner's steps:** the accounts (upload key, mail, Firebase, Google OAuth), the server install, the Play Console forms, the phone run and closed testing.
- **Never run here:**
  - Google sign-in;
  - push delivery to a phone;
  - the Linux server files;
  - anything on a real phone.
- **Found, for the owner to decide:**
  - an in-app change-password screen;
  - the lock-screen wording;
  - a map tile provider before launch.
- **iOS** has none of Phases 9 and 10 (on hold).

## After Phase 10: a new public home page ✅ (seen in a browser at desktop and phone widths; not yet on a real phone)

The owner asked for a playful, colourful home page for a young audience, with real people holding phones, the app's screens shown as pictures, and much more about what the app does.

**Design: "sticker book"** (`public/assets/css/home.css`, loaded only on the home page)
- Loud colour panels with big rounded corners: lemon, sea, blush, harbour navy and bougainvillea. Photos, phones, buttons and questions carry a 3px navy outline and a hard offset shadow, like stickers.
- **The hero** asks «Πάμε μια βόλτα;» / "Up for a walk?" and a pink «Μέσα!» / "I'm in!" sticker answers it. The bougainvillea route draws itself behind the photo once, on load. It comes back, dotted, in the download panel.
- **Reduced motion** is respected: the route is simply there, and nothing pops in.
- **Font:** Commissioner (SIL OFL), now self-hosted in `public/assets/fonts/` with its licence. It is a variable font: weight 400–900 and the "flair" axis, used at 100 for headings. The `@font-face` rules are in `site.css`, so every page now uses it. Before this, the font was named but never loaded.
- **Shared rules stay shared:** the Play button, chips, avatars and feed cards stay in `site.css` for the public pages. Every home-only rule moved to `home.css`. The Cities and Safety pages were checked afterwards.

**Pictures**
- **Six stock photos** from Pexels (free licence), chosen by the owner, stored in `public/assets/img/people/`:
  - 640 and 1200 px WebP;
  - re-encoded, so there is no EXIF.
- **The licence says the people in them must not seem to endorse the app.** So:
  - every app screen sits in its own phone frame next to a photo, never in someone's hand;
  - the page says the photos are from Pexels and the people in them are not CITYROVA users.
- **The app screens** are the Play listing screenshots at 540 × 960 WebP, in `public/assets/img/screens/{el,en}/`. The Greek page shows the Greek app and the English page the English one.
- **Helpers:** `src/Web/Views/site/_home_media.php` writes the `<img>` tags (srcset, width and height, lazy loading below the hero) and the route SVG.

**What the page says now** (Greek and English, checked against the code)
- **The hero.**
- **The eight moment vibes,** with the app's own names.
- **How a walk happens, in four steps:** the ping, «Μέσα!», walking with Live Cheers, then the co-walk post with a shared album. A short note explains Walking Buddies.
- **Group walks and Walking Clubs:**
  - the meeting point is shown only to people going;
  - the chat closes 48 h after the walk;
  - anyone can start a club, open or private.
- **Recording a walk:** it stays private until «Δημοσίευση στη ροή» / "Post to the feed". Also Moments, the Story Card, points, achievements and challenges.
- **The city map and Discover:**
  - the map follows the k ≥ 5 and 24 h rules;
  - a link to the Cities page.
- **Privacy:** six points.
- **Six questions before you download:**
  - Android 8.0 or newer (minSdk 26);
  - no iPhone app yet;
  - 18+;
  - the languages;
  - deleting your account.
- **The download panel.**

**Corrections along the way**
- **Google sign-in:** the old download text said you could sign in with Google "in one tap". That has not been switched on, so the claim is gone.
- **The walk button:** both the page and the Play listing now use its exact label. The English listing said "Publish"; the button says "Post to the feed". The Greek listing now says «Δημοσίευση στη ροή».
- **Messages:** the page does not say only buddies can message you. Each person picks who can message them.

**Checks**
- Desktop (1280) and phone (375) widths, in Greek and English, with no sideways scrolling on the phone. The QR codes hide on touch screens, as before.
- `npm run check` passes, store check included.
- Full server suite: 190 passed, 0 failed. This includes "no Greek text on the English home page".
- The XAMPP copy is deployed.

**Not done**
- Not looked at on a real phone or in Chrome for Android. Checked only in Edge and the app's browser pane with a phone-sized window.

## After Phase 10: all of Europe, country then city, and a richer site menu ✅ (checked in the browser and on the Android emulator; not yet on a real phone)

The owner decided that CITYROVA is for all of Europe, not only Greece: the user picks a country, then a city. The owner also asked for a richer top menu and more pages.

**Owner's decisions:** the countries of the EU and the EEA, Switzerland and the UK (32 countries); the city list from GeoNames; Greek and English only for now; four new pages: How it works, Help, About + Contact, For organisers.

**Countries and cities**
- `migrations/0016_countries.sql`: a `countries` table (code, Greek and English name, active flag). `cities` gets `geoname_id`, `population`, a country index and a foreign key to `countries`.
- `migrations/0017_seed_europe_cities.sql`: 1,151 cities in 32 countries, made by `bin/geonames-cities.php` from GeoNames `cities15000.txt` (CC BY 4.0, credited on the Cities pages). It keeps places of 50,000+ people (15,000+ in Greece and Cyprus) and every capital; it drops city districts and London boroughs, and merges places within 8 km of a bigger city. The 10 launch cities keep their ids and slugs. About 500 cities have no Greek name in GeoNames, so the Greek app shows their Latin name.
- **API:** `GET /countries`, `GET /cities?country=XX` (largest first; a bad code → 422), and `GET /cities/{id}` (one active city, so a picker can open on the right country). All three are public reference data, listed in the access audit.

**Time zones:** the hard-coded Europe/Athens is gone where it matters. Points days and streaks use the walker's city time zone; challenges use their city's; group walk times on the site and in share images use the walk's city. `CityService::zone()` falls back to Europe/Athens only when there is no city.

**At 1,151 cities:** the heatmap rebuild and status only look at cities with walks; finding a walk's city uses a bounding box first; the sitemap lists only cities with featured routes or a published map; the admin city lists are grouped by country.

**The app** (`cityrova-app/www`): one shared country → city picker (`loadCityOptions(select, selected)` in `app.js`) for sign-up (email and Google), Edit profile, new group walk, new club, "Up for a walk?" and the group walk and club list filters. It opens on the chosen city's country, else the user's own city's, else the phone's region (else Greece for a Greek phone, else "Choose a country"). The map has its own Country and City lists; a new country opens on its largest city.

**The website**
- **Cities** (`/explore`) shows the featured cities, then every country; `/explore/country/{code}` lists that country's cities. A missing city → write to support. GeoNames is credited.
- **Language:** a visitor whose browser asks for neither Greek nor English now gets English (it was Greek). `x-default` points to the English page.
- **Menu:** How it works · Cities · For organisers · Safety · Help · About, an EN/ΕΛ switch and the download button. The current page is marked. Under 1,080 px a "Menu" button folds the links away (Escape closes it); without JavaScript the links simply wrap.
- **Footer:** three columns (The app, Support, CITYROVA) and "All over Europe".
- **New pages** (Greek and English, checked against the code's real rules): `/how-it-works`, `/organisers` (group walk limits: 15 minutes to 90 days ahead, 2–200 places, four visibilities, approvals; club roles), `/help` (16 questions), `/about` (with contact). They are in the sitemap. The home page questions gained "Which countries is it in?".
- **Legal pages:** privacy now names the user's own EU/EEA data protection authority, the UK ICO and the Swiss FDPIC; the terms keep the consumer protection of the user's own country. The privacy version was not changed.

**Checks**
- Full server suite: 191 passed, 0 failed (a new test covers countries, a country's cities, one city, the country pages and the four new pages, with no Greek text on their English versions).
- `npm run check` passes.
- Browser: the new pages, the menu at desktop width and the folded menu at a narrow width.
- Android emulator (debug build): sign-up opens on "Choose a country" for an en-US phone, Germany lists 174 cities with Berlin first; Edit profile opens on Greece / Heraklion and saves Portugal / Lisbon; then new group walk, new club, the club filter and "Up for a walk?" all open on Portugal / Lisbon; the map switches to Germany / Berlin. The [DEV] test data was removed afterwards (0 test users left).
- The XAMPP copy is deployed.

**Not done**
- "Find my city" from the phone's location was not built.
- Admin challenge times are still typed in Greek time.
- Not looked at on a real phone.

## After Phase 10: the new logo, "Two paths, one walk" ✅ (checked in the browser, in the share images and on the Android emulator; not yet on a real phone)

The owner asked for a catchier, cleverer logo and a new app icon. Out of six drawn concepts, the owner chose "Two paths, one walk", then asked for the full logo to carry "Walk. Discover. Connect." under the name.

**The mark:** two paths (pink and lemon on dark backgrounds, pink and sea on light ones) leave two homes, meet, and go on side by side. It is the Y of CITYROVA, and Y is also "yes", the app's "I'm in!". A small gap keeps the two lanes two people. While building it, the drawn concept turned out to read as an upside-down Y at small sizes, so the homes are now at the top and the shared path runs down.

**Master files** (`cityrova-backend/public/assets/img/brand/`): `icon.svg` (on its navy tile; also the favicon), `mark-on-light.svg`, `mark-on-dark.svg`, `mark-mono.svg`, and the full logo as `logo-on-light.png` and `logo-on-dark.png` (1600 × 560, see-through, drawn from `cityrova-app/store-art/logo.html` by `npm run store-art`).

**Where it is now**
- **Website:** the header and footer show the full logo (`brand_lockup()` in `src/helpers.php`; `brand_mark()` and `brand_wordmark()` too); the tagline spreads to the wordmark's width and stays at 11 px or more on a phone. The Android banner and the favicon use the new icon.
- **Share images:** the wordmark with the new Y and the tagline under it (`OgImageService::drawMark()`, drawn with GD). `VERSION` went to 3, so every cached share image is drawn again; the two default images were redrawn.
- **Android:** the adaptive icon (navy background, the mark inside the 66 dp safe circle), the one-colour themed icon, and the splash screen. The app's own screens show the full logo above their content.
- **Google Play:** the 512 px icon and both feature graphics (the mark drawn large, the full logo, the line).
- `scripts/store-art.mjs` now renders with a see-through background where a page draws nothing.

**Checks**
- Full server suite: 191 passed, 0 failed. `npm run check` passes.
- Browser: header and footer at desktop width and at 375 px (no sideways scrolling).
- Emulator (debug build): the splash screen and the sign-in screen show the new mark and logo. The launcher's app drawer could not be opened by remote swipe, so the home-screen icon itself was not seen there.

**Not done**
- The Play listing screenshots still show the old wordmark inside the app; take new ones before uploading (`docs/PLAY_RELEASE.md`).
- Not looked at on a real phone.

## After Phase 10: every public page in the home page's playful style ✅ (checked in the browser at desktop and phone widths; not yet on a real phone)

**Why:** the home page had the colourful "sticker book" look, but every other page was plain text in a narrow column. Every public page except the home page now uses that same style.

**Shared pieces**
- **`public/assets/css/playful.css`:** taken out of `home.css` so both use the same pieces: panels, photo and phone frames, stickers, the route line, the questions and the pink download panel. Pages use it by adding the body class `fun`; the home page is `home fun`.
- **`public/assets/css/pages.css`:** the extra pieces the other pages need:
  - page headers;
  - the How it works route;
  - cards, the group-walk "ticket" and big numbers;
  - Help's question groups;
  - the "Where to next?" cards;
  - the legal paper sheet;
  - the Cities, form, error and shared-page styles.
- **`PageController::playful()`:** gives a page its body class and stylesheets. The Cities pages, the shared profile, club, walk and route pages, the account deletion and password pages, and the error page all use it.
- **`site/_download.php` and `site/_more_pages.php`:** the closing "Get the app" panel and the "Where to next?" links. `_home_media.php` now also has `$playIcon`.
- **A bug fixed on the home page too:** sticker text was white on a white sticker when it sat on a sea, navy or pink panel.

**The pages** (both languages; the wording that was already checked is unchanged, only laid out again)
- **How it works:** a lemon header, then the seven steps as stops along a dotted pink route, each with an app screen or a photo, then the privacy panel.
- **For organisers:**
  - who it is for, as cards;
  - a "ticket" with the five settings of a group walk;
  - big numbers: 15′–90 days, 2–200 places, 4 ways to choose who sees it, 48 h of chat;
  - what happens on the day;
  - Walking Clubs.
- **Help:** topic chips, and the same 16 questions in four coloured groups, ending with a "Still stuck?" card that gives the support email.
- **About:** the logo drawn large and animated, with "Walk. Discover. Connect." around it; why we made it; what we care about; contact.
- **Safety Center:** now one of the playful pages, not a legal page. It has an "In danger, call 112" band and sections on location, people, meeting new people and your data.
- **Cities:**
  - the index: a header with 32 countries and 1,151 cities, and the map and Discover screens;
  - a country: a header with a big country-code badge;
  - a city: a header, and the map in a framed card;
  - countries and cities are shown as outlined cards and chips.
- **Privacy and Terms:** a coloured header holding the title, summary and version, then the text on a paper sheet with a sticky index. The text itself is unchanged.
- **Delete account, Forgot and Reset password, Email check:** a card on a pink page.
- **Error pages:** a big code, the message, and links to home, Cities and Help.
- **Shared profile, club, group walk and route pages:** the card on the left is a coloured sticker; posts, places, maps and moments have ink outlines.

**New app screenshots** (`public/assets/img/screens/{el,en}/`, 540×960 WebP)
- `7_points` (achievements and points), `8_ping` ("Up for a walk?"), `9_newwalk` (a new group walk) and `10_safety` (the Safety Center, with a home zone).
- How they were taken:
  - on the emulator with the `[DEV]` set (`emu_store.php`) and a test privacy zone;
  - at 1080×1920, in demo mode with a 24-hour clock;
  - the Greek set with the app's language set to Greek.
- Afterwards the set was removed (0 test users left) and the emulator was restored: its size, demo mode, clock format and the app's language.

**Checks**
- Full server suite: 191 passed, 0 failed. The English-page test now also covers `/safety`, `/explore`, `/privacy` and `/terms` (no Greek text, menu entry marked). `npm run check` passes.
- Browser at 1400 px:
  - all the pages above, in English;
  - the shared profile, club, walk and route pages, with the `[DEV]` set seeded for the check and then removed.
- Browser at 375 px:
  - How it works, About, Safety, Organisers, Help, the Cities index and a country page, Privacy and Terms;
  - no sideways scrolling. A table on Privacy caused it and was fixed.

**Not done**
- Every page reuses the same six Pexels photos. (Done in the next section.)
- The shared pages and the forms were looked at in English at desktop width only.
- Not looked at on a real phone.

## After Phase 10: more photos, so each page has its own

**What changed**
- 11 more Pexels photos (free licence), downloaded with the owner's OK. They were stored as WebP at 1200 and 640 px with the camera data removed, in `public/assets/img/people/`. The Pexels IDs are 1072841, 1615815, 5560606, 6126480, 6147393, 8121793, 8972326, 15141438, 18999129, 28134946 and 32846940.
- The home page keeps the owner's six photos. The other pages no longer reuse them:
  - **How it works:** the hero, the "Buddies" step and the "Keep the moment" step;
  - **Organisers:** a new hero photo, and the three "Who it is for" tiles each get a photo (new `.tile--photo` style in `pages.css`);
  - **Help:** a new hero photo;
  - **About:** a new photo by the sea, with a small round second photo on its corner (`.snap--mini`);
  - **Safety:** a busy public square for "When you meet new people".
- Every photo has its own alt text in English and in Greek.
- The licence rule still holds: app screens stay in their own phone frames, and the credit line "Photos from Pexels. The people in them are not CITYROVA users" is unchanged.

**Checks**
- Full server suite: 191 passed, 0 failed. `npm run check` passes.
- Full-page shots at 1440 px of How it works, Organisers, Help, About and Safety.
- Browser at 375 px: the same five pages in English and Greek, with no sideways scrolling.

**Not done**
- The Cities pages, Privacy, Terms and the error page still have no people photos.
- Not looked at on a real phone.

## After Phase 10: photos on the Cities pages

**What changed**
- 10 more Pexels photos (free licence), downloaded with the owner's OK and stored as 1200 and 640 px WebP files with the camera data removed. The Pexels IDs are 1187520, 4557303, 5838858, 6382981, 12384636, 13546166, 17837422, 20068460, 20158423 and 34593699.
- **Cities index:** a new "Every city walks its own way" strip with four photos, one each for the seafront, old towns, the park and the snow (`.walk-strip`).
- **Country and city pages:** the hero shows a walking photo. The country badge sits on the country page's photo; on a city page the photo has a "Your next walk" sticker. The photo comes from a pool of six through `$placePhoto()` in `site/_home_media.php`, using a crc32 of the country code or city slug, so a place always shows the same photo.
- The photos are generic and do not show the place named on the page. All three pages now say so: "Photos from Pexels, for illustration: they may not show this place, and the people in them are not CITYROVA users."
- The alt texts and labels are in English and Greek (`explore.strip_*`, `explore.photo_*`, `explore.photo_note`, `explore.hero_walk_here`).

**Checks**
- Full server suite: 191 passed, 0 failed. `npm run check` passes.
- Desktop shots at 1440 px: the index, Greece and Heraklion.
- Browser at 375 px: the index in English and Greek, Greece, Germany and Heraklion, with no sideways scrolling.
- A bug found and fixed: the country page's grid rule (`:has()`, higher specificity) beat the phone rule and squeezed the text into a narrow column on phones.

**Not done**
- Privacy and Terms still have no people photos. (They got one in a later section.)
- Not looked at on a real phone.

## After Phase 10: a photo on the error page

**What changed**
- The error page (`errors/generic.php`, used for 404 and the other errors) is now two columns. On the left: the code, the message and the three links. On the right: an arched photo of three people on a hill above the sea with a "🧭 Wrong turn?" sticker.
- It reuses Pexels photo 4557303 from the Cities pages, so nothing new was downloaded. A credit under it says: "Photo from Pexels. The people in it are not CITYROVA users." It sits on a light box so the dashed trail behind it does not cross the text.
- New strings in English and Greek: `site.error_sticker` and `site.error_credit`.

**Checks**
- Full server suite: 191 passed, 0 failed. `npm run check` passes.
- `/no-such-page` still answers 404. Checked at 1440 px in English and at 375 px in Greek, with no sideways scrolling.

## After Phase 10: photos on Privacy and Terms, and a new top menu

**Privacy and Terms**
- The header of both pages is now two columns. On the left: the title, the lede and the version sticker. On the right: an arched walking photo of people seen from behind, with the page's emoji tile (🔒 or 📜) stuck on its corner.
  - Privacy reuses Pexels 5838858 and Terms reuses 17837422, both from the Cities pool, so nothing new was downloaded.
  - A credit sits under each photo. The key `site.error_credit` was renamed to `site.photo_credit_one`, and the error page uses it too.
- Any other page using `pages/legal.php` keeps the old text-only header.

**Top menu (every public page)**
- A full-width white bar (3px ink outline, hard shadow) that stays at the top as you scroll. `scroll-padding-top` keeps anchor links clear of it.
- On wide screens the logo is on the left, the links are centred, and the language button and "Get the app" are on the right.
- A bigger logo and bigger, bolder link text (`--step-0`).
- Each link has an emoji: 👟 How it works, 🗺️ Cities, 📣 Organisers, 🛡️ Safety, 💬 Help, 💗 About.
  - On hover, a link becomes a coloured pill with an outline and shadow. The current page keeps its pill, slightly tilted.
- The language button is a tilted round sticker. "Get the app" is a pink button with the Google Play triangle.
- Fitting it all on one line:
  - the menu now folds behind the Menu button up to 1240px (it was 1080px);
  - in Greek, whose labels are longer, it folds up to 1400px;
  - the emoji are hidden up to 1460px in English and up to 1720px in Greek.

**Checks**
- Full server suite: 191 passed, 0 failed. `npm run check` passes.
- Privacy and Terms at 1440 px, and at 375 px in English and Greek, with no sideways scrolling. The error page credit was checked after the key rename.
- The menu was measured at 1250, 1410, 1460, 1470 and 1730 px in both languages to confirm a single line or the folded menu. It was also checked open and closed at 375 px, and staying at the top while scrolling.

**Not done**
- Not looked at on a real phone.

## After Phase 10: a playful footer

**What changed**
- The footer on every public page is now a navy panel with the same big rounded corners and side gaps as the colour panels.
- It uses the light-on-dark logo (`brand_lockup('dark')`), bigger.
- A tilted lemon sticker says "👋 See you on the walk!" / "👋 Τα λέμε στη βόλτα!" (`site.footer_wave`).
- The three column headings are coloured sticker pills: 👟 The app (lemon), 💬 Support (mint), 💗 CITYROVA (blush).
- The links are white and bigger, and turn lemon with a wavy underline on hover. Keyboard focus shows a lemon outline. The language link has a 🌐.
- The divider above the copyright line is a little route: pink dashes with a white start dot and a lemon finish dot.
- The support email can only break before the "@" (a `<wbr>`), so on phones it no longer splits mid-word.

**Checks**
- Full server suite: 191 passed, 0 failed. `npm run check` passes.
- Looked at on About at 1440 px in English and at 375 px in Greek, with no sideways scrolling.
- A first version drew the dashed route across the footer. It ran through the links and the copyright line, so it was replaced by the route-style divider.

## After Phase 10: playful form pages

**What changed**
- The five form pages each sit on their own colour panel:
  - Forgot password: lemon, 🔑;
  - New password: mint, 🔐;
  - Email check: sky, 💌 (or 🔗 when the link is not valid);
  - Delete account and its confirm page: blush, 🗑️.
- The white form card sits on the left with an ink shadow. The body is no longer pink behind it.
- On the right, the new partial `site/_form_stage.php` draws a big tilted emoji tile. Under it is "How it goes" (`web.steps_title`): the real steps of the task in an ordered list, with the current step marked (`aria-current="step"`) and a "📍 You are here" sticker:
  - password reset: write your email, open the link (1 hour), choose a new password;
  - deletion: write your email, open the link (24 hours) and confirm, deactivated at once and deleted after the grace days.
  - The marker follows the page's state. After sending, it moves to step 2. When a link is no longer valid, it goes back to step 1.
- On phones the card comes first. The emoji tile sits on the card's corner and the steps follow below.
- New strings in English and Greek: `web.steps_*`, `web.step_here`. The forms themselves (fields, CSRF, actions) are unchanged.

**Checks**
- Full server suite: 191 passed, 0 failed, including the web account-deletion, verify-email and password-reset tests. `npm run check` passes.
- All five pages at 1440 px, with the expired-link states for the reset, email-check and deletion-confirm pages. Delete account in Greek and Forgot password in English at 375 px, with no sideways scrolling.
- The email-check page with a bad token answers 400, as it did before.

## After Phase 10: playful shared pages (profile, club, walk, route)

**What changed**
- The four pages people share from the app each sit on their own colour panel:
  - a profile (`/@username`): lemon;
  - a club (`/clubs/{slug}`): mint;
  - a group walk (`/walks/{slug}`): blush;
  - a route (`/r/{slug}`), and the team's curated route at the same address: sky.
- The card turns white with an ink outline and a coloured shadow, so it stands off the panel. On wide screens the card and the feed are centred.
- Two tilted fact stickers sit on each card: one on the top corner, one hanging off the bottom edge. They come from the page's real data:
  - profile: 📍 the city (when set), 👟 "Walked on CITYROVA";
  - club: 👥 the member count, 🔓 "Open club" or 🔒 "Members only";
  - walk: 🚶 "Group walk", plus 🔴 "Happening now" while live, or 🎟️ the spots left when the walk is upcoming and not full;
  - route: 🗺️ the km and ⏱️ the time. The curated route shows the km and ⛰️ the difficulty.
- The stickers repeat facts the page already states in text, so they are `aria-hidden` (partial `public/_stickers.php`).
- The feed headings become white pill stickers.
- An empty feed shows a dashed card with a tilted emoji tile (partial `public/_empty.php`): 👟 no posts yet, 💬 a club with no posts, 🔒 a closed club.
- The walk's stops and places, and the route's numbers, become white outlined cards and tiles on the panel.
- Each page now ends with the pink download panel and QR code. Its Google Play link carries the page's own install referrer: the controller passes `playUrl` and `qrSvg` through a new `PublicProfileController::app()`.
- On phones the card stays the stickers' anchor (`position: relative` instead of sticky).
- New strings in English and Greek: `public.sticker_*`. Visibility rules, data and the app buttons are unchanged.

**Checks**
- Full server suite: 191 passed, 0 failed. `npm run check` passes.
- With [DEV] seed data:
  - all four pages at 1440 px in English, and the walk page in Greek;
  - all four pages at 375 px in Greek, with no sideways scrolling (scrollWidth 375).
- There is no team curated route in the local database, so its template was rendered once from the CLI with a throwaway array. It showed the stickers, panel and download block without errors.
- The seed data was removed afterwards: `emu_store.php clean` reports 0 test users. The test route that had been published is gone.

## After Phase 10: playful city explore pages

**What changed**
- The heroes were already playful. The list panels under them were white; now each has its own colour:
  - `/explore`: the countries on mint;
  - `/explore/country/{code}`: the cities on sky;
  - `/explore/{city}`: the map and the curated routes on mint.
- The section headings become white pill stickers, each with an emoji: ⭐ cities with routes and a map, 🌍 pick a country, 🏙️ all cities, 🗺️ curated routes.
- The cards and chips lean slightly and straighten on hover:
  - country cards and featured city cards lean a little either way;
  - the city chips take turns in white, lemon, blush and mint, with a small tilt and an ink shadow.
- "Can't find your city?" becomes a white card with a tilted 💌 tile. The email breaks only before the @. The credits under it use ink for contrast on the colour.
- A city with no curated routes shows the friendly empty card (🧭) instead of a grey line.
- Each of the three pages now ends with the pink download panel and QR code:
  - the city page's Google Play link keeps its city install referrer;
  - the index and country pages use the plain Play link.
  - New `ExploreController::app()`.
- Fixed "1 cities" for one-city countries (Iceland, Liechtenstein, Luxembourg, Malta). New string `explore.cities_one`: "1 city" / "1 πόλη".

**Checks**
- Full server suite: 191 passed, 0 failed. `npm run check` passes.
- All three pages at 1440 px. All three at 375 px in Greek, with no sideways scrolling (scrollWidth 375). The Leaflet map still loads on the city page.
- No city in the local database has curated routes or a published city map, so the featured lists don't appear locally. The index and country templates were rendered once from the CLI with a throwaway list: both featured cards, the 💌 card and the download panel rendered without errors.

## After Phase 10: playful Help and About pages

**What changed**
- Help: the four question groups each become their own colour card on the white panel: Getting started (blush), Walks (mint), People (lemon), Your account (sky).
  - Each card has an ink outline and shadow.
  - Each heading has a big white emoji tile that leans one way or the other.
  - The questions inside get a plain ink shadow, so they read on any colour.
  - The heading column stays in view below the sticky top bar on wide screens (`top: 7.5rem`). Below 820px the heading sits above the questions.
- About: "Why we made it" moves to a sky panel and "Contact" to a mint panel, so the page has no white sections left.
- The mail cards ("Still stuck?" on Help, "Contact" on About):
  - the envelope now sits in a tilted lemon tile;
  - a pink sticker hangs off the top edge: "🙋 Ask us" / "🙋 Ρώτα μας" and "👋 Say hi" / "👋 Πες ένα γεια". The stickers are `aria-hidden`.
  - On phones up to 520px the tile sits above the text instead of squeezing it.
- English and Greek pages changed alike. The questions, answers and links are unchanged.

**Checks**
- Full server suite: 191 passed, 0 failed. `npm run check` passes.
- Help and About at 1440 px in English. Both at 375 px in Greek, with no sideways scrolling (scrollWidth 375), including the stacked mail card.

## After Phase 10: playful Safety and Organisers pages

**What changed**
- The last white panels on both pages now have colour.
  - Safety:
    - "Who sees you and who talks to you" moves to blush, with a tilted "🔒 Private by default" sticker under the heading;
    - "Your data" moves to mint.
    - The panel order is now ink, mint, blush, lemon, mint, then sky for "Where to next?". No two panels of the same colour sit next to each other.
  - Organisers:
    - "Who it is for" moves to sky, with a "🫶 Groups big and small" sticker;
    - the closing safety and featured-routes tiles move to blush.
- The Safety contact card gets the same tilted envelope tile as Help and About, and a "🛟 We are here" / "🛟 Είμαστε εδώ" sticker on its edge.
- The new heading stickers use a small shared class, `.section-head__sticker`. They are `aria-hidden` because they repeat what the tiles say.
- English and Greek pages changed alike. The text, links and photos are unchanged.

**Checks**
- Full server suite: 191 passed, 0 failed. `npm run check` passes.
- Both pages at 1440 px in English. Both at 375 px in Greek, with no sideways scrolling (scrollWidth 375).
- The headless 1440 px capture showed some Organisers photos and phone screens as dark boxes, because lazy images were not loaded in a very tall capture. In the browser all 9 images on the page load (naturalWidth > 0).

## After Phase 10: a more playful How it works page

**What changed**
- The page was already built as a route with numbered stops, so the additions are small:
  - a "📍 Start here" / "📍 Ξεκίνα εδώ" sticker now opens the route, mirroring the 🏁 finish sticker. On phones it sits over the line, which runs down the left;
  - the stop cards lean towards the line, odd stops one way and even stops the other.
- The ink privacy panel:
  - a "🔒 Only you decide" / "🔒 Εσύ αποφασίζεις" sticker on the phone pair (`aria-hidden`);
  - the "See how in the Safety Center" link becomes a tilted lemon sticker button that straightens on hover. There is no transition with reduced motion.
- English and Greek pages changed alike. The text is unchanged.

**Checks**
- Full server suite: 191 passed, 0 failed. `npm run check` passes.
- The page at 1440 px in English and at 375 px in Greek, with no sideways scrolling (scrollWidth 375).
- The headless capture again showed the lazy phone screens as dark boxes. In the browser they load.

## After Phase 10: playful Privacy and Terms pages

**What changed**
- The legal text itself is unchanged and stays a plain white sheet. The playfulness is in the frame around it:
  - The sheet and its side column now sit on their own colour panel: sky for Privacy (under the mint header), blush for Terms (under the lemon one). The panel keeps overflow visible so the side column can stay in view.
  - `pages/legal.php` finds the numbered section headings (`<h2>3. Title</h2>`) and gives each one:
    - an anchor (`#s3`);
    - a round number badge in turn lemon, blush, mint and sky. The full stop stays for screen readers in a `.visually-hidden` span.
  - New "📍 On this page" index (`site.legal_on_page`) under the page links, listing every section with its badge:
    - wide screens: the whole side column stays in view below the sticky top bar (`top: 7.5rem`) and scrolls itself if it is taller than the window;
    - phones: the index becomes a row of number badges. Each link keeps the section name for screen readers.
  - Headings scroll into place below the top bar (`scroll-margin-top`).
  - The "In short" callout gets an ink shadow and a slight tilt.
- New shared helper class `.visually-hidden` in `pages.css`.

**Checks**
- Full server suite: 191 passed, 0 failed. `npm run check` passes.
- Privacy in English and Terms in Greek at 1440 px. Privacy in Greek at 375 px, with no sideways scrolling (scrollWidth 375).
- Tapping section 5 in the phone index brings its heading to just below the top bar. Its link reads "5 Ποιος βλέπει τι".
- Terms has 9 section anchors and Privacy has 10.

## After Phase 10: a friendlier Delete account page

**What changed**
- The page already had its blush panel, 🗑️ tile and "How it goes" steps from the form pages. Deleting an account is serious, so the additions stay calm:
  - "What will be deleted" becomes three small outlined cards, each with a tilted emoji tile: 👤 profile, email, password; 🗺️ routes, walks, posts, messages, photos; 👥 clubs, group walks, challenges;
  - a mint "⏳ 14 days to change your mind" / "⏳ 14 ημέρες για να το ξανασκεφτείς" sticker (`web.deletion_grace_sticker`, `:days` from the grace setting) sits above the grace paragraph. The confirm page shows it above its confirm text too.
- The sticker is `aria-hidden` because the paragraph says the same. The deletion texts, form, CSRF and flow are unchanged.

**Checks**
- Full server suite: 191 passed, 0 failed, including the web account-deletion tests. `npm run check` passes.
- The form page at 1440 px in English and at 375 px in Greek, with no sideways scrolling (scrollWidth 375).
- The confirm page's valid-link state needs a real emailed token, so it was rendered from the CLI: the sticker and the confirm button are both there. Its expired-link state was checked in the browser.

## After Phase 10: friendlier password reset and email check pages

**What changed**
- Email check (`/verify-email`): its right-hand column only had the emoji tile; now it has a real "How it goes" list:
  - confirmed: "Confirm your email" (done) → "Open CITYROVA and sign in" (you are here) → "See who is walking in your city", plus a "🎉 Confirmed!" sticker over the title;
  - dead link: "Open the sign-in screen in the app" (you are here) → "Ask for a new confirmation email" → "Open the new link within its time". This matches the app's resend flow and the page's own text.
- New password (`/reset-password`): a "🎉 New password saved" sticker when it is done.
- Forgot password (`/forgot-password`): after sending, a "⏱️ The link works for 1 hour" reminder. This matches `auth.password_reset_ttl` (60 × 60).
- The stickers share the delete-account sticker style (`.form-sticker`) and are `aria-hidden`, because the notices say the same.
- New strings in English and Greek: `web.steps_verified_*`, `web.steps_verify_again_*`, `web.sticker_*`. The forms, tokens and flows are unchanged. The bad-token email check page still answers 400.

**Checks**
- Full server suite: 191 passed, 0 failed. `npm run check` passes.
- The dead-link email check page at 1440 px in English and at 375 px in Greek, with no sideways scrolling.
- The success states need real emailed tokens, so they were rendered from the CLI. Each shows its sticker and three steps, with the current one marked:
  - email confirmed;
  - password saved;
  - reset link sent.

## After Phase 10: an installer for the live server

**What changed**
- New `cityrova-backend/bin/install.php`: the first install on a server, in one run. It works through these in order and stops at the first problem:
  1. checks PHP 8.2+ and the extensions;
  2. writes `.env` from the answers, with production values and a new JWT secret (or keeps an `.env` that is already there);
  3. tries the database login, and makes the database if it is missing;
  4. makes the storage folders;
  5. runs every migration;
  6. makes the first super admin, unless one exists;
  7. runs preflight;
  8. writes `storage/installed.lock`, so it never runs twice. Updates stay with `deploy/update.sh`.
- It asks its questions, or takes `--no-interaction` with an option per answer (`--help` lists them).
  - Passwords are never options: it asks for them hidden, or reads `CITYROVA_DB_PASSWORD`, `CITYROVA_SMTP_PASSWORD` and `CITYROVA_ADMIN_PASSWORD`.
  - It is CLI-only. Locally the web answers 403 for it; on the server it sits outside `public/`.
- `Migrator::createDatabaseIfMissing()` now leaves a database that already exists alone. Before, it always ran `CREATE DATABASE`, which fails for a login that may use its own database but not create databases (common on hosting panels), so `migrate.php` and `update.sh` would have failed there.
- Bug fix: `php bin/console.php admin:create --email=…` never read its options. PHP's `getopt()` stops at the command word, so the email arrived empty and it said "Invalid email". That broke step 6 of the server guide. The options are now read directly. The admin creation itself moved to `Support\AdminAccount`, shared by the console and the installer.
- `.env.example` now lists `MAP_TILE_URL` and its attribution settings. `.gitignore` ignores `storage/installed.lock`.
- `docs/SERVER_GUIDE.md` step 6 now runs the installer, then the two `chown` lines. A table lists the settings to add later (Android fingerprints, Google sign-in, Firebase). The backend README lists the command.

**Checks**
- A fresh copy of the backend, without questions, on an empty database:
  - 17 migrations and 59 tables;
  - 1,151 cities;
  - one active, verified super admin;
  - a `.env` with `APP_ENV=production`, debug off, secure cookies, an empty base path, `PUSH_DRIVER=none` and no development admin;
  - preflight correctly blocked on the missing Play fingerprints and SMTP.
- Served with PHP's built-in server, the installed copy answered `/api/v1/health` with `status: ok, database: ok`, served `/` and `/how-it-works`, and redirected `/admin` to sign-in.
- A second run refused because of the lock. With the lock removed, it kept the `.env`, applied nothing and made no second admin.
- With questions, on a database made beforehand:
  - a wrong database password is reported and asked again;
  - a mismatched admin password is asked again;
  - the SMTP and tile answers land in `.env`, and quoted values are stored exactly as typed.
- Running out of answers after a failed login stops the install and writes no `.env`.
- `admin:create` with the fix: a short password is refused, and a moderator was created.
- The dev database: `migrate.php` says "Nothing to migrate". Full server suite: 191 passed, 0 failed. `npm run check` passes.
- The test databases, copies and test logins were removed afterwards.

**Not tested here**
- A database login limited to its own database could not be set up locally: XAMPP's own `mysql.db` grants table is damaged (Aria "wrong checksum", and its automatic repair failed). That damage predates this work. The "database already exists" path did run with root.
- The installer was not run on Linux as root, with the `chown` steps. That happens on the first real install.

## After Phase 10: the installer in a browser

**What changed**
- New `/install` page (`src/Install/WebInstaller.php`), for hosting without a terminal. It runs the same steps as `bin/install.php`:
  - one form asks for the site address, database, mail, the details shown on the site and the first admin;
  - it then writes `.env`, creates the tables and cities and the admin, and switches itself off.
- Both installers now share `src/Install/Installer.php`, so the steps cannot drift apart. `Config::reset()` lets a request read the `.env` it has just written.
- **Who can use the page.** The site is public before it is installed, so:
  - the page exists only while there is no `.env`, or while an install it started is unfinished (`storage/install.pending`). On any other site, including the dev copy, `/install` is the app's 404;
  - while it exists, every other page redirects to it;
  - it asks for a setup code that it writes to `storage/install-code.txt`. Only someone who can open the site's files can read it. Ten wrong codes replace the code;
  - it works only over https (localhost and `*.test` excepted, for testing);
  - every form has a CSRF token, and the session cookie is HttpOnly and SameSite=Strict, and Secure over https;
  - the page sends no-store, deny-framing, a strict CSP and noindex headers;
  - passwords are never sent back into the form;
  - after it finishes, it deletes the code, pending and attempts files and writes `storage/installed.lock`.
- **If it stops part-way,** the "Finish the install" page says why and keeps the settings. Continue repeats only the steps that had not finished.
- **The last page** lists what is still to do: the worker as a Cron Job, with the exact command; backups; and the preflight problems still open.
- New `docs/INSTALL_HOSTING.md`: panel hosting from the database to the Cron Job, plus updating without a terminal. The server guide and the backend README point to it.

**Checks**
- A fresh copy served by local Apache under a sub-folder:
  - every page redirected to `/install`;
  - `.env` and `storage/install-code.txt` answered 403;
  - a wrong code was refused and counted, and ten wrong codes replaced the code;
  - an expired form was refused;
  - mismatched admin passwords and a wrong database password wrote nothing;
  - a lowercase code without dashes was accepted.
- A blocked storage folder stopped the install part-way with the reason; Continue (with the admin fields prefilled) finished it.
- After the install:
  - `/install` answered 404;
  - `/`, `/explore` and the health check answered 200;
  - the new admin signed in to `/admin`;
  - the base path `/cityrova-installtest` and secure cookies (off over http) were written correctly, and a legal name with quotes was stored as typed.
- In the browser pane:
  - the code page and the settings form at desktop width;
  - the settings form and the finished page at 375 px, with no sideways scrolling.
- The terminal installer, rebuilt on the shared steps, still installs a fresh copy. The dev site's `/install` is a 404.
- Full server suite: 191 passed, 0 failed. The test copies and databases were removed.

**Not tested here**
- A real hosting account (cPanel or Plesk), nginx-only hosting, and the worker as a Cron Job on a host.

## After Phase 10: Hostinger, with Git deployment and an installer without a code

**What changed**
- **The browser installer no longer asks for a setup code.**
  - The database server is always the hosting's own (`localhost`) and is not a form field; a `db_host` sent anyway is ignored. Finishing the install needs a working MySQL login on that server, so the database password made in the panel is the key. Someone who finds `/install` first cannot point the site at a database of their own.
  - After 20 failed database logins it refuses for 15 minutes.
  - The rest of the protection is unchanged: https only, CSRF, it exists only until installed, and its headers.
- **The form is shorter.** It asks for:
  - the database name, user and password;
  - the first admin.

  The site address, mail (Hostinger's SMTP as the hint), contact, legal and map settings sit under "More settings". `/install.php` works as well as `/install`.
- **Whole-repository deployment.** A new `.htaccess` at the repository root makes this safe. Hostinger's Git deployment copies the whole repository into `public_html`, and the file:
  - serves only `cityrova-backend/public/`;
  - refuses `.git`, `.env` and every other dot-file (except `.well-known`).

  The installer finds the site's base path either way.
- **Automatic migrations (`src/Install/AutoMigrate.php`).** On an installed site, each request compares the migration file names with `storage/cache/migrations.state`.
  - When new files have arrived with a deployment, one request applies them under a file lock.
  - A failure is logged, the site keeps running, and it is retried at most every five minutes.
  - On servers that run `update.sh` it finds nothing to do. The dev copy, which has no install lock, never runs it.
- `.gitignore` covers the installer's working files, so a deployment never removes them.
- `docs/INSTALL_HOSTING.md` is rewritten for Hostinger: SSL, PHP, the database, emptying `public_html`, the Git page, the GitHub webhook for auto-deployment, the installer, the worker as a PHP Cron Job, and how updates work. The server guide points to it.

**Checks**
- **Routing before the install.** Every file git delivers (549) plus a stand-in `.git` was copied into a local Apache folder, as a Git deployment would:
  - every page redirected to `/install`;
  - `/install` and `/install.php` opened;
  - `.git/config` and `.env.example` answered 403;
  - assets were served.
- **The form:**
  - it shows only the three database fields and the admin;
  - a wrong login with `db_host=evil.example` added still tried `localhost`;
  - after 20 failures even the right password was refused with the 15-minute message;
  - with the pause over, the install finished in about 2 seconds, with `DB_HOST=localhost`, the base path and Hostinger's SMTP port and encryption in `.env`.
- **After the install:**
  - `/`, `/explore`, the health check and `/.well-known/assetlinks.json` answered 200;
  - `/install` and `/install.php` answered 404;
  - `.git`, `.env`, `storage/installed.lock` and `src/` answered 403, and the app folder and the docs answered 404;
  - the new admin signed in.
- **Automatic migrations:**
  - a new migration dropped in was applied on the next visit and logged;
  - a broken one was logged, the page still answered 200, and it was not retried within 5 minutes;
  - with the broken file removed, the next visit settled.
- **The form at 375 px,** with "More settings" open: no sideways scrolling.
- Full server suite: 191 passed, 0 failed. `npm run check` passes. The dev site's `/install` is 404 and its pages work. The test copies and databases were removed.

**Not tested here**
- Hostinger itself: its Git page, the webhook, LiteSpeed's handling of the two `.htaccess` files, and the Cron Job. That happens on the first real deployment.

## After launch: free vector maps from OpenFreeMap ✅ (seen in the browser and on the Android emulator; not yet on a real phone)

**Why:** the maps loaded OpenStreetMap's own tile server, whose usage policy does not allow an app's traffic. The owner chose to keep the maps free; OpenFreeMap is free, with no key, no sign-up and no usage limit.

**What changed**
- **Vector maps.** The site's City Explorer and the app's Map tab draw OpenFreeMap's "liberty" style with MapLibre GL JS 6.21, inside Leaflet through `@maplibre/maplibre-gl-leaflet` 0.1.4. Leaflet still draws the heat areas, routes and popups, so nothing above the background changed.
- **Loaded only when a map opens.** MapLibre (1.1 MB, plus a 0.5 MB worker) is imported the first time a map appears, so no other page or screen pays for it. MapLibre 6 ships ES modules as `.mjs`; `scripts/vendor.mjs` copies them as `.js` into the app and the site (so every server types them as JavaScript), sets the worker's URL, and strips the source map comments.
- **Labels in the user's language.** Greek shows `name:el`; English shows `name:en`, then the Latin transliteration, then the local name. The style's own labels showed both scripts stacked. Street names have no Latin form in OpenFreeMap's data, so they stay Greek in English.
- **Fallback.** Without WebGL2, or if the style or MapLibre fails to load, the map uses the raster tiles (`MAP_TILE_URL`, OSM's by default), as before. In the app a failure is retried on the next map.
- **Settings.** New `MAP_STYLE_URL` (empty: OpenFreeMap liberty; `false`: raster everywhere) and `MAP_STYLE_ATTRIBUTION` ("Text|URL;…"). `Support\MapTiles` builds the same map settings for `GET /map/config` (two new keys: `style_url`, `style_attribution`) and the City Explorer page, which also passes its language. The credits are built as DOM nodes.
- **Security policy.** `connect-src` now allows the style's own host (`tiles.openfreemap.org`). The worker is a same-origin module file, so `script-src 'self'` covers it, with no `blob:`. Preflight checks the style is https.
- **Privacy policy.** A "Maps" item in both languages names OpenFreeMap and, for the fallback, OpenStreetMap's server: both see the visitor's IP, nothing else is sent.
- The installers, `.env.example`, the server and hosting guides, Play's Data safety notes, the security audit and phone-sheet rows M1–M2 say the same.

**Checks**
- Browser (localhost): the Heraklion map draws as vectors, in Greek and in English, with the credits, and no security-policy or console errors apart from three warnings from OpenFreeMap's own style. With WebGL2 hidden, the raster tiles appeared instead. Leaflet markers placed on MapLibre's own icons stayed on them after zooming.
- Emulator (Pixel 8, debug build, English, one test account made by the test helper and removed after): My areas, The city and Curated each draw the vector map with English labels. Switching between them five times rebuilt the map each time with no WebGL errors.
- `npm run check` passes. Full server suite: 192 passed, 0 failed (new: credits parsing, CSP origin, the map settings keys, the style host in the CSP, preflight). `npm audit --omit=dev`: 0 vulnerabilities. Debug APK 7.6 MB (was 7.1 MB).
- The XAMPP copy is deployed.

**Not done / known gaps**
- Not seen on a real phone, or with real heat areas and routes on the map (none exist locally; the alignment check used MapLibre's own icons).
- OpenFreeMap is a donation-funded service with no guarantee. If its style cannot be loaded, the maps fall back to OSM's raster tiles. If only its tiles fail, the background stays empty under the areas and routes. `MAP_STYLE_URL` can point to another provider's style, or `false` switches to the raster tiles.
- The release build was not rebuilt; the next Play upload needs it.

## After launch: Stage A, invites to one buddy, faster chat and "Where am I" ✅ (server tested; seen on the Android emulator; not yet on a real phone)

**Why:** the owner found the app a bit flat and asked for an instant chat when inviting someone, and for seeing their own position on the map. This is the first stage of a four-stage plan (B: a shared meet-up map and timed location sharing with friends; C: drawing a route with its walking time, and sharing it; D: invites for people without the app, an explored-city map, neighbourhood rankings).

**What changed**
- **Invite one buddy.** `walk_pings.invitee_user_id` (migration `0019_direct_walk_invites.sql`). A ping with an invitee is seen only by its author and the invitee; it must be a Walking Buddy, one open invite per pair (409 `INVITE_ACTIVE`), 30 a day, next to the one ping to all. The invitee may chat at once, without answering first (`can_chat` in the ping). A new notification type `walk_invite` (pushed; respects "Tell me when a Walking Buddy asks" and mutes). Cancelling tells the invitee too. Account deletion removes invites addressed to the person; the export names whom each of your invites was for.
- **Faster chat.** The ping chat and direct messages ask for new messages every 2 s while open (was 5 s), and at once when the app comes back to the screen. Push is sent by the worker, which on Hostinger runs once a minute, so push cannot make an open chat instant; polling does.
- **Push for the ping chat.** New `walk_ping_reads` (who has read what, and polled when) and a `ping.chat_push` job: the chat's other people who are not on its screen get one push per burst, naming the sender, never the text.
- **In-app banner.** A push about an invite or a chat message that arrives while the app is open shows a banner on top that opens it, unless that screen is already showing.
- **App:**
  - "Πάμε βόλτα;" asks "Σε ποιον;": all Walking Buddies, or one of them. A buddy's profile has a "🚶 Πάμε βόλτα;" button that starts an invite to them. Sending opens the ping with its chat.
  - Invite cards on the Feed: "{name} σε καλεί για βόλτα", shown first, with a Chat button.
  - **Where am I:** every map has a button over the zoom buttons. It shows a blue dot with its accuracy, and a cone the way the phone faces (compass, else direction of travel), and follows the phone while the map is open. It starts by itself when location is already allowed and asks only on a tap. The position never leaves the phone.
- **Fixed:** the Feed greeting showed "User" instead of the person's name (it read the name from the wrong level of `/profile/me`). This was in the released 0.9.1.

**Checks**
- Full server suite: 200 passed, 0 failed (new: invites to one buddy, the chat push, and over HTTP an invitee chatting without answering and a non-buddy refused; the DM poll tests now expect 2 s). `npm run check` passes.
- Emulator (Pixel 8, debug build, English, two `[DEV]` buddies made by the test helper and removed after): the form's "Who for?" and its note; sending opened the invite's chat; the buddy's reply appeared in about 2 s; the push job and read rows were written; a second invite to the same person was refused with the message; the profile button opened the form for that person; as the invitee, the Feed card and the chat without answering; on the Map the dot at the emulator's location, with the cone, following a moved location; the greeting with the name.
- The XAMPP copy is deployed and migrated.

**Not done / known gaps**
- Not on a real phone. Push (and so the in-app banner) was not seen arriving: the local server has no Firebase credentials and no worker running.
- No "is typing" indicator; no invite button inside a direct-message thread.
- The release build was not rebuilt; the next Play upload needs a new versionCode.

## After launch: Stage B, "Show where I am" to friends and to meet up ✅ (server tested; seen on the Android emulator; not yet on a real phone)

**Why:** the second stage of the owner's plan to make the app livelier: seeing each other on the map to meet up, showing chosen friends where you are for a while, and seeing who is out now.

**What changed**
- **Location shares outside a walk.** New `location_shares` (owner, viewer, optional `ping_id`, `expires_at`, `ended_reason`) and `user_positions` (one row per person, the latest position only), migration `0020_location_shares.sql`. `LocationShareService`:
  - **To friends:** `PUT /location-shares {viewer_ids, minutes}` (Walking Buddies only, up to 10, 15 minutes to 12 hours; `[]` stops), `GET /location-shares` (what I share), `DELETE /location-shares` (stop everything). Viewers: `GET /shared-locations`, and `DELETE /shared-locations/{userId}` to hide one.
  - **To meet up in a walk invite:** `GET|POST|DELETE /pings/{id}/meet`. Open to the invite's chat people; shares go to its other people who are buddies, for an hour. People who answer later are added. When two people sharing with each other in the same invite are within 40 m (both fixes fresh and within 50 m accuracy), both shares end as `met`, and the invite says "You met …!".
  - **The position:** `POST /me/position {lat, lng, accuracy}`, every 10 s while sharing. It is stored only while the person shares with someone, and deleted when they stop, when the last share ends, or by housekeeping. Viewers get the freshest of it and a recorded walk's latest point, rounded to 4 decimals, nothing over 75 m accuracy, nothing inside a privacy zone, and "last seen" after 3 minutes.
  - **Endings:** stop, hide, time up, met, invite cancelled or ended, answer taken back, a block either way (also forgets the position), no longer buddies (nothing shown). Account deletion removes them; the export lists them (with whom, when, how it ended) with no positions.
  - New notification `location_shared` (pushed): "{name} is showing you where they are now" opens Friends on the map; for a meet-up it opens the invite.
- **App** (`whereabouts.js`):
  - **Sending:** while sharing and on screen, the phone watches its position and sends it every 10 s (and resends a recent fix while standing still). It stops when the app leaves the screen, when the server says sharing is over, and on sign-out. A recorded walk keeps the position fresh in the background, since its points are used too.
  - **Friends on the map** (Map → 📍 Friends): my share (with Edit and Stop) or "Show friends where I am"; the map with each friend's face and name; a list with "Now · 760 m · ~10 min on foot", "🙋 I'm coming too" (opens an invite to them), Message and Hide. Friends sharing a walk show there too.
  - **The sheet:** pick buddies and 15 minutes, 1 hour, 3 hours or until tonight; asks for location if needed.
  - **Feed:** a reminder while I share (with Stop), cards for friends showing where they are (Map, I'm coming too), and "I'm coming too" on the walking-now cheer cards.
  - **Invite screen:** a "Meeting up" part: "Show where I am until we meet", then a small map with the others, how far they are, and "You met …!" at the end. A banner says so on any screen when your own phone notices.
  - "Where am I" on a map now tells the screen its position, so these screens show distances from you (computed on the phone).
- **Privacy policy** (both languages): the GPS row, the summary and a new "Show where I am" item. Play's Data safety notes and five phone-test rows (M3–M7) are updated.

**Checks**
- Full server suite: 204 passed, 0 failed. `npm run check` passes. New `LocationSharesTest` (4 tests): buddies only, durations, rounding, nothing stored unless sharing, zones, stale, hide, expiry and housekeeping, a recorded walk's newer point, unfollow and block, the meet-up both ways and "met" at 20 m (not at 200 m), cancel, a broadcast with later answers and taken-back answers, export without positions, account deletion. Over HTTP: the meet-up, an outsider refused, cancelling stops it, friends sharing buddies only. The access audit covers the new routes.
- Emulator (Pixel 8, debug build, English, two `[DEV]` buddies made by the test helper and removed after): the share sheet; the phone sending its position (one stored row); the other's pin and "760 m · ~10 min on foot"; the Feed cards; "I'm coming too" opening an invite to that person; the invite's meet-up map at 250 m and "You met" at ~20 m with both shares ended; Stop removing the stored position and the phone no longer sending; both notifications opening the right screen.
- The XAMPP copy is deployed and migrated.

**Not done / known gaps**
- Not on a real phone; push for `location_shared` not seen arriving (no Firebase locally).
- With the app closed and no walk recording, the position is not sent, so friends see "last seen". Sharing in the background without a walk would need its own foreground service and a new Play declaration.
- "Who's walking now" still shows only walks with Live Cheers on, as before, now with "I'm coming too".
- Released as 0.9.3 (versionCode 12) to Play internal testing on 2026-12-09.

## After launch: Stage C, drawn routes, "Walk it" and route challenges ✅ (server tested; seen on the Android emulator; not yet on a real phone)

**Why:** the third stage of the owner's plan: draw a route on the map before walking it, share it as a link and a picture, walk it with the route in front of you, and challenge friends to beat your time.

**What changed**
- **Routing.** `RoutingService` and `POST /routes/plan {points, follow_streets}`: 2–30 tapped points (up to 60 km), joined along streets and footpaths by openrouteservice (foot-walking, with climbs), else with straight lines. Only the points are sent, from the server, never anything about the person. No key, the service down or the day's budget (`ORS_DAILY_LIMIT`, 1,900 of the free 2,000) spent: straight lines, with a notice saying which. A point with no footpath near it is a clear 422. The key is set in **Admin → Ρυθμίσεις → «Σχεδίαση διαδρομών (openrouteservice)»**, stored encrypted, or in `.env` as `ORS_API_KEY`.
- **Drawn routes.** New `planned_routes` and `planned_route_attempts`, and `walking_sessions.planned_route_id` (migration `0021_planned_routes.sql`). `PlannedRouteService`:
  - `GET|POST /planned-routes`, `GET|PATCH|DELETE /planned-routes/{id}`, `GET /planned-routes/walked`. The saved line must pass through the tapped points. Private until shared; shared ones open for anyone with the link (`/r/{slug}`, the same space as walked routes), never for blocked people, and only while the author's account is active. Only the author gets the tapped points. Redrawing clears the times. Up to 200 routes each.
  - **Walk it:** `PUT /walk-sessions/{id}/planned-route` ties a walk being recorded to a route. When the walk is processed, it is matched to the line (both directions, 35 m from it, 90% of it covered); the time runs from leaving the start to reaching the finish. Too fast to be walking: no time. The author gets `route_walked`.
  - **Leaderboard:** each walker's best, fastest first, without blocked people; `DELETE /planned-route-attempts/{id}` takes your own time off.
  - **Challenge:** `POST /planned-routes/{id}/challenge {user_ids}`: up to 10 Walking Buddies, shares the route, sends `route_challenge` with the sender's best time.
  - Web page `/r/{slug}` for a shared drawn route, and its share picture (`/og/plan/{id}.png`); the Play store button keeps `plan:{id}` for after install. Account deletion removes the routes and their times; the export lists them.
- **App** (`routes.js`): Map → ✏️ Routes (my routes and others' I walked); the planner (tap, drag, tap to remove, undo, loop, clear, streets on/off, live km · ~min · ↑ m); the route page (map, numbers, Walk it, Share, Challenge, leaderboard, settings); the recorder shows the route on a small map with "~… km to go"; the walk screen says the time and place; both notifications open the route.
- **Privacy policy** (both languages): a "Routes you draw" item naming openrouteservice. Play notes and four phone-test rows (M8–M11).

**Checks**
- Full server suite: 208 passed, 0 failed. `npm run check` passes. New `PlannedRoutesTest` (4 tests): routing with and without a key, a fake openrouteservice answer, no route, service down, the day's budget; saving checks, privacy, sharing, blocks, a suspended author, links and the web; matching (a half walk, the other way round, a loop), times, the leaderboard, removing a time, redrawing; challenges, export and deletion. The access audit covers the new routes.
- Emulator (Pixel 8, debug build, English, two `[DEV]` buddies, removed after): drew a route (straight lines, no key locally), saved it, challenged the buddy (the notification opened the route), walked it with simulated GPS (the walk was tied to the route, the small map and "km to go" followed), and the walk got 3:17 and first place. The web page and its picture were checked in a browser.
- The XAMPP copy is deployed and migrated.

**Not done / known gaps**
- **The openrouteservice key is the owner's step:** sign up at openrouteservice.org, create a free key, and paste it in Admin → Settings. Until then routes are drawn with straight lines.
- A walk started and finished entirely offline is not tied to its route (the server learns about it only after it has ended).
- Not on a real phone; the pushes not seen arriving (no Firebase locally).
- Released as 0.9.4 (versionCode 13) to Play internal testing on 2026-12-09.

## After launch: Achievements 2.0, tiers, secret badges, pins and a celebration ✅ (server tested; seen on the Android emulator; not yet on a real phone)

**Why:** to make the app more playful and social: more to unlock, and a reason to show it off.

**What changed**
- **Catalogue** (`AchievementService::CATALOG`): 33 achievements, up from 11. Each has a tier (bronze, silver, gold, platinum) and a group: walks, distance, streaks, company, group walks, challenges, routes, exploring and secret.
  - New measures:
    - the longest single walk (10 km, a half marathon);
    - 3 and 30 days in a row;
    - 500 km and 100 walks;
    - 5 different people walked with;
    - cheers given and received;
    - drawn routes: drawing one, following 1 and 5, and the top of someone else's leaderboard with at least 3 walkers;
    - 3 cities;
    - four seasons.
  - Three secret ones, counted in the city's time zone:
    - Early bird: a walk of at least 1 km that starts 05:00–06:59.
    - Night owl: at least 1 km, starting 22:00–01:59.
    - New Year's walk.
  - A secret one shows nothing about itself until it is unlocked.
  - Checks also run when someone saves a drawn route, finishes a route, or sends a cheer.
- **Migration `0022_achievements_v2.sql`:** adds `user_achievements.seen_at` and `pinned_rank`. Existing unlocks are marked as seen, so nobody gets a celebration for old ones.
- **API:**
  - `GET /achievements/new` lists the unseen ones.
  - `POST /achievements/seen {codes?}` marks them seen.
  - `PUT /achievements/pins {codes}` pins up to 3 unlocked ones, in order.
  - Profiles list the pinned ones first, with their tier.
  - The export includes pins.
- **App** (`points.js`):
  - Profile → Achievements shows the count, a "Next: …" line with the closest badge, a "📌 On my profile" shelf, and a grid of round badges in tier colours, grouped, with progress bars.
  - Tapping a badge opens a sheet with what it takes, 📸 Story, 📝 To the Feed (the existing Achievement post) and Pin/Unpin.
  - **Celebration:** on the Feed and after a walk's result, new badges show once, with confetti and a short vibration, the highest tier first.
  - **Story card:** a 1080×1920 PNG drawn on the phone (badge, tier, name, your name, the day) and shared with the system share sheet. It is not sent to the server.
  - Other people's profiles show the pinned badges as a shelf, then the rest as chips.
- Phone-test rows M12–M14. The privacy policy needs no change: it is the same data, and the card is made on the phone.

**Checks**
- Full server suite: 212 passed, 0 failed. New `AchievementsTest` (4 tests): the catalogue, names in both languages, and hidden secret ones; hours, the 1 km floor, New Year's Day and seasons in the city's zone; the new measures (the longest walk, cities, people walked with, cheers, routes and the route crown); pins and "new"/seen. `PointsTest` now ignores the time-of-day badges, which depend on the hour the test runs. `npm run check` passes.
- On the emulator (Pixel 8, debug build, English, `[DEV]` users, removed afterwards), all of the following worked:
  - The celebration showed 5 new badges.
  - Story opened Android's share sheet with the card.
  - The grid, the "Next" line and the locked secret badge looked right.
  - Two pins appeared on the shelf.
  - The buddy saw the shelf on the profile.
- The XAMPP copy is deployed and migrated.

**Not done / known gaps**
- Not tried on a real phone. The Instagram story hand-off is untested.
- There are no seasonal limited-time badges yet, only "four seasons". Badges for walking tours or club territories will come with those features.
- Released as 0.9.5 (versionCode 14), tagged v0.9.5, to Play internal testing on 2026-12-09.

## After launch: Walking tours ✅ (server tested; seen on the Android emulator; not yet on a real phone)

**Why:** a tour turns a walk into something to discover. Each stop's story opens only when you get there, so it gives people a reason to go out and walk.

**What changed**
- **Migration `0023_walking_tours.sql`:**
  - adds `user_profiles.guide_since`;
  - new tables `tours` (one per drawn route), `tour_stops`, `tour_progress` (started, finished, rating) and `tour_stop_unlocks` (when each stop was reached and the quiz answer);
  - `user_reports.target_type` gets `tour`.
- **Guides:**
  - A guide is verified by the team: Admin → a user → Ξεναγός. Only guides can write tours (otherwise 403).
  - Profiles and user cards carry `guide`, and the app shows "🎧 Verified guide".
- **Writing a tour** (`TourService`):
  - A tour lives on one of the guide's own drawn routes and has 3–12 stops.
  - Each stop is at most 80 m from the line and has a title, a story (up to 3,000 characters), an optional photo (media purpose `tour`) and an optional question with 2–4 answers.
  - Stops can be reordered, moved by dragging and deleted.
  - Publishing needs 3 stops and makes the route shared by link. While a published tour is on a route, that route cannot be unshared.
  - Up to 50 tours per guide.
- **Walking a tour:**
  - "Start the tour" makes the recorder follow the route, so the walk counts on its leaderboard.
  - While recording, the app reads the recorder's last fix every ~4 s. Within 30 m of a locked stop it calls `POST /tours/{id}/stops/{stop}/unlock` with the position and the walk's id. The server accepts it only during a recording or paused walk and within 45 m.
  - The phone buzzes and the stop's sheet opens (story, photo, question). A right answer gives `tour_quiz` points (5, up to 40 a day).
  - Reaching every stop finishes the tour:
    - `tour_completed` points (30, up to 60 a day);
    - a notification to the guide;
    - star rating (1–5, only after finishing);
    - the new achievements `first_tour`, `tours_5`, `quiz_10` and `tour_guide` (for publishing one). There are now 37 achievements, with a new "tours" group.
  - Locked stops show only their title and 🔒. Their stories reach a phone only once unlocked.
- **Finding tours:**
  - Discover → 🎧 Walking tours (the viewer's city, most walked first).
  - A drawn route links to its tour.
  - The route's web page `/r/{slug}` becomes a tour page with the stop titles locked.
  - Deep links and Play referrers support `tour:{id}`.
- **Moderation and account:**
  - Tours can be reported and removed through the existing flow.
  - Blocked people and suspended guides are hidden both ways.
  - Export includes `tours.written` and `tours.walked`.
  - Deleting an account removes the person's tours and progress.
- **Privacy policy (el/en):** a new "Walking tours" paragraph. The position sent when reaching a stop is checked, then not kept.
- Phone-test rows M15–M18.

**Checks**
- Full server suite: 216 passed, 0 failed. New `ToursTest` (4 tests):
  - writing: guides only, own route, stops on the line, questions, order, publishing;
  - who sees a tour: city list, blocks, suspended guides, reports;
  - walking: unlocks during a recorded walk only, near the stop; questions; completion; points; rating;
  - links, the web page, export and deletion.
- `AccessAuditTest` now covers every tour route in the cross-user matrix and the fingerprint. Its 401 sweep resets the per-IP API limit as it goes, because there are now more routes than 300 a minute allows.
- `AchievementsTest` checks 37 codes and the new group. `npm run check` passes.
- On the emulator (Pixel 8, debug build, English, `[DEV]` users, removed afterwards), all of the following worked:
  - Discover showed the tour card.
  - The tour page showed the map with locked pins.
  - Start the tour → Start walk, then a simulated walk: each of the 3 stops opened by itself on arrival; the question marked the right answer.
  - The last stop showed "You finished the tour! +30 points", rating 5★ saved, then the "First tour" badge celebration.
  - As the guide: the editor (map pins, list), adding a stop with a question by tapping the line, reorder, delete, "Make it a tour" and "A tour with stops" on route pages, and the "… finished your tour" notification.
- The XAMPP copy is deployed and migrated.

**Not done / known gaps**
- Not tried on a real phone or iPhone. On iOS, `lastFix` comes from the same `status()` call, but it is untested.
- A new stop goes to the end of the list. The guide orders stops with ↑/↓; they are not placed along the line automatically.
- No audio and no paid live tours yet. There is no guide application form: the team marks guides in the admin panel.
- Released as 0.9.6 (versionCode 15) to Play internal testing on 2026-12-09.

## After launch: a guide's tours on their profile ✅ (server tested; seen on the Android emulator and in the browser; not yet on a real phone)

**What changed**
- **API:** `GET /tours?user={id}` lists one guide's published, visible tours in every city, with blocks respected both ways.
- **App** (`profileTours` in `tours.js`):
  - On a guide's profile, others see a "🎧 Walking tours" section with the published tours; it is hidden when there are none.
  - Guides see "🎧 My tours" on their own profile, drafts included, with "＋ New tour".
- **Web:** `/@username` shows a "Verified guide" badge and a "Walking tours" list. Each tour links to its `/r/{slug}` page and shows the city, km, stops and rating.

**Checks**
- `ToursTest` (4 tests) also covers:
  - `?user=`: only that guide's published tours, in any city; another guide's are separate; a blocked user sees none.
  - The web profile lists the tour with its link.
- `SocialApiTest`, `AccessAuditTest` and `ReleaseUnitTest` pass. `npm run check` passes.
- On the emulator (debug build, `[DEV]` users, removed afterwards):
  - Maria's profile seen by Nikos had the section.
  - Maria's own profile showed "My tours" with "New tour".
- The local web page showed the list.
- Released as 0.9.7 (versionCode 16) to Play internal testing on 2026-12-09.

## After launch: Help page and Google Analytics ✅ (server tested; banner checked in a local browser)
- **Help** (`/help`, el/en): new sections for walking tours, drawn routes and achievements. The "Who sees where I am" answer now covers "Show friends where I am".
- **Google Analytics 4, website only, with consent:**
  - The measurement ID is saved in Admin → Settings → "Στατιστικά επισκεψιμότητας" (`Analytics`, `app_settings` `analytics.ga_id`, G- IDs only). Empty turns it off.
  - With an ID set, public pages show a cookie banner with equal Accept/Reject buttons, plus "Cookie settings" in the footer.
  - `analytics.js` loads gtag only after Accept. It reports the address without its query string (only `?lang=` is kept), with Google signals and ad personalisation off. Reject after Accept removes the `_ga` cookies.
  - The tag is never on `/admin`, `/reset-password`, `/verify-email` or `/account-deletion`. The CSP admits the Google hosts only on pages that may load it.
  - The privacy policy (el/en) gains "Website statistics", consent as the legal basis, and 14 months' retention.
- **GA4 property** "CITYROVA" (id 568642180) in the "ready2play" account, web stream cityrova.gr, measurement ID G-FYKVGE9QQ1. Event retention is 14 months; Google signals is off.
- **Checks:** `AnalyticsTest` (4 tests), full suite 220/220.

## After launch: city ranking and a livelier city page ✅ (server tested; app checked on the emulator)
- **Ranking** (`LeaderboardService`, migration 0024):
  - Opt-in only (`user_privacy_settings.leaderboard_opt_in`), under a pseudonym (`leaderboard_name`: 3–20 characters, unique in any case, never someone else's username). Clearing the pseudonym leaves the ranking.
  - Shows the month's (city time zone) or all-time km of validated walks *in that city*, with walks and the month's points.
  - Published only with ≥ 5 walkers. Suspended accounts drop out; equal distances share a rank.
  - API: `GET /leaderboard?city_id=` gives the ranking plus my rank and km. `PATCH /profile/me/privacy` takes `leaderboard_opt_in`/`leaderboard_name`.
- **Monthly winners:** worker housekeeping records each city's top 3 of the month just ended in `city_leaderboard_winners`. This unlocks the new gold achievement `city_ambassador` (catalogue now 38).
- **City page** `/explore/{city}`, sections:
  - "This month": km and walkers (≥ 5 walkers) plus public group walks.
  - The ranking, top 20, with a month / all-time tab (`?board=all`).
  - Tours, with "tour of the month" (most completions, ≥ 3).
  - The next public group walks.
  - The heat map stays at the top.
- **App:** Discover has a "🏆 Ranking · {city}" card (my rank/km, "See the ranking ↗" opens the city page, join/settings sheet). Settings has a "City ranking" row. The points text says the month's points show only with the ranking.
- **Texts:** the privacy policy gets a "City ranking" bullet, Help a "What is the city ranking?" entry (el/en).
- **Checks:** `LeaderboardTest` (4), `AchievementsTest` updated.

## After launch: "My month" and the monthly notification ✅ (server tested; app checked on the emulator)
- **My month** (`MonthService::recap`, `GET /me/month?month=YYYY-MM`): the person's own month in their city's time zone. Only validated walks count. It shows:
  - walks, km, active time, the days walked (a calendar), the longest walk and the best day;
  - cities, group walks, points and achievements unlocked that month;
  - the rank in the city ranking, only when they are in it and it was published;
  - the month before, for comparison.
  
  Months run from 2024-01 to now, never a future one. Nobody else sees it.
- **App:** Profile → "📅 My month", with ‹ › between months. "Share your month" draws a 1080×1920 story card: numbers and the calendar, never a route or place.
- **Notification:** worker housekeeping runs `MonthService::sendRecaps()` once a month, from 10:00 on the 1st (Athens), after the ranking winners are recorded. It sends a `month_recap` notification and push ("Your month, November: 42.5 km in 12 walks…", month name and numbers in the recipient's language) to everyone who walked last month. Once per person and month; a tap opens that month.
- **Off switch:** Settings, `user_privacy_settings.monthly_recap` (migration 0025, on by default).
- **Help:** a "What is My month?" entry (el/en).
- **Checks:** `MonthTest` (3).

## After launch: QR codes at tour stops ✅ (server tested; checked in the browser)
- **Printable sheet** `/r/{slug}/qr` (`PublicProfileController::tourQr`, view `public/tour-qr`, layout `layouts/print`, `css/print-qr.css`, `js/print.js`):
  - Only for a published tour on a shared route; otherwise 404.
  - Shows one card for the start (`/r/{slug}?from=qr`) and one per stop (`/r/{slug}?stop=N`), two to an A4 page when printed, with a Print button.
  - Holds only what the tour's page shows, never the stories. No site chrome or analytics; `noindex` (meta and `X-Robots-Tag`).
- **Tour page:** `?stop=N` shows "📍 You are at stop N" with the stop's name and how its story opens in the app, and marks that stop in the list.
- **Analytics:** unchanged. The privacy policy says addresses are sent without parameters, so `?stop` is not reported.
- **App:** a guide's own published tour (with a link) has "🖨️ QR codes for the stops", which opens the sheet in the browser.
- **Help:** "How do I put QR codes at the stops?" (el/en).
- **Checks:** a `ToursTest` case covering the sheet, the 404s and the stop notice.

## After launch: squads and the weekly bingo ✅ (server tested; app checked on the emulator; not yet on a real phone)
- **Squads ("Παρέες")** (`SquadService`, `SquadController`, migration 0026):
  - 2 to 5 Walking Buddies (invitations included), at most 3 squads per person. Only a Walking Buddy can be invited, and not anyone blocked with a member.
  - One shared weekly goal (5–200 km, 20 by default), Monday to Monday in the squad's time zone (the creator's city's, fixed at creation). A changed goal applies from the next week.
  - A week is met when the members' validated walks of the week add up to the goal, at least two people are in the squad, and everyone who was in it when the week began walked at least once. Someone who joins mid-week helps but is not waited for. A met week stays met.
  - Members who walked that week get `squad_week` points (15, 30 a day) and the week counts for them; everyone gets `squad_week_met` (push).
  - Streak: weeks met in a row. A week not met is "rested" once per calendar month while a streak is running, otherwise "missed". Worker housekeeping closes last week 12 hours after it ends, so late uploads count.
  - 👋 nudge (`squad_nudge`, push) to a member who has not walked this week, once a day per pair. Invitation `squad_invite` (push); `squad_joined` to the inviter.
  - Leaving hands ownership to the longest-standing member; the last one out archives the squad. A block takes the blocked person out of squads shared with the blocker. Account deletion leaves every squad; export lists memberships and weeks met.
  - Members see each other's kilometres this week and whether each walked; never routes, places or times. Everyone else gets 404.
  - API: `GET/POST /squads`, `GET/PATCH /squads/{id}`, `POST /squads/{id}/join`, `DELETE /squads/{id}/membership`, `POST /squads/{id}/invites`, `DELETE /squads/{id}/members/{userId}`, `POST /squads/{id}/nudge`.
- **Weekly bingo** (`BingoService`, `BingoController`):
  - A 3×3 card, the same for everyone each week: a walk in the centre, then 3 walking, 3 company and 2 exploring tasks picked for the week from a pool of 19. The week runs Monday to Monday in the person's city's time zone.
  - Measured from what is already recorded: validated walks (count, km, a 5 km walk, days, a streak, early/evening, the weekend), accepted co-walks, cheers sent, "Walk with me?" invitations, group walks, posts, walking while in a squad, Moments, a new city area (res-9 cell never walked before), a route walked, a route drawn, a tour stop reached.
  - A square once done stays done that week. `bingo_line` 10 points per line (80 a day), `bingo_card` 50 for the full card plus a `bingo_full` push. Refreshed on opening the card and with every achievement check (after each walk).
  - Season stamps from full cards (winter = December to February). Walking Buddies see only how many squares and lines someone has, and only with `user_privacy_settings.bingo_buddies` on (default on, switch on the bingo screen).
  - API: `GET /bingo` (`?brief=1` for the Feed's small card), `POST /bingo/seen`.
- **Achievements:** six new ones in two groups (44 in all): squads (first week, 4 and 12 weeks in a row) and bingo (first line, a full card, 4 full cards).
- **App:**
  - `squads.js`: the list, a squad's screen (week bar, members with km and ✓, 👋 nudge, 🚶 walk invitation, the last 8 weeks, the rest week, invite, settings, leave), and making a squad.
  - `bingo.js`: the card with lines highlighted, each square's sheet with a "Go" to the screen that helps, confetti for new lines, buddies' counts and the switch, season stamps, a story card for a full card.
  - Feed: a "This week" box with the bingo card at a glance, squad invitations and each squad's week. Profile and Discover menus link both. Notifications and the points history open the right screen.
- **Help and privacy:** "What are squads?" and "How does the weekly bingo work?" (el/en); privacy policy bullets for both.
- **Checks:**
  - `SquadsTest` (6) and `BingoTest` (5).
  - The access audit covers every new route: strangers and the blocked get 404, A's squad and bingo rows unchanged.
  - `AchievementsTest` counts 44.
  - Phone test sheet rows M19–M23.

## After launch: fog of war and neighbourhood turf ✅ (server tested; app checked on the emulator; not yet on a real phone)
- **The fog** (`ExploreService`, `FogController`, migrations 0027 and 0028):
  - The city is covered until the person walks it. The holes are their own resolution-10 cells (about 70 m) from `user_heatmap_visits`, every walk ever, private to them like the personal heatmap. Up to 6,000 cells are sent, the newest first.
  - Each visited cell now records its neighbourhood (`area_cell_id`, the resolution-7 cell its centre lies in, so a walk always counts where it shows on the map). 0028 fills it in for older walks.
  - "Explored" is the share of the neighbourhoods' resolution-10 cells walked (343 each), for the city and each neighbourhood. A walk that clears 25 cells never walked before pays `explore_new` (5, 20 a day).
- **Neighbourhoods** (`city_districts`, `explore_cities`):
  - A city's resolution-7 cells (about 5 km²) whose centre is within a radius of its centre: 2 km under 30,000 people, up to 8 km over a million. Made the first time they are needed.
  - One Overpass API call per city (job `explore.names`, only the city's box and the neighbourhoods' outlines are sent; `OVERPASS_URL` empty turns it off): neighbourhoods with fewer than 15 streets and paths are dropped (sea, a port, empty land), the rest are named after OpenStreetMap's suburb, quarter or neighbourhood label inside them. The centre is always "Centre"; others without a label are named by direction ("North", "North-east 2"). Heraklion: 11 made, 3 at sea dropped, 4 named.
- **Turf** (`turf_holds`):
  - Each month the walker who walked a neighbourhood most holds it: the most cells walked there that month, counted once per walk, at least 15 (about a kilometre). Only people in the city ranking take part (`leaderboard_opt_in` with a pseudonym), shown only by that pseudonym; someone blocked either way is shown as nobody named. Only the privacy-masked path counts. A tie leaves it with whoever held it.
  - Worked out after each processed walk (`turf_taken` push to the new holder, `turf_lost` to the one who lost it, at most one a day), quietly after a deleted walk, new privacy zones or joining or leaving the ranking.
  - From 12:00 on the 1st (Athens) the month just ended is settled once with its late walks: each neighbourhood held pays `turf_month` (20, 100 a day) and its holder gets one `turf_month` push.
  - Export lists the neighbourhoods held; account deletion removes them.
  - API: `GET /explore?city=` (the person's map: explored share, new cells this month, each neighbourhood with its outline, explored share, the person's score and the holder; their own cells as outlines), `GET /explore/brief` (the Feed's line).
- **Achievements:** five new ones in a "fog" group (49 in all): 5%, 15% and 30% of a city explored, a neighbourhood held at a month's end once and 5 times.
- **App:**
  - `fog.js`: the city under a fog with the walked cells cut out, neighbourhood outlines (pink with 👑 when yours) and names, the explored share, the neighbourhoods list with each holder and the score to beat, each one's sheet, and joining the ranking from there.
  - Reached from the Map tab's "🌫️ Fog" button, Profile and Discover ("Explore the city"), the Feed's "This week" box and turf notifications. The ranking sheet says the pseudonym also plays for neighbourhoods.
- **Help and privacy:** "What are the fog and the neighbourhoods?" (el/en); a privacy policy bullet, including the Overpass call.
- **Checks:**
  - `FogTest` (5): neighbourhoods and names (stubbed Overpass), the fog and points, turf (ranking only, pseudonym, masked path, minimum, ties, notices, a deleted walk, leaving the ranking), closing a month once, achievements, export and deletion, HTTP.
  - `AchievementsTest` counts 49. Phone test sheet rows M24–M27.

## After launch: place cards ✅ (server tested; app checked on the emulator; not yet on a real phone)
- **Places** (`PlaceService`, `PlaceController`, migration 0029, jobs `places.fetch` and `places.stories`):
  - A city's landmarks from OpenStreetMap, fetched once after its neighbourhoods are named (one Overpass call with only the neighbourhoods' box): castles and walls, ancient sites, museums, lighthouses, viewpoints, monuments (not plaques), squares, fountains, churches, parks, galleries, sights, other historic places (not roadside shrines or boundary stones), public art. Only inside the neighbourhoods, one card per place (same name within 200 m is one), at most 250 a city, rare and important kinds first.
  - Rare cards have a Greek or English Wikipedia article; its summary, cut at a sentence within 700 characters, is the story, with a link to the article (`WIKIPEDIA_SUMMARY_URL`, empty: no stories).
- **Unlocking:**
  - After each processed walk: a place unlocks when one of the walk's cells has its centre within 100 m of it. Every cell counts, privacy zones too: the album is private, like the fog. A card stays once unlocked.
  - A new card pays `place_card` (3, 30 a day) or `place_card_rare` (10, 50 a day) and one `place_cards` notice per walk; the push names no place.
  - When a city's places arrive, everyone's earlier walks there fill their albums quietly, without points.
- **Album** (owner only): `GET /places?city=` (cards by neighbourhood, locked ones with kind and place but no name, counts, rare counts), `GET /places/{id}` (an unlocked card's story in the person's language, else the other one, its source and the walk). The fog map (`GET /explore`) carries every card as a pin: a sign when unlocked, ❔ when not.
- **Achievements:** four in a "cards" group (53 in all): 10 and 50 cards, 5 rare cards, every card of a neighbourhood (at least 3). Only these show to others, like any achievement.
- **Bingo:** a "2 place cards" square joins the exploring pool from the week of 14 December 2026, so cards already dealt stay the same (tasks can now name their first week).
- **App:** `places.js` (the album with filters, each card's sheet with its story, "Show me where" on the fog map), card pins on the fog map and a link from it, Profile and Discover menus, notifications and points history open the card.
- **Help and privacy:** "What are place cards?" (el/en); a privacy policy bullet, including the OpenStreetMap and Wikipedia calls.
- **Checks:** `PlacesTest` (5): kinds and filtering with stubbed Overpass and Wikipedia, earlier walks without points, unlocking with points and one notice once, reach, the album and its languages, 404, sets and achievements, the fog pins, export and deletion, the bingo square's first week, HTTP. `AchievementsTest` counts 53. Phone test sheet rows M28–M31.

## After launch: voice coach ✅ (Android built and checked on the emulator; iOS written, not yet compiled; not yet on a real phone)
- **Native, in the recorder** (`WalkCoach.kt`, `WalkCoach.swift`): spoken updates from the recorder service itself, so they keep coming with the screen off. The phone's own text-to-speech (Android `TextToSpeech` with transient audio focus that ducks music; iOS `AVSpeechSynthesizer` with a ducking audio session and the `audio` background mode). Offline; nothing goes to the server.
  - A split every kilometre, half kilometre, 5 or 10 minutes: distance, minutes and average pace. The first update of a walk (or after a restart) only notes the step, so nothing is repeated.
  - Pause, resume and finish are announced.
  - A locked place card within 120 m is announced by its kind (never its name), once per card per walk, at most one every 2 minutes, rare cards first.
- **Plugin:** `setCoach({ config })` (settings, phrases and locked cards as JSON, kept in the walk store so a restarted service still has them) and `coachSay({ text, lang })` for the "Try it" button; Android and iOS in step (`native-check`). Android declares the `TTS_SERVICE` query.
- **App** (`coach.js`): settings on the phone (`crv.coach`); every phrase translated by the app and handed over with the language; before each walk the locked cards of the home city come from `GET /places` (cached 10 minutes). A "🔊 Voice coach" line on the walk screen opens the settings sheet.
- **Help and privacy:** "How does the voice coach work?" (el/en); a privacy policy bullet. Phone test sheet rows M32–M34.

## After launch: anti-cheat, the walk map and quick lines ✅ (server tested; Android checked on the emulator; iOS written, not yet compiled; not yet on a real phone)
- **Anti-cheat** (`WalkProcessor`, migration 0030):
  - Any stretch where the walker covers more than 3 m/s (10.8 km/h) over 2 minutes is cut out as `vehicle`: from the distance, the active time and the route, split so no line bridges it. The walking around it counts. Kept per walk as `vehicle_meters`; the app says "… km were not counted". The old checks stay (jumps over 8 m/s between fixes, a whole walk averaging over 12.6 km/h is `suspicious`).
  - Steps: the phone counts them during the walk (Android `TYPE_STEP_COUNTER` with `ACTIVITY_RECOGNITION`, read only while recording; iOS `CMPedometer` at the finish) and only the total goes with the finish (`step_count`). A walk faster than 8 km/h with fewer than one step per 2 m is `suspicious`. Below 8 km/h steps never judge, so wheelchair and pushchair walks are safe; no permission means no judgement. Asked once at the first walk; recording works without it. Both in the data export.
- **Walk map** (`walkmap.js`, plugin `track({ after })`): while a walk runs, a map under the dial with the walk's own line read from the phone's store (never the server), a dot that follows, the city's locked cards and only the buddies sharing their live walk with you (`GET /live-locations`, every 20 s). One map element lives for the walk and moves into each redraw; "Hide the map" is remembered.
- **Quick lines** in the walk chat (`pings.js`): the one invited (often the walker, after a buddy's "I'm coming too") gets "Bring me a coffee!", sandwich, water, ice cream, the dog, a jacket; the one who invited gets "OK, on my way!", "There in 10 minutes", "Where exactly are you?", "I'm here!". One tap sends a normal chat message.
- **Help and privacy:** "What does the walk map show?", "What if someone drives or cycles?" (el/en); steps in the data table; the walk map in "How we protect your location". Phone test sheet rows M35–M39.
- **Checks:** `GpsUnitTest`: a drive between two walks is cut (and the drive's time), brisk walking and a quick dash are not; the step rule.

## After launch: the battle of the cities ✅ (server tested; site checked in the browser; Android checked on the emulator; not yet on a real phone)
- **Ranking** (`CityRankingService`, migration 0031 adds two indexes on `walking_sessions`):
  - Cities against each other this month: the kilometres of every validated walk in each city (its own time zone), by every walker, joined to the people ranking or not, by active accounts. These are the city page's own "This month" totals, so a city takes part only with ≥ 5 walkers in the month and no one person is shown.
  - Two orders: total km, and km per walker (a small city can beat a big one). Equal scores share a rank. One country can be kept (ranks then count within it).
  - Each month is a new round. Last month's winner is worked out on the fly; nothing new is stored.
  - Finds the cities walked in the month in one query (a day either side covers every zone), then adds up each one's own month.
- **Site:**
  - `/explore/ranking` (before the city route, so "ranking" is never taken for a city): month, how many cities, last month's winner, tabs for the order (`?sort=avg`) and the countries in it (`?country=gr`), the table (rank, city with a link, km, walkers, km per walker), how it counts. In the sitemap.
  - `/explore`: "The battle of the cities" with the top 5 and a link. A country page links to its own cities in it when it has any.
  - A city page: "Place in the battle of the cities this month: #N of M", or that it joins with 5 walkers.
- **API:** public `GET /cities/ranking?sort=km|avg&country=GR` (ranking, last month's winner, the page link); `GET /leaderboard` adds `city_rank` (rank, of, km, walkers, km per walker) and `cities_url`.
- **App** (`leaderboard.js`): the Discover ranking card adds a 🏙️ line with the city's place and "The battle of the cities ›", which opens a sheet: last month's winner, Total km / km per walker, the cities with yours marked, "On cityrova.gr ↗" and a story card of your city's place (city, rank, km; never a person).
- **Fix on the way:** a later `.board li` shadow rule hid `.board--me`, so your own row on any board (challenges, drawn routes, tours) was not marked. `.board li.board--me` now keeps the outline.
- **Help and privacy:** "What is the battle of the cities?" (el/en); the privacy bullet on city totals says cities are compared by them. Phone test sheet row M44.
- **Checks:** `CityRankingTest` (3): 5 walkers to take part; only this month's validated walks by active accounts; both orders; a shared rank; one country; last month's winner; `/leaderboard`; the page, its orders and countries, the explore teaser, the city page line, the sitemap and the API. The access audit lists `GET /cities/ranking` as public. Full server suite: 255 passed, 0 failed. `npm run check` passes.

## After launch: no photo credit lines ✅ (site checked in the browser)
- At the owner's request, the site no longer names Pexels anywhere a visitor reads: the "Photos from Pexels…" lines are gone from the explore, country and city pages, the home page, the download panel on the info pages, the Privacy and Terms heroes and the error page (keys `explore.photo_note`, `site.photo_credit`, `site.photo_credit_one` and the `_download` partial's `credit` option removed, with their styles).
- Pexels does not require credit. The photos and their Pexels IDs stay listed above as the record of where they came from; the GeoNames credit (CC BY 4.0) stays on the explore pages.

## After launch: drives caught at any speed, "Still walking?", and the finish without the wait ✅ (server tested; Android checked on the emulator; iOS written, not yet compiled; not yet on a real phone)
- **Why:** the owner rode in a car during a walk and nothing said so, left a walk running for 8 hours, and waited a long time on "Processing the route…".
- **Drives** (`WalkProcessor`): a car above 8 m/s (29 km/h) leaves only fixes rejected as GPS jumps, so the vehicle check, which looked only at accepted fixes, never saw two minutes of them; the walk counted the slow bits around stops and the whole drive's time. The check now runs on every usable fix (lone spikes dropped, a teleport splits the run, each end of the 2-minute window the median of three fixes), its edges are trimmed to where the fixes really move faster than walking, and every fix inside is marked `vehicle`. The walk reports the metres driven (`vehicle_meters`), and the app's existing "🚗 … km were not counted" shows. A test drive at 50 km/h with a red light: old 531 m walked, 12 min, 0 m driven; new 468 m walked (of 480), 6 min, 4.2 km driven.
- **Standing still** (`WalkProcessor`): 5 minutes or more within 50 m of one spot is cut from the time, and its GPS jitter from the distance (the first and last fix stay, the rest are `still`). It also stops a walk left running from feeding minutes challenges. A test of 240 m then 8 hours of indoor jitter: old 60 km and 352 minutes, new 212 m and 3 minutes.
- **"Still walking?"** (`WalkWatch`, Android `WalkTrackingService`, iOS in `WalkTracker.swift`): no move of more than 50 m for 15 minutes → a notification with "End walk" (the walk ends where you stopped) and "Keep going" (no more questions until you move). Unanswered for an hour → the walk ends by itself at that moment, with a notification. A drive (faster than 10.8 km/h over two minutes, twice in a row) → "Riding something?" with "Pause" and "End walk". Only on the phone; nothing is sent. Own channel "Walk alerts". The walk screen shows the same as a banner with buttons (`finish({ at })`, `keepWalking()`). iOS shows the notification without buttons. Debug builds: `adb shell run-as gr.cityrova.app touch files/watch-fast` asks after 1 minute and ends after 3.
- **The finish without the wait:** the walk's job ran at the worker's next cron minute, after housekeeping. `AfterResponse` now lets the finish request process it right after the phone has its answer (LiteSpeed's `litespeed_finish_request`, PHP-FPM's `fastcgi_finish_request`), through `Worker::runNow`, which claims that one job (`Queue::reserveId`) so the cron worker never runs it twice and still picks it up if this never happens (Apache/XAMPP).
- **Help:** "What if someone drives or cycles?" adds the warning on the phone; new "What if I forget to end a walk?" (el/en). Phone test sheet rows M45–M48.
- **Checks:** `GpsUnitTest`: a 50 km/h drive with a red light, a drive-only "walk", stale first fixes 3 km away (no drive), 8 hours standing still, a 3-minute stop that still counts. `GpsEngineTest` processes its walk through `Worker::runNow` (once only; a job a worker holds is left to it).


## After launch: play — "Walk with me?" in one tap, the mission of the day, racing your past self, city battle nudges ✅ (server tested; Android checked on the emulator; iOS coach written, not yet compiled; not yet on a real phone)
- **"Walk with me?" in one tap** (`pings.js`): the new-invitation screen opens with six ready invitations (🚶 Walk now? Who's coming?, ☕ Coffee and a walk?, 🌅 Sunset walk?, 🐕 Walking the dog, 🌊 By the sea, 🍦 Ice cream). One tap sends it to all Walking Buddies with the person's city and one hour; the full form stays below ("Or write your own"). An invitation to all you already have open is said instead of sending. Those invited get a third answer, "⏱️ In 15′": an "I'm in!" plus a chat line "⏱️ I'm in! There in 15 minutes". The push notification itself still has no buttons (it is a plain FCM notification; buttons would need our own messaging service); a tap opens the invitation with the answers on top.
- **Mission of the day** (`MissionService`, `MissionController`, migration 0032 `user_missions`, `play.js`): "🎲 Give me a mission" on the Walk screen draws one of seven missions measured from what a walk already records: 2 km, 30 minutes, 25 new fog cells, a new place card, a Moment, a loop (ends within 150 m of the start, ≥ 800 m), 1 km from the start as the crow flies. One per person and local day, one re-draw (not yesterday's, not the same). The first validated walk that finishes after the draw, that day, and meets it completes it, in `WalkProcessJob` after the fog and the place cards: 15 points (`mission`, 15 a day), a `mission_done` notification (pushed). `GET|POST /missions/today`, `POST /missions/today/reroll` (409 `MISSION_DONE` / `MISSION_NO_REROLL`). In the data export and removed with the account. `ExploreService::walkNewCells()` is the fog count it shares with `explore_new`.
- **Race your past self** (`play.js`, `coach.js`, `WalkCoach` Android and iOS): "👻 Race your past self" picks one of the last 15 validated walks of 500 m or more (on the phone only, for one walk). During the walk the screen shows "👻 0:40 ahead of / behind your past self" against that walk's average pace at the same distance; past its distance, who won. The coach adds the same at each of its steps and says who won once the distance is passed, even with the coach itself off (then only the race). The result under the dial says who had the faster pace.
- **City battle nudges** (`CityRankingService::nudge`, in housekeeping): once a day after 17:00 (home market zone), from the 3rd of the month, a city within 10% (or 1 km) of the one just above it in total km tells its people: home city, a validated walk in the last 30 days, the new setting on (`user_privacy_settings.city_battle_nudges`, Settings: "Notify me when my city closes in…"), and no such notice in the last 3 days. `city_close` notification, pushed ("Chania is only 3.4 km ahead of your city!"), opens the battle sheet over Discover (app view `cities`).
- **Fix on the way:** the Walk screen redraws with every GPS update, so a card filled after a fetch must fill the box that is on screen now (`mission()` does).
- **Help:** "What is the mission of the day?", "How do I race my past self?", "How do I ask my friends for a walk right now?", and the nudge in "What is the battle of the cities?" (el/en). Phone test sheet rows M49–M52.
- **Checks:** `PlayTest` (5): draw, one re-draw, then 409; only a walk after the draw that meets it, points and notice once, export and purge; every check (time, loop, far, moment, place); the API, signed in only; the nudge to the city behind once, not to those who turned it off, did not walk or lead, once a day and at most every three days. Full server suite: 263 passed, 0 failed. `npm run check` passes. On the emulator: the one-tap invitation, draw and re-draw, the race ("4:14 ahead", spoken "You are 3 min 52 seconds ahead…", "You beat your past self"), the mission done by the walk, the setting, and a `city_close` notification opening the battle sheet.

## After launch: treasure chests and partner shops' coupons ✅ (server tested; Android checked on the emulator end to end; not yet on a real phone; the partner terms need a lawyer's look before they go live)
- **Treasure chests** (`RewardService`, `RewardController`, migration 0033 `user_chests`, `chests.js`): the first time the app asks with a position on a day (the start of a walk), three chests are drawn 250–1,200 m around it on OpenStreetMap landmarks (`city_places`) the person has not walked by yet (fog cells), 150 m apart, falling back to points on the ring. A partner shop within 2 km with a live chest offer (and the person under that offer's limit) gets one chest at the shop, named after it. During a walk the Walk screen shows the nearest chest and the map shows them (🧰 / 🎁). Within 35 m the phone asks "You found an offer chest from «shop»! Tap to open it"; the tap plays a 5-second full-screen opening (the lid flies open, gold coins burst out for 3 seconds; 1.5 s without coins for reduced motion) while `POST /chests/{id}/open` checks a walk is running, the position is within 40 m and the walk's latest uploaded fix (≤ 15 min old) is within 600 m. Points `chest` (5–15, 40 a day), and the coupon. Kept 30 days, in the export, removed with the account.
- **Coupons** (`user_coupons`, `coupons.js`): "🎟️ My coupons" on the Walk screen; a coupon shows the shop, the offer, a QR (server SVG of `/m/c/{code}`), the 8-character code and a running clock. Each offer sets how many one person can get (1–10 a week, a month or for the whole offer; one a month by default, migration 0034); each is used once, good for the offer's `valid_days`.
- **Sponsored achievements**: an offer with `achievement_code` gives its coupon to whoever unlocks that achievement with the shop's city as profile city, with a `coupon_won` notification (pushed). The achievements screen marks such ones with 🎁 and "A gift from … when you unlock it".
- **Partner shops** (`merchants`, `merchant_offers`): Admin → Shops (`merchants.manage`: super admin, admin). The website's interest form (`/partners`, honeypot and 5 an hour per IP) makes a lead. The team makes a shop active with a free start of 3, 6 or 12 months (`free_until`) or a paid period (`paid_until`, invoiced outside the app), sets its city and coordinates, and emails it the link to its own page (`/m/{token}`, a 128-bit secret; "New link" replaces it). There the shop makes its offers (what, terms, how many coupons, how many per customer, dates, days valid, in chests and/or for an achievement) which wait for the team's one-click approval, pauses or ends them, redeems coupons by code or by scanning the customer's QR with the phone camera (the page remembers the shop in a cookie, so `/m/c/{code}` opens ready to confirm), and sees counts only. An offer is live while the shop is active, inside its free or paid period, the offer approved, in its dates and with coupons left.
- **Website**: the "For businesses" page (`/partners`, in the header, footer, sitemap and "Where to next?") with how it works, the free start, the interest form and the partner terms (`#terms`). The user terms gain "7. Treasure chests and coupons" (terms version 2026-12-12). Help: "What are treasure chests?" and "How do I use a coupon?".

## After closed testing: the safety check-in says who does not see you, and "First steps" that end ✅ (server tested; app screens checked in a browser with a fake recorder; not yet on the emulator or a real phone; not released)
- **Why:** found while checking the closed testers' report. The full list is `docs/TESTER_FEEDBACK_TODO.md`.
- **Safety check-in** (`LiveLocationService::share`, `applySafetyPreset` in `app.js`): one chosen person who had stopped being a buddy made the server refuse the whole list, and the app hid it, so nobody saw the walk while the switch showed on. The server now leaves that person out and names them in `skipped_ids`; a list with nobody left is still 422. The Walk screen names who sees the walk, and warns when someone or everyone does not. Without a connection it says so and tries again every 30 seconds. It is set once per walk, so a restart no longer brings back sharing the walker stopped by hand.
- **Per account:** the safety check-in, its people, the cheers setting and the closed "First steps" are kept per account on the phone (`own()` in `app.js`), not handed to whoever signs in next. Old values go to the account signed in at the update.
- **"First steps":** the first walk is ticked (it read `length` of a Set), the card ends when all is done or after three days with a walk, and has a new step, the first Walking Buddy. It and the XP card are readable in dark mode.
- **Checks:** `PostMvpApiTest` covers the mixed list. Full server suite: 300 passed, 1 failed (`PointsApiTest`, only in the early morning: its walk also unlocks "early bird"). `npm run check` passes. Phone test sheet rows M56 and M57.

## After closed testing: Back asks before leaving ✅ (checked in a browser and on the emulator with a real recording; not yet on a real phone; not released)
- **Exit question** (`hardwareBack`, `confirmExit` in `app.js`): on the Feed, sign-in and the pending deletion screen, Back asks before it leaves the app. During a walk, or a paused one, Exit calls `minimizeApp()` and the recording goes on. Back also closes the chest opening, and waits for the first screen.
- **Unsaved text** (`leave.js`): Back, "‹ Πίσω", the sign-up links and the tabs ask before they throw away what was typed in a form, or a drawn route. In sheets only longer texts count. A sheet's own "Άκυρο" closes at once.
- **`confirmSheet()`** is the app's own yes or no question; `sheet(html, { over: true })` opens over another sheet.
- **Checks:** `npm run check` passes. Emulator: Cancel stays, Exit closes the app, a recorded walk went on gaining distance in the background and was on the Walk screen after opening again. Phone test sheet rows M58 and M59.

## After closed testing: an introduction for new accounts ✅ (checked in a browser, and from Settings on the emulator; not yet on a real phone or with a screen reader; not released)
- **`walkthrough.js`:** seven steps over the real screens (Feed, Discover, Walk, Map, Profile), with the part they talk about and its tab lit up. Next and Skip on each step; Android's Back goes one step back. The last step opens the profile at the city.
- **When:** `introOnce()` on the Feed, once per account (`crv.intro.<id>`), only for accounts up to 14 days old without walks, and not during a walk. Any other change of screen (a tapped notification, a link, a sign-out) closes it through `introLeft()` in `render()`, and it comes back on the next Feed. The announcement and `celebrate()` wait for it. Again from Settings.
- **Hints:** `hint(key)` on Walk, Map, a Walking Club and the Safety Center, for those who saw the introduction, until they close them.
- **Checks:** `npm run check` passes. Browser: new, older and walking accounts, shared link, no connection, both languages, dark mode, 320 px, landscape and larger text. Phone test sheet rows M60 and M61.
- **Found here:** the sign-out bug of the next section.

## After closed testing: nobody is signed out for no reason ✅ (server tested; checked on the emulator; not yet on a real phone; not released)
- **Why:** the server replaces the refresh token at each renewal, but Android's WebView writes `localStorage` to disk late (more than a minute was seen). An app closed in between opened with the replaced token, which counted as stolen: signed out. The app also signed out when a renewal only failed to reach the server, or got a 429 or 5xx.
- **Server** (`TokenService::refresh`): a replaced token is accepted while its replacement has never been used; the replacement becomes `superseded`. Once a replacement is used, or a superseded one is presented, it is reuse as before and the device family ends. After a sign-out, a password change or an admin revoke there is no way back. Renewals of one person run one at a time. No migration. Installed versions get this part with the deploy.
- **App:** `keep.js` keeps a copy of the session in IndexedDB, on the disk at once; `restoreSession()` takes the newer copy at launch. `refresh()` tells "refused" (401, 403) from "not reached", and only the first signs out, also for the recorder's `authRequired` during a walk.
- **Checks:** `AuthFlowTest` has the new cases (301 passed, 1 failed: the "early bird" test that depends on the hour). Emulator, with the app force-closed within seconds: after signing in, after a renewal and after signing out; also a renewal with no connection, with a busy server, with the old app's stale token, and a refused session. Phone test sheet rows M62 and M63.

## After closed testing: help and contact in Settings ✅ (checked in the browser; not yet on a real phone; not released)
- Settings has a "Support" group: Help and FAQ, Contact us (`/about#contact`), Terms of use, Privacy policy. They open in the phone's browser.
- **Fixed on the way:** `siteUrl()` named the language only for English, so someone using the app in Greek on an English phone got English pages (Terms, Privacy, safety guide). It now always names it.
- **Checks:** all four pages in both languages, light and dark, down to 320 px. On the emulator a tap hands the right address to Chrome; coming back with Back was not checked there. Phone test sheet row M64.

## After closed testing: new Google Play texts ✅ (in the files; not yet in Play Console)
- New title, short and full description in Greek and English (`cityrova-app/fastlane/metadata/android/`), built on what people search for and covering the features added since launch.
- **Corrected:** the old text said buddies can see where you are only during a walk, but "Show where I am" also works outside one. Curated routes are out: Heraklion and Athens have none yet.
- **Store images:** caption 3 no longer promises curated routes. Chests and coupons are in the description and in captions 4 (Greek) and 7: the owner confirmed that real shops will give them. The app screens inside all eight images were taken again on 2026-12-24, in Greek and English, with made-up accounts on the local server (removed afterwards). The website has the same new screens, plus Discover, the "Πάμε μια βόλτα;" page and the new group walk form: ten per language at 540 × 960 WebP. The picture descriptions on the home, How it works, Organisers and Cities pages now say what the new screens show. Pushed on 2026-12-24.

## App 0.20.0 (versionCode 37) released to internal testing ✅ (not yet in closed testing, not yet tried on a real phone)
- Released to Play internal testing on 2026-12-24, 11:23, with the notes in both languages. Closed testing still has 36 (0.19.5), from 18 December. Play's only warning is the known one about native debug symbols.
- Carries everything under "After closed testing" above, and the XP levels, eligibility rules and guide applications of commit `1336115`. "What's new" is `changelogs/37.txt` in both languages.
- Settings shows the build's own version (`AppPlugin.getInfo()`), no longer a fixed "0.9".
- **Checks:** `npm run check` and `npm run release-check` pass; same upload key as 0.19.5; the files inside match `www/`. Emulator: the signed 0.19.5 updated to the signed 0.20.0, which opens and asks on Back; the test build shows the version in Settings.

## Privacy gaps found by the Data safety check ✅ (live since 2026-12-24; the chest change is in app 0.20.1)
- Raw GPS points are deleted 90 days after the walk; distance, time and route stay (migration `0041_points_retention.sql`).
- Account deletion also deletes the guide application, and the migration does it for accounts already deleted.
- The app sends the position for `/chests/today` in the body of a POST; the old GET still works for versions up to 0.20.0.
- Privacy policy, Greek and English, version 2026-12-24: chests, coupons, partner shops, guide applications, "near me", the age group, and the 90 and 30 days.
- **Checks:** the full server suite passes (303), with a new test for old walks and privacy zones; `npm run check` passes; the policy page was looked at in Greek on phone and desktop widths. The chest request was checked with the app's own code and a made-up position, not on a phone. Live: the policy text matches in both languages and `POST /chests/today` answers; that migration 0041 ran there is not confirmed (admin, Jobs, run the housekeeping: it fails if the column is missing).

## App 0.20.1 (versionCode 38) released to internal and closed testing ✅ (not yet tried on a real phone)
- Released to Play internal testing on 2026-12-24, 12:23, with the notes in both languages. Sent to closed testing (Alpha) the same day, full roll-out, in place of 36 (0.19.5). Google approved it the same day: released to the closed testers at 12:55. Play's only warning is the known one about native debug symbols.
- Carries the chest change: the position for `/chests/today` goes in the body of the request. Nothing else in the app changed since 0.20.0.
- "What's new" (`changelogs/38.txt`, both languages) keeps the 0.20.0 text and adds one line, because closed testing still has 0.19.5.
- **Checks:** `npm run check`, `npm run release-check` and the Android unit tests pass; same upload key as 0.20.0; the APK and the bundle hold the new `chests.js`. Emulator, test build, local server: a made-up walk got its three chests, found one and opened it (+10 points), and the server log has no address with a position. The signed 0.20.0 updated to the signed 0.20.1 and opens.
- The test build needs Android's local network permission to reach the local server: `adb shell pm grant gr.cityrova.app android.permission.ACCESS_LOCAL_NETWORK`.

## App 0.21.0 (versionCode 39): the "Follow the line" look ✅ (in internal and closed testing; tried on the emulator; not yet on a real phone or an iPhone)
- Released to Play internal testing on 2026-12-24, 21:50, with the notes in both languages (`changelogs/39.txt`). Promoted to closed testing (Alpha, full roll-out) and sent for Google's review the same day, 22:23; approved and available to the closed testers at 22:39, in place of 38 (0.20.1). Play's only warning is the known one about native debug symbols; no supported device was lost.
- **Why:** the app felt overwhelming to a new user and dull: much text, few pictures. The owner chose this look out of three. Every screen that could be opened before still can; the server did not change.
- **Feed** (`www/home.js`): one photo card suggests one thing to do now, picked by `choose()` from what is going on (someone sharing where they walk, a walk invitation, today's group walk, find a buddy, a ready route, or just a walk). The pink line (`routeLine()`) runs from it through a newcomer's three first steps, later the last seven days, down to two photos: the newest posts, or two ready routes for someone whose feed has none. The ＋ button starts an invitation, a post or a group walk. Messages are in the header.
- **Discover** (`www/explore.js`): three photo doors (Walks, People, Clubs) under one search; the long list is behind the first two.
- **Walk:** always dark, one big Start, switches for Safety and Cheers, the game extras folded. During a walk, "＋ Walk moment" and the live location are right under Pause and Finish.
- **Profile** has two sides, Me and Game. Game (`www/playhub.js`) is the one home of bingo, squads, challenges, coupons, place cards, the fog and achievements.
- **First steps** went from five to three: finding a buddy is what the big card suggests, clubs are a door in Discover.
- **Fixed on the way:** someone without a city was shown the first city of the list (Klagenfurt); the app now asks. "Ξεμένουν" is now "Απομένουν".
- **Fonts and photos** (`www/fonts/`, `www/img/`): Sofia Sans and Sofia Sans Extra Condensed (OFL, licences beside them). Of the ten photos, `sea`, `sea-wide`, `street` and `laugh` are the AI-made ones of the store listing and the rest are from Pexels; Settings says so. The APK went from 2.3 to 3.0 MB.
- **Still open:** clubs and group walks have no cover photo of their own (needs a small server change); the store screenshots and the website still show the old look.
- **Checks:** `npm run check` and `npm run release-check` pass; same upload key as 0.20.1. Browser: the main screens in both languages, light and dark, from 320 px. Emulator, test build and a throwaway server: sign-in, the five tabs, and a walk recorded, paused, resumed and finished; small layout fixes after that were checked in the browser only. The signed 0.20.1 updated to the signed 0.21.0, which opens to the sign-in screen.

## App 0.22.0 (versionCode 40): a more social CITYROVA ✅ (server live and app in internal and closed testing since 2026-12-25; tried on the emulator; no results from a real phone or an iPhone yet)
- Released to Play internal testing on 2026-12-25, 07:57, with the notes in both languages (`changelogs/40.txt`). Promoted to closed testing (Alpha, full roll-out) and sent for Google's review the same day, 08:33; approved and available to the closed testers at 08:44, in place of 39 (0.21.0). Play's only warning is the known one about native debug symbols; no supported device was lost; an update from 0.21.0 is about 339 KB.
- **How it was decided:** two rounds of ideas with Antigravity, a plan in three releases that the owner approved, a design check before the work and a review after it. **Permanent club chat is on hold** (owner's decision): replies under a club's posts may be enough. Left out on purpose: ranking by algorithm, stories, online dots, reposts, birthdays, "crossed paths".
- **The order matters:** the server goes live first, then the app. The old app keeps working with the new server; the new app does not work fully with the old server.
- **The Feed goes on with your city** (`Post/CityFeed`, `www/feed.js`): posts of your own people first, then the city's (audience "My city", or public), its next group walks, new clubs and the photo theme of the week, then older posts. Newest first, loaded while you scroll; Back finds it where you left it. "My city" follows the city a person declares, can change three times a month, and is never offered for a post with a route.
- **Talk** (`Post/PostSocial`, `MentionService`, `www/threads.js`, `www/postparts.js`): replies one level deep, hearts on comments, @mentions (Walking Buddies, members of a shared club, people already in the thread), the last two comments under a card. Reactions show who; older ones and those from old apps are counted without a name.
- **After a group walk** (`Event/RecapService`, `www/recap.js`): who came with Follow buttons, "I'd come again" (only the organizer sees it, and it brings an invitation when the walk is repeated), and one shared recap: nobody is named without saying yes, only the one who took a photo can add it, and the meeting point never shows.
- **Also:** a question with votes for organizers and club staff (counts, never names), a place from your place cards on a post, walks to remember that only you see (Settings can turn them off), "followed by" on profiles, a page on the web for public posts of public profiles (`/p/{id}`, not for search engines), and a prompt to write something after a walk.
- **Fewer notifications:** many about the same thing are one; comments and cheers ring at most every half hour; reactions wait for one push in the evening.
- **Database:** `0042_city_feed.sql`, `0043_shared_walks.sql`, `0044_polls_memories.sql`. Privacy policy (2026-12-25) and help are updated in both languages; the Data safety form needs no new answers.
- **Fixed on the way:** white text on white buttons in dark mode (also in 0.21.0); an answer cut off by a poor connection showed a technical English error (also in 0.21.0): the app now asks once more, then says there is no connection; a test that failed every night between midnight and four.
- **Antigravity's review:** 29 findings, each checked against the code; most were right and are fixed with tests where the server was concerned (blocked people counted in pushes, mentions that outlived a narrower audience, the wrong audience on a slow connection, and others).
- **Known limits:** in an old app a recap without text shows only its photos, and a question shows without its answers. The city part of the Feed reads backwards through all recent posts; with many thousands of posts a month it will need its own index.
- **Checks:** all server tests (330), `npm run check` and `npm run release-check` pass; same upload key as 0.21.0. Browser, with a throwaway server: every new screen in Greek and English, light and dark, 320 to 390 px, with 130% text and with a lost connection. Emulator, test build and the same server: the Feed to its end, Back to the same spot, a reply with an @mention typed on the phone's keyboard, the composer, and a recorded walk with the new prompt after it. The signed 0.21.0 updated to the signed 0.22.0, which opens.
- **Live check (2026-12-25, right after the push):** cityrova.gr ran the new version 11 seconds later and updated its database by itself. All 43 pages of the sitemap and the open API addresses answer without errors. The four public posts that now have a page of their own show only what was already on their author's public profile, with `noindex`. What needs a sign-in (the Feed, replies, recaps) was not tried on the live site.
- PHP's built-in server sometimes loses the last byte of an answer on the way to the emulator (Apache does not), so an odd "no connection" there is not the app.
- **Not tried yet:** a real phone, an iPhone, real push notifications, a screen reader. The phone sheet has a new part N for this (`docs/PHONE_TEST_SHEET.md`).

## App 0.23.0 (versionCode 41): buttons that fit every screen, and features that are easy to find ✅ (app only, no server change; in internal testing since 2026-12-25, sent to closed testing the same day; checked in a browser and on the emulator; not yet on a real phone or an iPhone)
- Released to Play internal testing on 2026-12-25, 09:25, with the notes in both languages (`changelogs/41.txt`). Promoted to closed testing (Alpha, full roll-out) and sent for Google's review the same day, 09:28, in place of 40 (0.22.0). Play's only warning is the usual one about debug symbols.
- **Why:** the owner asked for a full audit of the app together with Antigravity. The findings were agreed in three rounds and the owner approved all four phases.
- **Nothing leaves the screen:** a row of buttons too wide for the phone used to widen the whole page and push the "Profile" tab off it (a planned route, a guide's tour). The rows wrap now, the page cannot widen, buttons are at least 44 px, and the tab bar steps aside while someone types a message.
- **One button layout** (`www/actions.js`): person, group walk, club, squad, challenge, planned route and conversation have one main button, two to four tiles with icons, and the rest under "⋯", with the dangerous ones last. Every question is the app's own sheet now, none is the system's.
- **Easier to find:** "What can I do here" (`www/features.js`, Profile and Settings) lists every feature with a search. A new screen gets a row there. The introduction goes through the five tabs in six steps; people who had the app before it get three hints on the Feed, one a day, never during a walk.
- **Settings** (`www/settings.js`) are grouped, with a password change, cheers and who sees new posts. A switch goes back when it could not be saved.
- **Walk:** the screen is no longer rebuilt on every location update; only its numbers change (`data-now`). Ready routes have "Walk it": shown on the map during the walk, on the phone only, with no time in a ranking.
- **Sign-up** has three steps, "Show" on passwords, and Google on top. A challenge's title and description can be changed. Group walk filters are one sheet, and choosing a city there works again.
- **Fixed on the way:** maps open at the person's own city instead of Heraklion; points name the mission, chests and walks together; chests put off stay put off after leaving the Walk tab; "Copied" is said only when something was copied; the level and guide badge refresh.
- **Android's larger system text** also enlarges letter sizes given in `vw`; `--fvw` in `app.css` divides that out.
- **New check:** `npm run check:layout` opens 62 screens in a headless Chrome at 320, 360 and 412 px and with 130% text, in both languages, in about 15 seconds. It needs no server (`scripts/layout-fixtures.json` holds recorded answers with invented people); the script says how to record again.
- **Checks:** `npm run check`, `check:layout`, `release-check` and the Android unit tests pass; same upload key as 0.22.0. Browser: every "⋯" menu, all sheets, contrast in light and dark. Emulator (Android 17, 360 dp, 130% system text): 18 screens and a recorded walk with a pause, typing with the keyboard open and the finish. Antigravity reviewed the changes: four findings, all fixed.
- **Not tried yet:** a real phone, an iPhone, a screen reader.

## App 0.23.1 (versionCode 42): the fixes of the UX audit, in the phone app ✅ (in internal testing since 2026-12-25, sent to closed testing the same day; tried on the emulator, not on a real phone)
- Released to Play internal testing on 2026-12-25, 18:00, with the notes in both languages (`changelogs/42.txt`). Promoted to closed testing (Alpha, full roll-out) and sent for Google's review the same day, 18:10, in place of 41 (0.23.0). Play's only warning is the usual one about debug symbols.
- **Route planner:** Undo takes back any change (add, move, remove, loop, clear). Save waits for the line of the points on the map; before, it could keep the previous line.
- **Windows and numbers:** four windows use the shared `sheet()`; km follow the language (35,3 in Greek). A second open invitation cannot be sent: its buttons are off while one is active. The rest of the audit's changes are for the browser only (`web`, `desk.js`).
- **Checks:** `npm run check`, `check:layout`, `release-check` and the Android unit tests pass; same upload key as 0.23.0, and it installs over it. Emulator (Android 17): sign-in, a route drawn by touch, Undo, save, "Walk it".
- **Emulator:** Android 17 needs more than the AVD's 2 GB, or it closes apps at random: start it with `-memory 4096 -gpu host`. The debug build needs `pm grant gr.cityrova.app android.permission.ACCESS_LOCAL_NETWORK`.

## Random errors on Home: the hosting's limit of database connections (server and web app, 2026-12-25; the phone app gets the second part with its next version)
- **What was wrong:** Hostinger lets in about 20 new database connections a second and refuses the rest with `[2002] Operation not permitted`. Home asked for 24 things at once, so random ones answered 500; when it was the feed, Home said "something went wrong on our side" until a refresh. XAMPP has no such limit.
- **Waiting instead of failing** (live, commits 8f742ec and 18f3af7): `Database::patiently()` tries again for up to 3 seconds when there is no room. On cityrova.gr, 24 and 36 requests together all pass; before, 4 and 16 of them failed.
- **Fewer requests:** `GET /api/v1/batch?get[]=/pings&get[]=/squads` answers several small reads with one connection, each through the router with its own checks and limits. `api()` in `app.js` puts together what is asked for at the same moment. The list of allowed reads is in `BatchController.php` and in `BATCH` of `app.js`; a test compares them. A server without the address, or a failed batch, makes the app ask one by one. `/profile/me` is asked once instead of three times. Home starts with 9 requests instead of 24.
- **Checks:** `BatchApiTest` (every part answers as it does alone; refused addresses; signed out), the other API tests, `npm run check`, `check:layout`, and Home, Squads, Bingo and Map in a browser on the local copy.

## Answers to walk invitations as a card on top (2026-12-25)

The owner's idea: with the app open, see at once that a buddy is coming, and tell them "I saw it, I am waiting for you". Chosen design: the card from the top.

- **Card** (`www/answers.js`): "Νίκος: Μέσα!" over any screen, with "Το είδα, σε περιμένω", the chat and ✕. It stays until one of them is pressed; nothing is said by itself. Several "Μέσα!" share one card, "Ίσως" come after them. It waits while a sheet, a chest or the introduction is open. A closed card stays closed on that device, and the invitation's own screen keeps the button.
- **The other side**: "Μαρία: Το είδα, σε περιμένω!" for 7 seconds with no button, a push and a bell entry (`ping_seen`), and a line on the invitation's screen. Once per answer; a changed answer starts again.
- **Server**: migration 0045 (`walk_ping_responses.seen_at`), `GET /pings/pulse` (also in `/batch`, so it adds no request to Home) and `POST /pings/{id}/seen`.
- **How often it asks**: every 5 s in the 10 minutes after the last news, then every 20 s, only while an answer or a "seen" may still come (`poll_after_ms` null stops it), never in the background. This is for Hostinger's limit on new database connections.
- In the Android app an arriving `ping_response` or `ping_seen` push makes the card ask at once instead of showing the plain banner.
- **Checks:** server tests for the whole round and for strangers; in a browser with four test accounts: light, dark, 320 px, computer width, on Home and on the invitation's screen, closing, signing out. Not tried on a phone.

## An invitation to the buddies you pick (2026-12-25)

- **Screen** (`viewPingNew`): "Σε ποιον;" comes first and holds for the ready lines and for the person's own words: all Walking Buddies, or the ones picked by name (a search box from 12 up). From a profile, that person is already picked. One picked person is the invite to one as before.
- **Rules**: 2 to 20 buddies. Only they and the author see it; only the author sees who was asked and who has not answered, the others see how many. The chat opens to those who answer. One active invitation of this kind at a time, next to one to all and those to one person.
- **Server**: migration 0046 (`walk_pings.is_group`, `walk_ping_invitees`), `POST /pings` takes `invitee_user_ids`, a ping has `invited_count` and, for its author, `invitees`. The mark on the ping itself keeps it from opening to all buddies if its people are gone. Blocking and account deletion take the person off; the data export lists the names.
- `GET /pings/pulse` stops once everyone picked said "Μέσα!" and heard back.
- **Checks:** a server test for the rules, and a browser with 14 test buddies: 320, 390 and 1280 px, light and dark, the author's and an invited person's side. Not tried on a phone. The Android app gets the picker with its next version; until then it shows such an invitation like one to all, only to the people picked.

## The new invitation is a poster (2026-12-25)

- **Screen** (`viewPingNew`): the picked idea fills the top as a photo with its words; six small photos change it, then who it is for, then one Send button that says to whom. Before, one tap on a line sent it at once.
- "Γράψε τη δική σου" swaps the ideas for the form (own words, area, city, how long). The ready ideas now also show when the screen opens from a person's profile; for one person the first line reads "Πάμε βόλτα τώρα;".
- **Photos:** the app's own, plus `dogs-tall.webp` (the same photo with more road under it, so that the words do not cover the dogs) and `icecream.webp` (Pexels 18951421, free licence, downloaded with the owner's OK, cropped, camera data removed). App 0.24.0 still has a stand-in for it, `stroll.webp`; the web app and the next phone version have the real one.
- **Checks:** a browser with test accounts at 320, 390 and 1280 px, light and dark: to all, to two, to one from a profile, own words, nobody picked, an invitation already open. Not tried on a phone.

## App 0.24.0 (versionCode 43): walk invitations in the phone app (in internal testing since 2026-12-25, 21:37; sent to closed testing the same day, 21:54)

- Brings to the phone what the web app already has: the answer card, choosing buddies, the poster, and Home's fewer requests. Notes in both languages: `changelogs/43.txt`.
- **Poster:** each photo has its own framing for a phone and for a computer's wide strip (there, heads were cut off, and the sunset showed only water). It is a little shorter, so that the Walk button does not cover "Γράψε τη δική σου".
- **Checks:** `npm run check`, `check:layout`, `release-check` and the Android unit tests pass; same upload key, and it installs over 0.23.1. Emulator (Android 17), debug build with test accounts: an idea picked, sent to two of three, one answered, the card, "Το είδα, σε περιμένω". The signed build was only opened there. Not tried on a real phone.
