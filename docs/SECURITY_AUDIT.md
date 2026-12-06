# CITYROVA security audit (Phase 7)

Date: 2026-12-06. Scope: the `/api/v1` API, the `/admin` panel, public web pages, and the Android app's handling of links and settings.

The audit is mostly automated, so it re-runs with the test suite: `tests/Http/AccessAuditTest.php` and `tests/Unit/ReleaseUnitTest.php`. A manual review covers what the tests cannot reach.

## 1. Automated access audit (`AccessAuditTest`)

The test reads every route from the router itself: 187 routes, 134 under `/api/v1` and 27 under `/admin`. Nothing is listed by hand, so a new route that isn't covered fails the build.

| Check | What it proves |
|---|---|
| **Route guards** | Every API route except a short public list (health, cities, map config, and the sign-up, sign-in, refresh and password-reset endpoints) carries `ApiAuth`. Every `/admin` route except login/logout carries `AdminAuth` with a permission. Every route with an `{id}`, `{slug}`, `{username}` or `{token}` is either in the cross-user matrix or in an allowlist with a written reason (19 entries). |
| **Cross-user matrix** (73 calls) | User A owns one of everything: walk, route, moment, privacy zone, posts, comment, private club with a pending request, ping, private walk event with chat, media, draft team route. A stranger (B) and a user A has blocked (C) then try every read and write on A's objects. Every call must answer 403 or 404. An md5 fingerprint of A's rows in 21 tables must be unchanged afterwards. Positive checks confirm the owner's calls still work. |
| **Unauthenticated sweep** | Every protected API route answers 401 without a token. Each parameter placeholder is filled to match its route pattern. A forged `alg=none` token is refused. |
| **Admin RBAC** | A moderator account gets 200 on exactly the admin pages its role grants and 403 on the rest, computed from all `AdminAuth` permissions in each route's stack. |

### Findings and fixes

| # | Finding | Severity | Resolution |
|---|---|---|---|
| 1 | `GET /api/v1/clubs/{id}/posts` answered **200 with an empty list** to non-members of a private club. The post visibility filter hid the posts, so nothing leaked, but the endpoint relied on that filter alone. | Low (defence in depth) | `ClubService::requireContentAccess`: private club content is now **403 `clubs.members_only`** for anyone who isn't an active member. |
| 2 | `DELETE /api/v1/posts/{id}/save` answers 200 for any post id. | None | By design: it deletes only the caller's own bookmark, answers the same for any id (no existence oracle), and must keep working for a post that has since been hidden. Allowlisted with this reason. |

No other call in the matrix succeeded across users.

## 2. Manual review

**SQL injection**
- All queries use PDO prepared statements.
- `ReleaseUnitTest` scans `src/` for every value spliced into SQL text and fails on any name not reviewed below. Each reviewed one is either:
  - a placeholder list built by `Database::in()`;
  - a fixed SQL fragment with named parameters (`$where`, `$vis`, `$box`, `$sets`);
  - a table name chosen by a `match` or a constant map.
- No request value reaches SQL text. Page sizes are cast to `int` through `Cursor::limit`.

**Authentication**
- Argon2id password hashes.
- JWT access tokens: HS256 only, 15 minutes; `alg=none` and other algorithms are refused.
- Refresh tokens rotate with reuse detection, which revokes the whole device family.
- Login is rate-limited per IP (30 in 10 min) and per email (8 in 15 min).
- The whole API is throttled per client (300 requests a minute).

**Web**
- CSRF tokens on every form.
- CSP without `unsafe-inline` for scripts. `frame-ancestors 'none'`. `no-store` on admin, account and API responses.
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

**Android app**
- `allowBackup=false`.
- Release builds allow HTTPS only (cleartext only in the debug network config, for `10.0.2.2` and `localhost`).
- The API server is fixed per build. The "API server" setting exists only in debug builds.
- `loggingBehavior: none`, so no request bodies reach logcat.
- App Links are verified through `/.well-known/assetlinks.json`, so other apps cannot claim the URLs.
- The debug-only `crv_referrer` intent extra is ignored in release builds (checked through `FLAG_DEBUGGABLE`).

## 3. Production preflight

`php bin/console.php preflight` exits 1 unless all of the following hold:
- production env, debug off;
- HTTPS root URL;
- secure cookies/HSTS;
- a long JWT secret;
- well-formed App Link fingerprints;
- SMTP mail;
- no development admin in `.env`;
- HTTPS map tiles;
- writable storage;
- GD with FreeType, and the share-image fonts present.

Missing FCM push is a warning. Run it on the server before every release.

## 4. Not covered / follow-ups

- No external penetration test, and no dependency CVE feed for PHP. The backend has no Composer runtime dependencies.
- `npm audit` flags packages inside `@capacitor/cli`, which is a build-time tool and not shipped in the APK.
- Rate limits were tested for the documented endpoints only. A WAF or reverse-proxy limit is still advisable in production.
- Real-device checks: see `GPS_DEVICE_MATRIX.md`.
