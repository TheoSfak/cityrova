# Tester feedback: todo list

Written 2026-12-24 from two Testers Community reports:

- `cityrova_feedback.pdf`: what the testers found.
- `cityrova_production.pdf`: draft answers for Play's "Apply for production" form.

Every point was checked against the code at commit `1336115` (app 0.19.5, versionCode 36). Tasks 1, 2, 3 and 9 are done and in the 0.20.0 (37) build of 2026-12-24, in Play internal testing since that day.

**What the testers said:** no crashes and no bugs. They ask for three improvements (store text, walkthrough, exit confirmation) and give five general recommendations.

**Priority:** P0 = before applying for production. P1 = same release if possible. P2 = after.
**Size:** S = up to about 50 lines. M = one new module or screen. L = app, server and admin together.

## Overview

| # | Task | From | Priority | Size | State today |
|---|---|---|---|---|---|
| 1 | Exit confirmation on Back | Report §3 | P0 | S | ✅ Done |
| 2 | Walkthrough for new users | Report §2 | P0 | M | ✅ Done |
| 3 | Fix the "First steps" checklist | Found in code | P0 | S | ✅ Done |
| 9 | Safety check that can fail silently, and settings that stay after sign-out | Found in code | P0 | S | ✅ Done |
| 4 | Store listing (ASO) | Report §1 | P0 | S | Half of the 4,000 characters used, many features not mentioned |
| 5 | Data safety: declare steps | Found in docs | P0 | S | Missing from our checklist |
| 6 | Release and production form | Production PDF | P0 | M | Waits for 4 and 5 |
| 7 | In-app feedback, help and contact | Recommendation 1 | P1 | L | Nothing in the app |
| 8 | Privacy explanations | Recommendation 2 | P1 | M | Good texts, scattered; no policy link after sign-up |
| 10 | Performance and error monitoring | Recommendation 4 | P1 | M | Nothing for errors in the app's screens |
| 11 | Visual consistency | Recommendation 3 | P2 | M | Shared palette, but uneven dialogs and styles |
| 12 | Community engagement | Recommendation 5 | P2 | M | Features exist; new users do not see them |

---

## P0: before applying for production

### 1. Exit confirmation on the Back button ✅ done 2026-12-24

- [x] On the Feed, on sign-in and on the "account pending deletion" screen, Back asks "Θέλεις να βγεις από την εφαρμογή;" with "Έξοδος" and "Άκυρο" (`confirmExit()` in `app.js`). Back again closes the question and stays.
- [x] While a walk is recording or paused, the question says that the walk goes on, and Exit only puts the app in the background.
- [x] Back closes the treasure chest opening, and does nothing until the first screen is drawn.
- [x] Back, "‹ Πίσω" and the tabs ask before they throw away typed text or a drawn route (`leave.js`). Chats, comments, searches and settings do not ask.
- [x] Checked on the emulator, with a real recording. Back was sent as a key press.
- [ ] Try it on a real phone, with gesture and with 3-button navigation (`PHONE_TEST_SHEET.md`, M58 and M59).

**Note:** Android's own guidance prefers no exit question. It is here because the testers asked for it and the draft production answers say it was added.

### 2. Walkthrough for new users ✅ done 2026-12-24

- [x] `walkthrough.js`: seven steps over the real screens, with the part they talk about lit up, a count, "Επόμενο" and "Παράλειψη". The last step opens the profile at the city field, or just ends for someone who has a city.
- [x] By itself once per account, only for accounts up to 14 days old without walks. It does not start during a walk or over a link or a tapped notification; one that comes in the middle closes it, and it starts again on the next visit to the Feed.
- [x] The announcement and the new badges wait until it ends.
- [x] Back goes to the previous step, and from the first one closes it.
- [x] Settings: "Δες ξανά την ξενάγηση της εφαρμογής".
- [x] Hints after it, closed with one tap: Walk (location and notifications, before the phone asks), Map, a Walking Club, Safety Center.
- [x] Greek and English, light and dark mode, 320 px, larger text, reduced motion; focus moves to the box and the screen behind it is closed to a screen reader.
- [ ] Try it on a real phone with a new account, and once with TalkBack (`PHONE_TEST_SHEET.md`, M60 and M61).

### 3. Fix the "First steps" checklist ✅ done 2026-12-24

- [x] The first walk is ticked (`days.size`), and the card ends by itself: "Έτοιμος!" once when every step is done, and it goes away after three days with a walk. People who already walked before ever seeing it do not get it.
- [x] Readable in dark mode, and the XP card too (`var(--paper)` instead of the undefined `--card`).
- [x] Closing it counts per account, not per phone.
- [x] New step: find your first Walking Buddy.

### 9. Safety check that can fail silently, and settings that stay after sign-out ✅ done 2026-12-24

- [x] **Server:** someone in the list who is no longer a buddy is left out and named in `skipped_ids`; the others see the walk. A list with nobody left is still refused. This also helps phones that have today's app.
- [x] **App:** the Walk screen names who sees the walk, and warns when someone, or everyone, does not, with a button to choose again.
- [x] Without a connection it says that nobody sees the walk yet, and tries again every 30 seconds.
- [x] Set once per walk: if the app restarts during a walk, sharing that the walker stopped by hand no longer starts again.
- [x] Up to 10 people, the server's limit. More than 10 used to make the whole check fail.
- [x] The safety check, its people, the cheers setting and the closed checklist are kept per account.
- [ ] Try it on two real phones (`PHONE_TEST_SHEET.md`, M56 and M57).

### 4. Store listing (ASO)

**Today** (`cityrova-app/fastlane/metadata/android/`):

| Text | Greek | English | Play allows |
|---|---|---|---|
| Title | 28 | 27 | 30 |
| Short description | 77 | 76 | 80 |
| Full description | 3,197 | 2,997 | 4,000 |

New texts written 2026-12-24 (they were 2,229 and 1,993 characters). Texts and screenshots were put in Play Console and sent to Google for review the same day, after 0.20.1 (which has the levels) reached the closed testers.

- [x] Compare the listing in Play Console with these files (2026-12-24): Play had exactly our old texts, the ones the testers called too short. They are replaced now, and the new ones match the files character for character.
- [x] Play's "AI asset declaration": screenshots 1–4 in both languages and both feature graphics are labelled as AI-made (owner's decision, 2026-12-24). See `docs/PLAY_RELEASE.md`, "Store listing".
- [x] Keyword research. Found on Play and in Google suggestions: in Greek "περπάτημα" is the word people use, while "βόλτα" shows dog walking and games and "ομαδικές βόλτες" shows motorbike apps; in English "walking groups" and "walk with friends" are the real phrases. Checked, Greek: περπάτημα, βόλτα, παρέα για περπάτημα, ομαδικές βόλτες, πεζοπορία, διαδρομές, GPS. English: walking app, walking buddy, walking group, walk tracker, walking club, city walks, walking challenge.
- [x] Titles: "CITYROVA: Περπάτημα με παρέα" and "CITYROVA: Walk with Friends".
- [x] Rewrite the full description to about 3,000–3,800 characters. Put the main keywords in the first two lines, in normal sentences, without lists of keywords (Play forbids keyword stuffing).
- [x] Add what exists but is not mentioned: walking tours with stops, voice coach, squads, weekly bingo, mission of the day, battle of the cities, place cards, fog of war, racing your past self, group walk waitlist and weekly repeat, streaks and levels.
- [x] Mention treasure chests and shop coupons: in the description and in captions 7 (both languages) and 4 (Greek). The owner confirmed on 2026-12-24 that real shops will give coupons.
- [ ] Before the app goes public (production): at least one shop with an approved offer is live (Admin → Shops), and a lawyer has read the partner terms (`/partners#terms`). **(you)**
- [x] Do not write "step counter": steps are used only against cheating.
- [x] Screenshot captions (done 2026-12-24): no. 3 no longer promises curated routes; no. 4 (Greek) and no. 7 keep the chests and coupons, in clearer words.
- [x] **App screens taken again** (2026-12-24, emulator, made-up accounts, Greek and English) and all eight images per language redrawn. No. 3 now shows the place cards its caption talks about.
- [x] The website's ten screens per language (`cityrova-backend/public/assets/img/screens`) replaced too, with their picture descriptions (2026-12-24). Pushed the same day.
- [ ] `npm run check`, then paste into Play Console. **(you)**

### 5. Data safety: declare steps

Checked on 2026-12-24: the code, the live privacy policy, and the form in Play Console. The form was updated the same day and sent to Google for review.

- [x] Steps are declared in the form (Fitness info, optional), and the health declaration has "Activity and fitness" ticked. The table in `docs/PLAY_RELEASE.md` now has the row.
- [x] Coupons and partner shops: a shop never sees who used a coupon, so "no data shared" holds. "No ads" holds too: Google's "Contains ads" label does not cover paid product placement, but local law on marking paid offers still applies. Ask the lawyer together with the partner terms. **(you)**

Changes in the form (sent for review 2026-12-24):

- [x] App activity: **Other actions** ticked (Google's examples are gameplay and likes: reactions, chests, missions, coupons used). Collected, optional, App functionality.
- [x] App activity: **In-app search history** ticked (people and club searches go to the server; the app does not store them). Optional, App functionality. Answered "not processed ephemerally", because the words are in the web address and the hosting's access logs can keep them.
- [x] Precise location and Fitness info: added the purpose **Fraud prevention, security and compliance** (telling a walk from a ride, checking that a chest was really reached).
- [ ] Precise location: add **Advertising or marketing** before the first paying shop. Its chest appears because of where the person walks. Left out for now: no shop pays yet.
- [x] Other info: added **App functionality** (city, walking pace and times on the profile). Device or other IDs: added **App functionality** (messages and invitations arrive as notifications).

Changes in the server, the app and the privacy policy (live on cityrova.gr since 2026-12-24, commit `409f722`):

- [x] Raw GPS points are now deleted 90 days after the walk (`WalkSessionService::KEEP_POINTS_DAYS`, part of the worker's housekeeping). Distance, time and route stay. When a privacy zone changes, an old walk is masked again from its saved route.
- [x] Deleting an account now deletes its guide application too. Migration `0041_points_retention.sql` does it once for accounts already deleted.
- [x] The policy (Greek and English, version 2026-12-24) now covers chests and coupons, partner shops, guide applications, "near me" in group walks, and the age group a person can choose to show.
- [ ] Tell people in the app that the policy changed, as its section 10 promises: the announcement banner in the admin settings. **(you)**
- [x] The app sends the position for `/chests/today` in the body of the request, not in its address. The server still accepts the old way.
- [x] That change is in the 0.20.1 (38) build of 2026-12-24. Up to 0.20.0 the app sends the position in the address.
- [x] 0.20.1 (38) is in Play internal testing since 2026-12-24, 12:23, and was sent to closed testing the same day.
- [x] Google approved it for closed testing the same day.
- [ ] The data export does not include a person's guide application. Add it.

### 6. Release and the production form

- [x] (built and signed 2026-12-24) Next build: versionCode 37 or higher, version 0.20.0, in `build.gradle` and `package.json`, with `changelogs/<versionCode>.txt` in both languages.
- [x] It must also carry commit `1336115` (levels, eligibility rules, guide applications), which changed the app after 0.19.5 was tagged as 36. Run `npm run sync` first: the copied files in `android/` are older than `www/`.
- [x] **Sign-out bug** (done 2026-12-24): people could be signed out for no reason, when the app closed soon after it renewed the session, when the reply was lost, or when a renewal could not reach the server. The server now accepts a replaced token until its replacement is used (this also helps phones with today's app), and the app keeps a second copy of the session that is on the disk at once (`keep.js`) and signs out only when the server refuses the session. To try on a phone: M62 and M63.
- [x] Settings showed "CITYROVA 0.9". It now reads the version and its number from the build: "CITYROVA 0.20.0 (37)".
- [ ] `PointsApiTest` fails when run between about 05:00 and 09:00, because its walk also unlocks "early bird". Give the test walk a fixed hour.
- [x] `debugSymbolLevel 'SYMBOL_TABLE'` in `build.gradle` is committed. The 0.20.0 bundle still has no symbols file: its one native library (AndroidX DataStore) comes without them, so Play may still show the "missing native debug symbols" warning. It can be ignored.
- [ ] Run `docs/PHONE_TEST_SHEET.md` on a real phone. No result is filled in there, and many features are marked "not yet on a real phone".
- [x] Which version the closed testers had: Play Console shows 0.19.5 (36) on the closed track, last updated 18 December 2026. On 13 December it still had 0.9.1 (10).
- [ ] 12 testers opted in for 14 days in a row. On 24 December the Play dashboard showed exactly 12, for 9 days, so about 29 December if none of them leaves. Add a few more as a reserve. **(you)**
- [x] The new build for the **closed** track: 0.20.1 (38) was sent for Google's review on 2026-12-24, on your go-ahead.
- [ ] It was approved the same day: give testers a few days with it before applying.
- [x] 0.21.0 (39), the new look, was sent for Google's review for the **closed** track on 2026-12-24, 22:23, on your go-ahead. Google approved it and the closed testers have it since 22:39.
- [ ] Try 0.21.0 on a real phone: a walk with the screen locked for part of it.
- [x] 0.22.0 (40), the more social Feed, was sent for Google's review for the **closed** track on 2026-12-25, 08:33, on your go-ahead. Google approved it and the closed testers have it since 08:44.
- [ ] Try 0.22.0 on a real phone: section N of `PHONE_TEST_SHEET.md`. No results are noted yet.
- [ ] 0.23.0 (41), buttons that fit and features that are easy to find, is in internal testing since 2026-12-25, 09:25, and was sent for Google's review for the **closed** track at 09:28, on your go-ahead. Try it on a real phone. **(you)**
- [ ] 0.23.1 (42), the route planner's Undo and Save fixes, is in internal testing since 2026-12-25, 18:00, and was sent for Google's review for the **closed** track at 18:10, on your go-ahead. Google approved it the same day. Try it on a real phone: draw a route, remove a point, Undo, save. **(you)**
- [ ] 0.24.0 (43), walk invitations with photos, for the buddies you pick, is in internal testing since 2026-12-25, 21:37, and was sent for Google's review for the **closed** track at 21:54, on your go-ahead. Try it on a real phone: send one to two buddies, answer from another phone, tap "Το είδα, σε περιμένω". **(you)**
- [ ] Fill in the form with answers that are true for us. **(you)** Change these in the draft:

| Question | Problem in the draft | What to do |
|---|---|---|
| 1. Recruiting | Says you also reached "walking enthusiasts" | Keep only if true. You can name your own tester list if they joined the closed test |
| 3. Engagement | General words | Add facts: number of testers, days, which screens they used |
| 4. Feedback | Says "surveys" and "usability testing sessions" | Say how it really came: the provider's written report, plus anything you received directly |
| 7. Installs | 10k–100k | Your own estimate |
| 8. Changes | Says the three changes are done | True only after tasks 1, 2 and 4 are released. Add the safety check, checklist and dark mode fixes |
| 9. Ready | General words | Name the checks: server tests, the phone test sheet, crash-free results in Android vitals |
| 10. What was different | Applies to a second application | Answer only if Play shows it |

---

## P1: same release if possible

### 7. In-app feedback, help and contact

**Today:** the app links to Help and Contact on the website, but has no feedback form.

Quick part (S), worth doing even if the rest waits:

- [x] Settings: a "Υποστήριξη" / "Support" group with links to Help, Contact, Terms and Privacy (done 2026-12-24). The app's links to the website now also always open in the app's language. To try on a phone: M64.

Full part (L):

- [ ] App: "Στείλε μας τη γνώμη σου" / "Send feedback" in Settings: type (problem, idea, other), text, optional 1–5 rating, optional screenshot. Attach app version, Android version and screen name, and say so on the form.
- [ ] Ask once after the walkthrough and once after the third walk; never during a walk.
- [ ] Server: migration `0041_feedback.sql`, `POST /api/v1/feedback` with sign-in, validation and a rate limit.
- [ ] Admin: a Feedback page with status (new, read, done), filters, and a tile on the dashboard. New permission.
- [ ] Include it in the data export and in account deletion.
- [ ] Privacy policy (el/en) and Data safety: add feedback.
- [ ] Tests: API, limits, export, deletion, and the access audit.
- [ ] Later: Google's in-app review prompt after a good moment, separate from this form.

### 8. Privacy explanations

**Today:** Safety Center explains zones, mute, block, export and deletion well. The Walk screen explains recording below the Start button. The privacy policy is linked only in the sign-up form.

- [ ] New screen "Ποιος βλέπει τι" / "Who sees what", from Safety Center and Settings: a table of walk, route, live location, "Δείξε πού είμαι", profile, messages and city map, each with who sees it and where to change it.
- [ ] A short explanation (ⓘ) next to: live location safety check, cheers notice, "Δείξε πού είμαι", city map contribution, city ranking, profile visibility.
- [ ] Explain location, notifications and physical activity **before** each system question, with "Όχι τώρα" / "Not now". Location and notifications are asked together now; ask for each when it is needed.
- [ ] When permission is refused, show how to turn it on, with a button to the phone's settings.
- [ ] Before the first post with a route, suggest a home privacy zone if there is none.
- [ ] Link the full privacy policy from Safety Center and Settings.
- [ ] Check every text against `pages/el/privacy.php` and `pages/en/privacy.php`.

### 10. Performance and error monitoring

**Today:** Play Console's Android vitals covers native crashes and freezes. Errors in the app's screens (JavaScript) reach nobody: there is no `error` or `unhandledrejection` handler.

- [ ] Catch both and send a small report: message, place in the code, screen, app and Android version. No personal data, no location, no text the user typed. Limit per session.
- [ ] Server: store grouped errors, delete after 30 days, show in Admin with counts per version.
- [ ] Measure cold start, time to first Feed, and API failures, as totals only.
- [ ] Admin funnel: signed up → verified → walkthrough finished or skipped → city chosen → first follow or club → first walk → back after 7 days. The dashboard already has a funnel to extend.
- [ ] Update the privacy policy and Data safety (diagnostics).
- [ ] Weekly routine: Android vitals, error list, funnel, feedback. **(you)**

---

## P2: after

### 11. Visual consistency

**Today:** colours come from one shared palette, with a dark theme. The uneven parts:

- [ ] About 50 questions and messages use the system's `confirm()`, `alert()` and `prompt()`, which look different from the app. `confirmSheet()` is there now (`leave.js`). Add `noticeSheet()` and `promptSheet()` and replace them, dangerous actions first.
- [ ] The Back button is copied in 12 files. Make one shared component.
- [ ] 178 inline `style="…"` attributes in the screens, mostly spacing. Move them to classes.
- [ ] Unify the empty, loading and error states: icon, one sentence, one button. Errors get "Δοκίμασε ξανά" / "Try again".
- [ ] Walk through every screen in light and dark, Greek and English, normal and largest font, and note differences with screenshots.
- [ ] Add a check to `npm run check` for CSS variables that are used but not defined. It would have caught the dark mode bug of task 3.

### 12. Community engagement

**Today:** challenges, group walks, clubs, squads, bingo, missions, city battle and buddies all exist. The problem is that a new user does not meet them: the empty Feed is one sentence with no button (`app.js:996`), and challenges, squads and bingo are at the bottom of Discover.

- [x] Empty Feed: since 0.22.0 the Feed goes on with the person's city (posts to "My city", public posts, the next group walks, new Walking Clubs, the week's photo theme), so a new account sees people from the first minute. Without a city it asks for one. Not released yet.
- [ ] Discover: move challenges higher and show the current official one with its end date and number of people.
- [ ] Announcements: add an optional button that opens a screen (challenge, group walk, club). Today they have only title and text.
- [ ] One official challenge every month, made from Admin, with an announcement and a share card. **(you, monthly)**
- [ ] A welcome challenge for new users: first walk, first buddy, first cheer.
- [ ] Seed the first cities with real group walks and clubs before production. **(you)**

---

## Suggested order

1. ~~Tasks 9 and 3: bug fixes, the safety check first.~~ Done.
2. ~~Task 1, with the shared `confirmSheet()`.~~ Done.
3. ~~Task 2~~ (done), ~~the sign-out bug (task 6)~~ (done), ~~the quick part of task 7~~ (done).
4. Tasks 4 and 5: ~~store texts, captions and app screens~~ (done), and forms.
5. Task 8 and task 10 if they fit in the same release.
6. Task 6: build, phone test, closed track, then the production form.
7. Full task 7, then 11 and 12.

For every task: Greek and English texts, `npm run check`, server tests where the server changes, a check in light and dark mode, and a new row in `PHONE_TEST_SHEET.md`.
