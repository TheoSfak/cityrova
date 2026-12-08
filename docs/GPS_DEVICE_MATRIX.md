# CITYROVA GPS device matrix (Phase 7)

The walk recorder is native: a foreground service of type `location` with FusedLocationProvider, an SQLite buffer and batched sync (see `IMPLEMENTATION_STATUS.md`, Phase 4).

This file is the test plan for real phones and the record of what has been run. The cases below are also section C of [PHONE_TEST_SHEET.md](PHONE_TEST_SHEET.md), the run sheet that covers everything else to try on a phone. Only the emulator row has results so far. **No real device has been tested yet.**

## Devices to cover before the Play production track

Pick at least one phone from each row. OEM background killers are the main risk for a walk recorder.

| Group | Example devices | Why |
|---|---|---|
| Stock Android, current | Pixel 7/8/9, Android 15–17 | Reference behaviour, Android 17 local-network and FGS rules |
| Samsung One UI | Galaxy A-series (A15/A25/A35), S-series | Most common in Greece; "Put unused apps to sleep", Battery optimisation |
| Xiaomi / Redmi / POCO (HyperOS) | Redmi Note 12/13 | Aggressive "Battery saver" kills; autostart permission |
| Oppo / Realme / OnePlus (ColorOS/OxygenOS) | Realme C-series, OnePlus Nord | "App freezing", background restrictions |
| Old supported Android | Any phone on Android 8–10 (minSdk 26) | Notification channel, location permission flow without "precise" choice |
| Low-end, low RAM | 3–4 GB RAM phone | Process death while the screen is off |

## Test cases (run each on every device)

| # | Case | Expected |
|---|---|---|
| G1 | First walk: permissions (location "while using", precise on; notifications) | Walk starts; the ongoing notification shows; denying notifications still records (notification hidden) |
| G2 | 30-minute walk, screen off, phone in pocket | No gap over 60 s in points; distance within ±5 % of a reference (e.g. a known route length) |
| G3 | Doze: walk with the phone still for 10 min, then walk on | Sampling slows to 10 s while still and resumes at 3 s; no "interrupted" walk |
| G4 | Switch apps, use the camera, lock/unlock repeatedly | Recording continues |
| G5 | Kill the app from Recents mid-walk | Service keeps running (START_STICKY); reopening the app shows the same walk |
| G6 | Reboot mid-walk | After unlock, opening the app recovers the walk (or it is finished as `interrupted` after 24 h on the server) |
| G7 | Airplane mode for 10 min mid-walk | Points buffer locally; all arrive after reconnection; finish succeeds (no `POINTS_MISSING`) |
| G8 | Pause 5 min, resume | Separate segments; no distance counted across the pause |
| G9 | Battery: 60-minute walk | Battery use noted; target under 8 % per hour on a mid-range phone |
| G10 | Urban canyon / indoors start | Bad first fixes are outvoted (re-anchor); the shareable line hides the first and last 200 m |
| G11 | Privacy zone around home, walk from home | Shareable route has no points within the zone; the public `/r/` page and share image show only the shareable line |
| G12 | Shared link opens the app (App Links) and a fresh install from a shared link (Install Referrer) | The linked route/walk/club/profile opens; after a Play install it opens after sign-in |

## Results

| Device | Android | Date | G1 | G2 | G3 | G4 | G5 | G6 | G7 | G8 | G9 | G10 | G11 | G12 | Notes |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Pixel 8 **emulator** (Play image) | 17 (API 37) | 2026-12-06 and Phases 4–6 | ✅ | ⚠️ simulated | — | — | ✅ (reinstall mid-walk) | — | — | ✅ | — | ✅ (re-anchor) | ⚠️ ends masked on the emulator; zones by server tests | ✅ (App Links by intent; referrer via the debug intent extra) | `adb emu geo fix` feeds; no real GPS noise, battery or OEM behaviour |
| *(real devices pending)* | | | | | | | | | | | | | | | |
| *iPhone (Phase 8 iOS app)* | | | — | — | — | — | — | — | — | — | — | — | — | — | Not built yet: needs a Mac. Run G1–G12 plus I1–I8 from `IOS_RELEASE.md` |

Legend: ✅ passed · ❌ failed · ⚠️ partial · — not run.

## How to run

1. Install the debug build (`npm run build:debug`) or an internal-testing release from Play.
2. For debug builds against a LAN server, set the API server in Settings. On Android 17 also grant local network access:
   `adb shell pm grant gr.cityrova.app android.permission.ACCESS_LOCAL_NETWORK`.
3. After each walk, check the server:
   - `walking_sessions` (status, validation, accepted/total points, distance);
   - the route's private and shareable lines in the app's walk detail.
4. App Links on a release build: once the site serves `assetlinks.json` with the Play signing key,
   `adb shell pm get-app-links gr.cityrova.app` must show `cityrova.gr: verified`.
