# CITYROVA one-phone test sheet (Phase 10)

Everything so far has run on the emulator only. This sheet covers, in one pass on a real Android phone:
- the walk-recorder cases of [GPS_DEVICE_MATRIX.md](GPS_DEVICE_MATRIX.md) (G1–G12);
- every item that Phases 7–10 left "not tried on a real phone";
- the steps from [OWNER_SWITCH_ON.md](OWNER_SWITCH_ON.md) that only a phone can confirm.

Print it, or copy it per phone, and tick **Pass** or **Fail** on each row. Write what you saw under **Notes**, especially for a failure: the time, the screen, and what you did just before.

## Before you start

| | |
|---|---|
| Phone (maker, model) | |
| Android version, and the maker's skin (One UI, HyperOS…) | |
| App version (phone Settings → Apps → CITYROVA, at the bottom) | |
| Installed from | ☐ Play internal testing ☐ debug build |
| Server | ☐ cityrova.gr ☐ other: |
| Date and tester | |

**You need:**
- **The phone,** with the app installed from **Play internal testing** ([PLAY_RELEASE.md](PLAY_RELEASE.md) §4).
  - A debug build is enough for sections C, D, F, G and H.
  - Sections A, B, E and the links in section L need the Play install: Play signs it, and Google sign-in, App Links and the install referrer check that signature.
- **The owner's accounts switched on** ([OWNER_SWITCH_ON.md](OWNER_SWITCH_ON.md)):
  - push (section E);
  - Google sign-in (section B);
  - mail (the sign-up link in section A).
- **A second account** for the other side of social actions (following, cheering, inviting). Use a second phone, or the website in a computer's browser.
- **A known walking route** of 1–3 km, measured on a map, for the distance check in G2.
- **About two hours,** of which an hour is walking. Sections C and D can be done on the same walks.

**Never use real people's data.** Use the two test accounts only, and delete them at the end (H6) unless you keep them for the next run.

Legend: tick one of Pass or Fail. Leave both empty for a row you could not run, and say why under Notes.

## A. Install, icon, first launch

| # | What to do | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| A1 | Install from the Play internal-testing link. Look at the icon in the app drawer and on the home screen. | The CITYROVA mark (pink line, lemon sun) on navy, shaped like the phone's other icons. Not Capacitor's blue X. | ☐ | ☐ | |
| A2 | Android 13 and later: turn on themed icons (Wallpaper & style → Themed icons). | The CITYROVA icon follows the theme colour with the same mark, like the other themed icons. | ☐ | ☐ | |
| A3 | Open the app. | A navy screen with the mark, then the sign-in screen. No white flash, no Capacitor logo. | ☐ | ☐ | |
| A4 | With the phone set to English, open the app. Then set the phone to Greek and open it again. Then pick a language in the app's Settings. | The app follows the phone's language (English or Greek). The choice in Settings overrides the phone. | ☐ | ☐ | |
| A5 | Create an account with email: the form, the 18+ declaration, the consents, then the email. Open the link from the email **on the phone**. | The email arrives within a minute or two, in the app's language. The link opens the website in the browser and says the email is verified. Back in the app, sign-in works. | ☐ | ☐ | |
| A6 | Sign out, then "Forgot password". Use the email link, then sign in with the new password. | The email arrives. The new password works and the old one does not. | ☐ | ☐ | |

## B. Google sign-in

| # | What to do | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| B1 | On the sign-in screen, "Continue with Google" with a Google account that has no CITYROVA account. | The phone's account picker, then the short form for a new account (18+ and consents), then the Feed. | ☐ | ☐ | |
| B2 | Sign out, then "Continue with Google" again with the same Google account. | You are signed straight in, with no form. | ☐ | ☐ | |
| B3 | "Continue with Google" with a Google account whose email already has a CITYROVA account made with email (from A5). | You are signed in to that same account (Google has verified the email), with its posts and walks. No second account is made. Signing in with the email and password still works too. | ☐ | ☐ | |
| B4 | The Google-only account from B1: Profile → Safety Center → Delete account. | Since there is no password, it asks you to type DELETE. It shows the grace period and the exact date before you confirm. Afterwards you are signed out. | ☐ | ☐ | |
| B5 | If any step fails with "Developer console is not set up correctly" (error 10): | The SHA-1 of the key that signed this build has no Android OAuth client ([OWNER_SWITCH_ON.md](OWNER_SWITCH_ON.md) §4.4). Note which build it was. | — | — | |

## C. The walk recorder (GPS_DEVICE_MATRIX G1–G11)

After each walk, check it in the app (Profile → All my walks): distance, time and the private and shareable lines. A developer can also look at `walking_sessions` on the server.

| # | What to do | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| C1 (G1) | First walk on a fresh install: tap Walk → Start. Allow location "While using the app", with precise location on. Then allow notifications. | The walk starts. An ongoing "recording" notification shows, with the CITYROVA status-bar icon. | ☐ | ☐ | |
| C2 (G1) | Clear the app's data or reinstall. Start a walk, allow location, but **deny notifications**. Walk 5 minutes and finish. | The walk records and finishes normally. There is no recording notification. | ☐ | ☐ | |
| C3 (G2) | Walk your known route for 30 minutes, with the screen off and the phone in a pocket. | No gap over 60 s in the line. The distance is within ±5 % of the route's length. | ☐ | ☐ | |
| C4 (G3) | During a walk, keep the phone still for 10 minutes (sitting on a bench), then walk on. | The walk is not cut or marked "interrupted". The line resumes when you move. | ☐ | ☐ | |
| C5 (G4) | During a walk: switch apps, take photos with the camera app, lock and unlock several times. | Recording continues and the line has no gaps. | ☐ | ☐ | |
| C6 (G5) | During a walk, swipe the app away from Recents. Walk 5 minutes, then open the app. | The notification stays and recording continues. The app shows the same walk still running. | ☐ | ☐ | |
| C7 (G6) | During a walk, restart the phone. Unlock it and open the app. | The app recovers the walk and lets you finish it. If the walk cannot be recovered, it is finished as "interrupted" on the server after 24 h. | ☐ | ☐ | |
| C8 (G7) | During a walk, turn on airplane mode for 10 minutes, then turn it off. Finish. | Finishing succeeds with no "points missing" error. The line covers the airplane-mode stretch. | ☐ | ☐ | |
| C9 (G8) | Pause for 5 minutes, move about 200 m (or ride a bus stop), resume, and finish. | The line has two pieces. The distance does not include the paused stretch. | ☐ | ☐ | |
| C10 (G9) | Note the battery %, walk 60 minutes, note it again. | Under about 8 % for the hour on a mid-range phone. Write the actual figure. | ☐ | ☐ | |
| C11 (G10) | Start a walk indoors or between tall buildings, then go out. | No jump to a wrong place at the start. The shareable (pink) line leaves out the first and last 200 m. | ☐ | ☐ | |
| C12 (G11) | Safety Center → Privacy zones: add one around your home on the map. Then walk from home, finish, and publish the walk publicly. | The pink line has no points inside the zone. The public page (the "Public page" address shown on the walk, opened in a browser) and the Story Card show only the pink line. | ☐ | ☐ | |
| C13 | Remove the app's battery restrictions if the phone has them (Samsung: Battery → Background usage limits; Xiaomi: Autostart and Battery saver → No restrictions), then repeat C3 if it failed. | Write down which setting made the difference. It belongs in a help page for that maker. | ☐ | ☐ | |

## D. Walk extras

| # | What to do | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| D1 | During a walk, add a Moment with a photo taken **with the camera**. Add another from the gallery. | Android's camera and photo picker open, and both photos appear in the walk's Moments. | ☐ | ☐ | |
| D2 | On a finished walk: Story Card, then share it to another app (Instagram Stories, Messages). | Android's share sheet opens with the image: only the pink line, never the start or end, with the distance and time. The other app receives it. | ☐ | ☐ | |
| D3 | With the second account live-walking: cheer from the first account. Also the other way round. | The walker sees the cheer during the walk. With push on, it arrives as a notification too (E). | ☐ | ☐ | |
| D4 | Co-walk: make the two accounts Walking Buddies (each follows the other). After a walk, add the second account with "Add a companion", and accept from the second account. | The walk becomes shared once accepted, and the shared post appears in the second account's feed with the pink line only. | ☐ | ☐ | |
| D5 | During a walk, «Δείξε πού περπατάς» / "Share where you walk" with the second account, and follow it from there for 5 minutes. | The second account sees the dot move. It may be up to about 40 s behind. Sharing stops when the walk ends. | ☐ | ☐ | |

## E. Push notifications (needs Firebase switched on)

Since 0.22.0, comments on the same post and cheers on the same walk ring at once the first time, then at most every half hour. Reactions wait for the evening (N11, N13). So use a new post, a new walk or a follow for each test here.

| # | What to do | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| E1 | Open the bell (notifications screen). On Android 13 and later, tap «Άνοιξε τις ειδοποιήσεις» / "Turn on notifications". | Android asks for permission. After "Allow", the card says notifications are on. | ☐ | ☐ | |
| E2 | Close the app. From the second account, follow the first. | A notification arrives within a few seconds. In the status bar it shows the white CITYROVA mark, not a grey square. The colour is pink. | ☐ | ☐ | |
| E3 | Set a PIN or pattern. Lock the phone and get another notification (a comment, a group walk invitation). Look at the lock screen twice: with the phone's lock-screen setting to hide sensitive content, and to show it. | Hidden: the lock screen shows only that CITYROVA has a notification, without names or walk titles. Unlocked, the text shows. **Write down what shows with the setting on "show":** the app promises «Στην κλειδωμένη οθόνη δεν φαίνεται το περιεχόμενο» (the lock screen does not show what notifications say), and Android may still show it when the person chose to. | ☐ | ☐ | |
| E4 | With the app fully closed (swiped away), tap a notification. | The app opens on what it is about (the person, the post, the group walk), and the notification is marked read in the bell. | ☐ | ☐ | |
| E5 | From the second account, comment on a post, then delete the post. On the first phone, tap that notification. | A clear message that the post is no longer there, not a blank screen or a bare "not found". | ☐ | ☐ | |
| E6 | Try one of each: a ping («Πάμε μια βόλτα;» / "Up for a walk?") with "I'm in!", a group walk invitation and a cheer. | Each arrives as a notification and opens the right screen. | ☐ | ☐ | |
| E7 | Reset the password with "Forgot password" (the app has no change-password screen yet). Get a notification from the second account. Then sign in again on the phone and get another. | The reset signs the phone out and removes its push token, so the first one does not arrive as a push. After signing in, the next one does. | ☐ | ☐ | |
| E8 | If nothing arrives: | On the server, `journalctl -u cityrova-worker`, then `storage/logs/`. Note what you find. | — | — | |

## F. Photos and the social screens

| # | What to do | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| F1 | Edit profile → photo. Choose one from the gallery, then try choosing several. | The picker opens. With several chosen, the first is used. The photo shows on the profile. | ☐ | ☐ | |
| F2 | New post with a photo taken with the camera. | The post appears in the feed with the photo. | ☐ | ☐ | |
| F3 | Group walk chat and a direct message: send a photo. Delete your own chat message. | Photos send and show on both phones. The deleted message disappears for both. | ☐ | ☐ | |
| F4 | Create a club with a picture. | The picture shows on the club page and in Discover. | ☐ | ☐ | |
| F5 | Create a group walk with a meeting point on the map. Join it from the second account. | The second account sees the exact meeting point only after joining. | ☐ | ☐ | |
| F6 | Report a post from the second account, then block its author from the thank-you screen. Unblock from Safety Center. | The report reaches `/admin/moderation`. The author's posts leave the feed while blocked and come back after unblocking. | ☐ | ☐ | |
| F7 | Comment, then edit the comment. | The comment changes and shows "edited". | ☐ | ☐ | |
| F8 | People search: type a name in Greeklish ("niki" for «Νίκη»). | The person is found. | ☐ | ☐ | |

## G. Maps

| # | What to do | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| M1 | Map → My areas, The city and Curated. Pan and zoom each. | The map draws sharply, with no white lines, and panning and pinch zoom stay smooth; the areas and routes stay on the streets they belong to. Place and street names are in the app's language (Greek names in Greek, Latin ones in English). The city map shows only areas, with no numbers and no walks' start or end. | ☐ | ☐ | |
| M2 | The map on mobile data, not Wi-Fi. | It draws within a few seconds. Note if OpenFreeMap is slow. If the phone has no WebGL2, the older picture map appears instead: note the phone's model. | ☐ | ☐ | |
| M3 | Outdoors, open any map and tap "Where am I" (the target button over the zoom). Walk a few steps, turn around. | A blue dot at your spot with a light circle for its accuracy, a cone the way the phone faces, and the dot follows you. The first tap asks for location if it was not allowed. | ☐ | ☐ | |
| M4 | Two phones, two accounts that follow each other. On phone 1: Map → 📍 Friends → "Show friends where I am", pick the other, 1 hour. | Phone 2 gets a notification and a card on its Feed. Its Friends map shows phone 1's face where it is, with the distance and walking minutes, and it moves every ~10 s while phone 1 has the app open. | ☐ | ☐ | |
| M5 | Phone 1 locks its screen for 2 minutes, then starts recording a walk with the screen locked. | While locked and not recording, phone 2 sees "Last position … min ago" (expected). Once recording, the position moves again even with phone 1 locked. | ☐ | ☐ | |
| M6 | On phone 1, inside a privacy zone, then tap Stop on the Feed. | Inside the zone phone 2 sees "In a privacy zone". After Stop, phone 1 disappears from phone 2's map within ~10 s. | ☐ | ☐ | |
| M7 | Phone 1 invites phone 2 for a walk (profile → "Walk with me?"). Both tap "Show where I am until we meet" in the invite, then walk towards each other. | Each sees the other on the invite's small map with the distance falling. Within ~40 m both get "You met …!" and the sharing in the invite stops by itself. | ☐ | ☐ | |
| M8 | Map → ✏️ Routes → New. Tap 4–5 points along streets, drag one, tap one to remove it, then Loop. Save with a name. | The line goes along streets and footpaths (or straight, with a note saying why), with km, ~minutes and ↑ climb. The route opens with its map, numbers and an empty leaderboard. | ☐ | ☐ | |
| M9 | On the route: Share, then open the link on a computer. | The web page shows the route's line, km and minutes, "Drawn by …" and a button to the app; a chat preview shows the route's picture. | ☐ | ☐ | |
| M10 | On the route: Walk it, then Start walk and walk the whole route outdoors. Finish. | The Walk screen shows the route on a small map with your dot and "~… km to go". After finishing, the walk shows "You finished the route in …" with your place, and your time is on the route's leaderboard. | ☐ | ☐ | |
| M11 | Challenge the second phone's account (a Walking Buddy) to the route. It walks it the other way round. | Phone 2 gets "… walked the route … in …. Can you beat it?", which opens the route. After its walk, phone 2's time is on the leaderboard and phone 1 gets "… walked your route …". | ☐ | ☐ | |
| M12 | Finish a walk of at least 1 km (or open the Feed after one). | A sheet celebrates the new achievements with confetti and a short buzz: the highest tier one big, the others listed. It does not come back for the same ones. | ☐ | ☐ | |
| M13 | In that sheet (or on an unlocked badge in Profile → Achievements): 📸 Story, then pick Instagram. Then 📝 To the Feed. | Instagram opens a 1080×1920 card with the badge in its tier's colours, its name, your name and the day. The Feed post appears once. | ☐ | ☐ | |
| M14 | Profile → Achievements: pin three unlocked badges, try a fourth, then open your profile from the second phone. | A fourth is refused ("Up to 3 pinned"). The other phone sees the three big badges first, in order, then the rest as chips. Locked secret badges show "❔ Secret achievement". | ☐ | ☐ | |
| M15 | Admin → a user → Guide: make the first phone's account a guide. On that phone: Map → ✏️ Routes, draw a route through 3–4 sights, then on it "🎧 Make it a tour". | The profile shows "🎧 Verified guide". The tour editor opens with the route on the map. | ☐ | ☐ | |
| M16 | In the editor: tap the route at 3 places to add stops, each with a story; give one a photo and one a question. Reorder two, then turn on Published. | Each stop appears numbered on the map and in the list; a stop far off the route is refused. Published needs 3 stops; then the tour is on Discover → 🎧 Walking tours for others in the city. | ☐ | ☐ | |
| M17 | Second phone: Discover → the tour → Start the tour → Start walk, and walk it outdoors. | The Walk screen shows "Next stop: … N m". At each stop the phone buzzes and the stop's story opens by itself; the question gives points for the right answer. Locked stops show 🔒 until reached. | ☐ | ☐ | |
| M18 | Reach the last stop, rate the tour, finish the walk. | "You finished the tour!" with points and stars, then the "First tour" badge. The guide's phone gets "… finished your tour". The tour page shows the rating, "Finished by 1" and the time on the leaderboard. | ☐ | ☐ | |
| M19 | Both phones' accounts follow each other. Phone 1: Profile → 👯 My squads → ＋ New squad: a name, a sign, 10 km, invite phone 2. | Phone 2 gets "… invites you to the squad …"; it opens the squad with Join / No thanks. After Join, both see 2/5 members and "0,00 of 10 km", and the Feed's "This week" box shows the squad. | ☐ | ☐ | |
| M20 | Phone 1 walks about 1 km. On phone 1, tap 👋 Coming? next to phone 2's account. Try it again. | Phone 1's kilometres show in the squad; phone 2 is "no walk yet". Phone 2 gets "…: Coming? … is waiting for your walk this week". The second try shows "Sent" and is not offered again until tomorrow. | ☐ | ☐ | |
| M21 | Lower the goal (squad settings, owner) and see it applies from next week. Then phone 2 walks enough for the goal. | Settings say the new goal applies from next week; this week keeps its goal. After phone 2's walk is processed, both phones get "Your squad … hit this week's goal! 🔥", the bar is full, the streak is 1 and both have +15 points. | ☐ | ☐ | |
| M22 | Feed → the bingo card ("Weekly bingo"). Tap a square, then do two easy ones (send 3 cheers, a "Walk with me?", a post…) to make a line. | Each square explains itself and "Go" opens the screen that helps. After the line, opening the card shows confetti, "New line!", +10 points; it does not come back for the same line. | ☐ | ☐ | |
| M23 | On phone 2, open the bingo: the Walking Buddies list shows phone 1 with its squares and lines. On phone 1 turn off "Let my Walking Buddies see…". | Phone 2 sees only numbers (never which squares). After the switch, phone 1 is gone from phone 2's list. | ☐ | ☐ | |
| M24 | Phone 1 (profile city set, a few walks there): Map → 🌫️ Fog. | The city is under a lilac fog with clear hexagons along the streets walked; dashed neighbourhood outlines with names; "x% of {city} free of fog" above the map. Pinch-zooming stays smooth. | ☐ | ☐ | |
| M25 | Phone 1: record a new walk of at least 1 km through streets never walked before. When it is processed, open Fog again. | The new streets are clear; "+N new this month" grew; Achievements → points history shows "New streets cleared of fog +5" (for 25+ new hexagons). | ☐ | ☐ | |
| M26 | Phone 1 in the city ranking (Discover → ranking → join with a pseudonym), phone 2 not. Phone 1 walks about 1 km inside one neighbourhood. | Phone 1 gets "You took the neighbourhood …! 👑"; that neighbourhood turns pink with 👑 on the map and is first in the list. Phone 2 sees phone 1 only by its pseudonym and score, never the name. | ☐ | ☐ | |
| M27 | Phone 2 joins the ranking and walks more than phone 1 in the same neighbourhood that month. | Phone 2 takes it; phone 1 gets one "Someone took … from you" (at most one a day). Tapping it opens Fog. | ☐ | ☐ | |
| M28 | Phone 1 (city with places loaded): Discover → 🃏 Place cards. | The album lists the city's cards by neighbourhood, locked ones striped with "?" and their kind; "x / y cards in {city}", "★ n of m rare". The filters work. | ☐ | ☐ | |
| M29 | Tap a locked card → "Show me where". | The fog map opens zoomed in on a ❔ pin at that place. | ☐ | ☐ | |
| M30 | Walk past a sight (within ~100 m), finish the walk. | One "You unlocked the card …!" notification (the push names no place); the card shows its sign and name, and a rare one its story with "From Wikipedia ↗". Points history: "New place card +3" (rare +10). | ☐ | ☐ | |
| M31 | From 14 December: open the bingo when the card has "2 place cards". | The square fills after two new cards that week; "Go" opens the album. | ☐ | ☐ | |
| M32 | Walk screen → "🔊 Voice coach": switch it on, pick "every half kilometre", tap "▶ Try it" with music playing. | A sample split is spoken in the app's language; the music drops while it talks and comes back after. | ☐ | ☐ | |
| M33 | Start a walk with the coach on, lock the screen, walk 1 km. | At 500 m and 1 km a spoken split (distance, minutes, pace); pause and resume are announced; at the end "Walk finished …". | ☐ | ☐ | |
| M34 | With "locked place card" on, walk towards a ❔ pin on the fog map. | About 120 m before it: "About … metres away, a locked card: …", once per card; the card unlocks after the walk as before. | ☐ | ☐ | |
| M35 | Start a walk and walk 300 m with the screen on. | The map under the dial draws your line and moves with you; ❔ locked cards around; "Hide the map" hides it and the choice stays. | ☐ | ☐ | |
| M36 | A buddy shares their live walk with you ("📍 Share where you walk") while you walk too. | Their name appears as a dot on your walk map and moves every ~20 s; it disappears when they finish. | ☐ | ☐ | |
| M37 | Walk 300 m, ride a bus or car for 2+ minutes, walk 300 m, finish. | The result says "… km were not counted"; distance and time are the walking only; the route has no line along the ride. | ☐ | ☐ | |
| M38 | First walk on a fresh install: allow "Physical activity" (Android) / "Motion & Fitness" (iPhone). | The walk records as usual; declining also records as usual. | ☐ | ☐ | |
| M39 | Buddy's live card → "🙋 I'm coming too" → in the chat each side taps a quick line. | The walker sees "Bring me a coffee!" etc., the buddy "OK, on my way!" etc.; one tap sends it with a push to the other. | ☐ | ☐ | |
| M40 | Map tab: tap Me, Fog, City, Curated; tap ✏️ and "📍 Friends" on the map. | One row of tabs; Fog opens under the same header; ✏️ opens Routes, the pill Friends; with a friend sharing, the pill is pink with the count. | ☐ | ☐ | |
| M41 | Group walks → Upcoming: tap Today, Weekend, 7 days; Pace and Distance; "📍 Near me". | Walks come under a heading for each day that stays at the top; filters combine; no match shows "Clear the filters". | ☐ | ☐ | |
| M42 | Scroll to the end of a long list of group walks or Walking Clubs; on Clubs switch Popular / New. | More load on their own, with no repeats; Popular puts the most members first. | ☐ | ☐ | |
| M43 | "📤" on a public group walk, a Walking Club, a squad and the ranking card (when you have a place) → pick Facebook, Instagram or WhatsApp. | A 1080×1920 picture arrives with the walk's or club's link; the squad card has no member names, the ranking card only the pseudonym. | ☐ | ☐ | |
| M44 | Discover → 🏆 card: read the 🏙️ line, tap "The battle of the cities ›", switch "Total km" / "km per walker", tap 📤 (when your city is in). | The line says your city's place (#N of M) or that it joins with 5 walkers; the sheet lists the cities with yours marked and last month's winner; the order changes with the tab; the story card shows the city's place and km, no person. | ☐ | ☐ | |
| M45 | Start a walk and stay in one spot (or leave the phone on a table) for 15 minutes; then tap "Keep going", walk on, and stop again for 15 minutes. | A notification asks "Still walking?" with "End walk" and "Keep going" (iOS: no buttons, the walk screen shows them); "Keep going" stops the questions until you move; it asks again after the next stop. | ☐ | ☐ | |
| M46 | Leave a walk running without answering "Still walking?" for an hour. | The walk ends by itself with "Your walk has ended"; in My walks it ends where you stopped, and its time is only the walking. | ☐ | ☐ | |
| M47 | During a walk, ride in a car or a bus for a few minutes (as a passenger), then walk again and finish. | Within about two minutes of riding, a notification asks "Riding something?" with "Pause" and "End walk"; after finishing, the walk says "🚗 … km were not counted" and only the walking counts. | ☐ | ☐ | |
| M48 | Finish a walk with "Finish" and watch the result under the dial. | "Processing the route…" turns into the walk's distance and time within a few seconds, not a minute. | ☐ | ☐ | |
| M49 | On the home screen tap "Walk with me?", then "🚶 Walk now? Who's coming?". On a buddy's phone, open the notification and tap "⏱️ In 15′". | The invitation is sent at once, for your city, for an hour; the buddy's answer shows as "I'm in!" and the chat says "⏱️ I'm in! There in 15 minutes". | ☐ | ☐ | |
| M50 | On the Walk screen tap "🎲 Give me a mission", then "🎲 Another"; walk so that you do it and finish. | A mission card, one re-draw only; after the walk is processed the card says "Mission accomplished! +15 points" and a notification comes. | ☐ | ☐ | |
| M51 | Tap "👻 Race your past self", pick a past walk, start a walk (voice coach on or off) and walk a little faster than that walk. | The screen shows "👻 … ahead of your past self"; the coach says it at its steps; past that walk's distance it says you won; the result says who had the faster pace. | ☐ | ☐ | |
| M52 | (Needs two cities close in this month's battle.) In Settings, check "Notify me when my city closes in…"; after 17:00, wait for the notice. | "… is only N km ahead of your city!" at most every three days; tapping it opens the battle of the cities. Turning the setting off stops it. | ☐ | ☐ | |
| M53 | Start a walk. | The Walk screen says how far the nearest of 3 chests is; the map shows them (🧰, 🎁 at a partner shop). | ☐ | ☐ | |
| M54 | Walk to a chest. | "You found a chest!" with "Open it!"; the tap shows the chest opening with gold coins for 5 seconds, then the points (and the coupon at a shop). | ☐ | ☐ | |
| M55 | Open "🎟️ My coupons" and a coupon; let the shop scan its QR with the phone camera. | The shop's page opens with the code; "Redeem" says it worked; the coupon moves to "Earlier" as used. A second scan says it was already used. | ☐ | ☐ | |
| M56 | Two buddies in the safety check-in (Walk → "Choose buddies"); one of them unfollows you. Start a walk. | The other one sees the walk. The Walk screen names who sees you, and says who does not, with "Choose who sees you". | ☐ | ☐ | |
| M57 | Start a walk in flight mode with the safety check-in on, then turn the connection on. Then stop sharing by hand, close the app from the recent apps and open it again. | First "Nobody sees where you are"; within about a minute of the connection the buddy sees the walk. After stopping by hand, sharing stays off. | ☐ | ☐ | |
| M58 | Press Back on each of the five tabs, with gesture and with 3-button navigation. Then start a walk, press Back on the Feed and choose "Exit". Open the app again. | From the other tabs Back goes to the Feed; there it asks. Back again or "Cancel" stays, "Exit" leaves. During a walk it says the walk keeps recording, and it does: the walk is there when the app opens again. | ☐ | ☐ | |
| M59 | Write something in a new post, then press Back, "‹ Back" and a tab. Do the same with nothing written. | With text it asks "Leave without saving?", and "Keep editing" keeps the text. With nothing written it leaves at once. | ☐ | ☐ | |
| M60 | Sign in with a new account. Go through the introduction, with Back once in the middle. Then open Walk, Map, a Walking Club and the Safety Center. Sign in with an older account too. | Seven steps, each with its part of the screen lit up; Back goes one step back. It does not come again by itself, only from Settings. Each of the four screens has one hint, which "Got it" closes for good. The older account sees none of it. | ☐ | ☐ | |
| M61 | Open the introduction from Settings with the phone's largest text, and once with TalkBack (VoiceOver). | "Next" and "Skip" are always on the screen. The screen reader reads each step and nothing behind it. | ☐ | ☐ | |
| M62 | Sign in, and close the app from the recent apps within a few seconds. Open it again. Leave it closed for at least 20 minutes, open it, close it again at once, and open it once more. | Still signed in every time. | ☐ | ☐ | |
| M63 | Leave the app for at least 20 minutes, turn on flight mode just as you open it, look at two tabs, then turn flight mode off. Do it once during a walk too. | It says there is no connection, but you stay signed in, and everything loads when the connection is back. The walk syncs. | ☐ | ☐ | |
| M64 | Settings → Support: open each of the four links, and come back with Back each time. Then change the app's language and open them again. | Each opens the right page in the browser, in the app's language; Contact shows the email address. Back returns to Settings. | ☐ | ☐ | |

## N. The Feed as a place where people talk (app 0.22.0)

Needs two phones or accounts, A and B, in the same city, and a third person for N7. Everyone needs app 0.22.0: an older app does not have most of this. Alone, with one phone, you can do N2, N6, N10 and most of N12.

| # | What to do | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| N1 | A new account that follows nobody opens the Feed and scrolls to the end. | Under the big card: "Από την πόλη σου", the week's photo theme, the next group walks, new clubs, then posts. More posts load by themselves. At the end: "Αυτά ήταν όλα. Καλή βόλτα!". | ☐ | ☐ | |
| N2 | Scroll far down, open a post, press Back. | The Feed is at the same post, not at the top. | ☐ | ☐ | |
| N3 | A writes a post for "Η πόλη μου". B, who does not follow A, opens the Feed. Then B changes city (possible three times in 30 days). | B sees it under the city's name, and no longer after changing city. | ☐ | ☐ | |
| N4 | B reacts to A's post for the first time. A taps the names under the reactions. | B is told once that names show. A sees who reacted, with a Follow button. | ☐ | ☐ | |
| N5 | B comments, A replies, B gives a heart to the reply. In a comment, type @ and the first letters of a buddy's name. | The reply sits under the comment. The buddy is in the list, becomes a link and gets a notification that opens the post. | ☐ | ☐ | |
| N6 | Finish a walk and tap "Γράψε κάτι". | The post has only the distance and time, and goes to the city unless you change it. No route is attached. | ☐ | ☐ | |
| N7 | After a group walk of three has ended, open it on all phones. | "Ποιοι ήρθαν" with Follow buttons, "Θα ξαναερχόμουν" for those who did not organise it, the recap for the organiser on the first day. The recap names only the one who made it and those who tapped "Ναι", and shows only photos their owner put in. | ☐ | ☐ | |
| N8 | The organiser repeats the walk. | Those who tapped "Θα ξαναερχόμουν" get an invitation. | ☐ | ☐ | |
| N9 | As a club's admin, post a question with three answers. Vote from the other phone, then change the vote. | Results show after voting, in percentages; the one who asked sees them from the start. Nobody sees who voted for what. | ☐ | ☐ | |
| N10 | From its "⋯" menu, share a public post of someone with a public profile ("📤 Κοινοποίηση"). Open the link on a computer, then on a phone with the app. | The web page shows the post, its author and how many reactions and comments it has, but no comments and not who reacted. On the phone the app opens the post. | ☐ | ☐ | |
| N11 | During the day, get two or more people to react to a post of yours. **Do not open the bell:** that marks the reactions as read. Look at the phone between 19:00 and 21:00, then open the bell. | No notification during the day. In the evening one for all of them ("… και άλλος ένας" for two people, "… και 2 ακόμη" for three). It waits if CITYROVA sent something else in the last three hours. In the bell they are one line. | ☐ | ☐ | |
| N12 | Dark theme, and the largest font: Feed, post, new post with a question, ended group walk. | Every button is readable and nothing is cut off at the right edge. | ☐ | ☐ | |
| N13 | With the phone locked, get three comments on one post within a few minutes, from two people or more. | The first arrives at once. The others come together, about half an hour after it. | ☐ | ☐ | |

## H. Account and stability

| # | What to do | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| H1 | Press Home, use other apps for 10 minutes or more, then come back to CITYROVA. Repeat a few times during the day. | The app comes back where you were, or reloads to the Feed still signed in. **Watch for a crash:** on the emulator, Android System WebView once crashed after Home. If it happens, note the WebView version (Settings → Apps → Android System WebView). | ☐ | ☐ | |
| H2 | Turn the phone's font size to the largest, then open Feed, a group walk and Settings. | Text grows and nothing important is cut off or overlaps. | ☐ | ☐ | |
| H3 | Profile → Safety Center → Request my data. | The "your data is ready" notification arrives. The file downloads and opens. | ☐ | ☐ | |
| H4 | Settings → Sign out of all devices (with the second phone or the website signed in to the same account). | Every other session is signed out. | ☐ | ☐ | |
| H5 | Profile → Safety Center → Delete account (the email account). | It asks for the password, and shows the grace period and the exact date **before** you confirm. | ☐ | ☐ | |
| H6 | At the end, delete both test accounts (H5), unless you keep them for the next run. | — | — | — | |

## L. Links from outside the app (needs the Play install and the live domain)

| # | What to do | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| L1 | With the phone on USB, run `adb shell pm get-app-links gr.cityrova.app`. | `cityrova.gr: verified`. If it says `1024` or `legacy_failure`, `assetlinks.json` does not have the Play signing key's SHA-256 ([OWNER_SWITCH_ON.md](OWNER_SWITCH_ON.md) §1). | ☐ | ☐ | |
| L2 | From Messages or Gmail, tap links to a shared route (`/r/…`), a group walk (`/walks/…`), a club (`/clubs/…`), a city (`/explore/…`) and a profile (`/@…`). | Each opens in the app on the right screen, without asking which app to use. | ☐ | ☐ | |
| L3 | Uninstall the app. Open a club link in Chrome and tap "Get it on Google Play". Install, open, sign in. | After sign-in, the app opens that club (the install referrer). | ☐ | ☐ | |

## After the run

- **Results:** copy the G1–G12 results into the Results table of [GPS_DEVICE_MATRIX.md](GPS_DEVICE_MATRIX.md). That is C1–C12, with L1–L3 as G12: a row per phone.
- **Failures:** keep this sheet with its notes. A failure becomes a fix in the code; this sheet is the bug report.
- **The device matrix** asks for a phone from each group (Samsung, Xiaomi, Oppo/Realme, an old Android, a low-end phone) before the production track. Each one needs at least section C. The rest needs only one phone.
- **iPhone:** when the iOS app is built, run cases I1–I9 of [IOS_RELEASE.md](IOS_RELEASE.md) as well.
