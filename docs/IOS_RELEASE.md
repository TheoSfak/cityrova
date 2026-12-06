# CITYROVA iOS app (Phase 8)

The iOS app is the same web layer (`cityrova-app/www`) as the Android app, in a Capacitor 9 shell, with Swift versions of the two native plugins.

**Status: written on Windows, never compiled.** Building needs a Mac with Xcode. Nothing below has run on an iPhone or a simulator. Treat the first Mac build as the first real test.

## 1. What is in the repository

| Part | Where | Notes |
|---|---|---|
| Xcode project | `cityrova-app/ios/App/App.xcodeproj` | Made by `npx cap add ios` (Swift Package Manager, no CocoaPods). iOS 16+. Bundle id `gr.cityrova.app`, version 0.8.0 (build 8). |
| Bridge | `ios/App/App/CityrovaViewController.swift` | Registers the two plugins below, as `MainActivity` does on Android. `CapacitorView.swift` uses it. |
| Walk recorder | `ios/App/App/Walk/` | `WalkStore` (SQLite buffer, same schema and rules as `WalkStore.kt`), `WalkSync` (same upload order and error handling as `WalkSync.kt`), `WalkTracker` (Core Location), `WalkRecorderPlugin` (same methods and events as on Android). |
| Links | `ios/App/App/Links/LinksPlugin.swift` | `config()` reads the build's API server and link host from Info.plist. `installReferrer()` always answers `null`: the App Store has no install referrer. |
| Settings per build | `CITYROVA_API_BASE`, `CITYROVA_LINK_HOST` (target build settings) | Debug: `http://localhost/cityrova/api/v1` (the simulator reaches the Mac as localhost). Release: `https://cityrova.gr/api/v1`. Both: link host `cityrova.gr`. |
| Universal Links | `ios/App/App/App.entitlements` | `applinks:$(CITYROVA_LINK_HOST)`. The site serves `/.well-known/apple-app-site-association` (see §3). |
| Permissions | `Info.plist`, `en.lproj` / `el.lproj/InfoPlist.strings` | Location "When In Use" only, camera (photo for a moment, post or message), add-to-photos (Story Card). Texts in English and Greek. |

`node scripts/native-check.mjs` (part of `npm run check`) compares the source of both apps: every method the web layer calls exists in the Kotlin and the Swift plugin, both apps register the plugins, every Swift file is in the Xcode target, and the plist and entitlements declare what recording and links need. It does not compile anything.

### How recording works on iOS

- The person starts a walk. The app asks for location **While Using the App** once.
- `allowsBackgroundLocationUpdates` is on only while a walk is recording. The "location" background mode keeps it going with the screen off.
- iOS shows the blue location indicator in the status bar the whole time. This is the iOS equivalent of Android's ongoing notification.
- No "Always" permission is requested. Nothing runs between walks.
- Sampling matches Android: one fix kept every 3 s while moving, every 10 s when the last six fixes sit within 8 m.
- Every fix goes to SQLite first. The database is excluded from backups and readable after the first unlock, so recording works with the phone locked.
- Uploads run every 20 s during a walk. After finish or cancel, the app asks iOS for background time to send the rest. Anything left is sent at the next app start.
- If the app is closed mid-walk, iOS stops the location updates. The next app start resumes the same walk, as on Android. Points are missing for the closed period.

## 2. First build on a Mac (you)

1. Install Xcode 16 or later and Node 20+.
2. From `cityrova-app/`:
   ```
   npm install
   npm run sync:ios
   ```
3. Open `ios/App/App.xcodeproj` in Xcode.
4. Under Signing & Capabilities, choose your team. Check that Associated Domains and Background Modes → Location updates are listed (they come from the entitlements file and Info.plist).
5. Build for a simulator, then fix any compile errors. The Swift has never been compiled.
6. For the debug build, run the backend on the Mac at `http://localhost/cityrova`. Or change `CITYROVA_API_BASE` for Debug. The app's Settings also has the API server field in debug builds.

## 3. Production server (you)

1. Set `IOS_APP_IDS=TEAMID.gr.cityrova.app` in `.env`, with your 10-character Apple team id.
2. Check that `https://cityrova.gr/.well-known/apple-app-site-association` returns JSON with that app id and the paths `/r/*`, `/walks/*`, `/clubs/*`, `/explore/*` and `/@*`, over HTTPS with no redirect.
3. `php bin/console.php preflight` warns while `IOS_APP_IDS` is empty and fails if an id is malformed.

## 4. Test plan on a device (you)

Run the GPS cases from `GPS_DEVICE_MATRIX.md` (G1–G12) on at least one iPhone, plus these:

| # | Case | Expected |
|---|---|---|
| I1 | First walk: permission prompt | The Greek or English text from `InfoPlist.strings`; walk starts after "Allow While Using App" |
| I2 | Screen off, 30 minutes | Blue indicator shown; no gap over 60 s in points |
| I3 | Swipe the app away mid-walk, reopen | The same walk continues (with a gap while it was closed) |
| I4 | Finish, then lock the phone at once | The walk still reaches the server (background time), or it is sent at the next start |
| I5 | Deny location, then start a walk | "Location permission needed" message; nothing recorded |
| I6 | Open `https://cityrova.gr/r/…` from Notes or Messages | The app opens the route (Universal Link) |
| I7 | Photo in a message, Walk Moment and post; save a Story Card | Camera and photo prompts show the right texts; no crash |
| I8 | Language | Phone in English: the app is in English. Settings → Language → Ελληνικά: the app is in Greek |
| I9 | Report a post, then block its author from the thank-you; unblock in Settings | The report reaches `/admin/moderation`; the post disappears from the feed; the person is listed under Blocked people until unblocked |

## 5. App Store Connect (you)

- **App Privacy:** the same data as the Play Data safety table in `PLAY_RELEASE.md`. Precise location, email, name, user content (photos, messages, posts) and user id are collected, linked to the user, and not used for tracking.
- **Account deletion (guideline 5.1.1(v)):** in the app since Phase 9: Profile → Safety Center → "Delete account", confirmed with the password. `https://cityrova.gr/account-deletion` remains for people without the app.
- **User-generated content (1.2):** Apple requires reporting offensive content and blocking abusive users *inside the app*. The shared web layer has both, checked on the Android emulator (not on iOS):
  - "Report" on other people's posts ("⋯" menu), profiles, clubs, group walks, routes, Walking Buddies challenges and direct messages;
  - "Block" on profiles, in the post menu and in a message thread; Settings → Blocked people to unblock.
  - Moderators act on reports in `/admin/moderation`. The terms page forbids harassment and hate speech.
  - Mention these in the review notes, and check them on an iPhone (I9).
- **Sign in with Apple (4.8):** not required while the app offers only email sign-in. If Google sign-in is added to the app, Sign in with Apple must be added too.
- **Location in the background:** the review notes should explain that location runs only during a walk the person starts, with the blue indicator, and never between walks.
- **Export compliance:** the app uses only the system's HTTPS. Answer the encryption question in App Store Connect accordingly.
- **Icon and screenshots:** the project still has Capacitor's default icon, as the Android app does. Add the branded 1024×1024 icon before submitting.

## 6. Differences from Android

- **No deferred deep links.** A shared link opens its item only if the app is already installed. A fresh App Store install starts at the home screen.
- **No push yet.** The server sends push through FCM to Android tokens only. iOS push needs APNs, through FCM or directly, plus a token registration in the app. Not built.
- **Closing the app mid-walk stops recording** until the next start. Android's foreground service keeps going.
