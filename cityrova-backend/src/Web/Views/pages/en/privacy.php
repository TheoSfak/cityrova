<?php
$entity = config('app.legal_entity');
$address = config('app.legal_address');
$privacyEmail = config('app.privacy_email');
$grace = (int) config('auth.deletion_grace_days', 14);
?>
<h1>Privacy Policy</h1>
<p class="lede">CITYROVA is a social network for walking. To work it needs some of your personal data, including your location while you record a walk, or while you choose to show friends where you are. Here we explain what we collect, why, who sees it and how you delete it.</p>

<div class="callout">
    <p><strong>In short:</strong> your exact real-time location is never public; only the buddies you pick see it, and only when you turn it on, for a walk or for a set time. Your routes stay private until you choose to publish them. The start and end of every route are hidden automatically. We do not sell your data.</p>
</div>

<h2>1. Who is responsible</h2>
<p>The controller is <?= e($entity) ?><?= $address ? ', ' . e($address) : '' ?>. For anything about your data write to <a href="mailto:<?= e($privacyEmail) ?>"><?= e($privacyEmail) ?></a>.</p>

<h2>2. What we collect</h2>
<table>
    <thead><tr><th>Category</th><th>What it includes</th><th>Why</th></tr></thead>
    <tbody>
    <tr><td>Account</td><td>Email, password (only as an encrypted hash), Google identifier if you sign in with Google</td><td>Signing in and account security</td></tr>
    <tr><td>Profile</td><td>Username, display name, bio, city, profile photo; if you fill them in, also your walking pace and times and whether you are looking for company</td><td>So your friends can find and recognise you</td></tr>
    <tr><td>Date of birth</td><td>The date is never shown to anyone. Your age group (e.g. 35-44) shows only if you choose so</td><td>The service's age limit (18+); suggesting people close to your age first</td></tr>
    <tr><td>Location (GPS)</td><td>GPS points only while you record a walk you started; your latest position only while you show friends where you are; your position rounded to about 1 kilometre, only when you tap "Near me" in group walks</td><td>Recording the route, distance, pace, personal map; showing the people you picked where you are; placing treasure chests and finding group walks near you</td></tr>
    <tr><td>Social content</td><td>Posts, with the place or theme you choose for them, comments and replies, reactions, who you mention with @, your votes on questions, photos, group walk chat messages, direct messages; for a group walk you went on, whether you want your name in its recap and whether you would come again</td><td>Running the social network</td></tr>
    <tr><td>Challenges</td><td>Which challenges you take part in and your progress (distance, walks, minutes or days), worked out from your walks</td><td>Running challenges and their leaderboards</td></tr>
    <tr><td>Steps</td><td>Only if you allow it: the total steps of each walk, as your phone counted them</td><td>Telling a walk from a ride on a bike or in a vehicle</td></tr>
    <tr><td>Chests and coupons</td><td>Where your chests appeared and which you opened, which coupons you won and when they were used</td><td>Running the chests and gifts, preventing cheating</td></tr>
    <tr><td>Guide application</td><td>Only if you apply: what you write about your tours, your city and our answer</td><td>Deciding who becomes a guide</td></tr>
    <tr><td>Technical data</td><td>IP address, device type, notification token, app language</td><td>Security, preventing abuse, sending notifications</td></tr>
    <tr><td>Consents</td><td>Which version of the Terms and this Policy you accepted, and when</td><td>Proof of compliance</td></tr>
    </tbody>
</table>

<h2>3. How we protect your location</h2>
<ul>
    <li>GPS runs only during a walk you started, with a visible notification on your phone. It stops as soon as you press "Finish" or "Cancel". While the app is open it also reads your position to show it on its maps; that stays on your phone, unless you are showing friends where you are or tap "Near me" (below).</li>
    <li><strong>Treasure chests:</strong> while you record a walk, your phone also sends your position so that chests can appear around you and open when you get close to them. We keep where the chests were, not that position.</li>
    <li><strong>"Near me":</strong> if you tap it in group walks, your phone sends its position rounded to about 1 kilometre, so we can show you the ones starting around there. We use it only for that search and do not store it in your account.</li>
    <li>There is no public live location. Live Cheers show your buddies only that you are walking and how far you have gone.</li>
    <li>The map on the walk screen draws your line from your phone’s own recording and shows it to nobody. On it you see only Walking Buddies who are sharing their own walk with you right then.</li>
    <li><strong>Live location sharing</strong> is off by default. You turn it on for one walk, for the Walking Buddies you pick. They see your latest position, rounded to about 10 metres, not your route. While you are inside a privacy zone they see nothing. Sharing stops when you turn it off or the walk ends, and we keep no separate copy of your position.</li>
    <li><strong>"Show where I am"</strong> is off by default too. You pick Walking Buddies and a time, from 15 minutes to the end of the day, or, in a walk invite, you show its people where you are for an hour or until you meet. Your phone sends its position only while you share and only while the app is open or you record a walk. We keep only your latest position, show it rounded to about 10 metres, show nothing while you are inside a privacy zone, and delete it as soon as you share with nobody. Sharing stops when you stop it, when the time runs out, when you meet, when the invite ends, or if either of you blocks the other.</li>
    <li>Every route is private by default. It becomes visible only if you publish it, and only to the audience you choose.</li>
    <li>Before anything is published we automatically remove the start and end of the route, and the parts inside your privacy zones (for example home or work).</li>
    <li>The city activity map is aggregated: it shows only areas where at least 5 different people walked, at least 24 hours later, and nobody can see individual routes.</li>
    <li>We remove EXIF metadata, GPS coordinates included, from every photo you upload.</li>
</ul>

<h2>4. Legal basis</h2>
<p>We process your data to perform our contract with you, that is to provide the service (GDPR Article 6(1)(b)). For security and abuse prevention we rely on our legitimate interest (Article 6(1)(f)). For push notifications and the phone's location permission we ask for your consent, which you can withdraw at any time in your phone's settings. For the website statistics we rely on your consent (Article 6(1)(a)), which you withdraw from “Cookie settings” at the bottom of every page.</p>

<h2>5. Who sees what</h2>
<ul>
    <li><strong>Public profile:</strong> username, display name, photo, bio and whatever you publish as public. Profiles are private by default. A public post of a public profile also has its own page on cityrova.gr, which anyone with the link can open, and it shows in the feed of people who declare the same city. The page shows how many comments and reactions it has, not whose they are.</li>
    <li><strong>“My city”:</strong> if you choose this audience for a post, it is seen by your followers and by users who declare the same city on their profile, even if your own profile is private. We don’t check where anyone lives, so write what you would also say in a public square. A post with a walk’s route cannot go to this audience.</li>
    <li><strong>Reactions, comments and @:</strong> whoever sees a post also sees who reacted, who commented and who it mentions. Reactions from before names were shown are counted without a name. Only your Walking Buddies, members of a club you are both in, and people writing in a conversation where you have written too can mention you with @.</li>
    <li><strong>Questions with votes:</strong> people who see the question can see how many chose each answer, once they have voted or once it has closed. Whoever asked sees these numbers from the start. We keep your own vote so that you can change it, and we show it to nobody, not even to whoever asked.</li>
    <li><strong>Walking Buddies</strong> (people who follow each other): also what you share with "buddies", "Fancy a walk?" invitations and Live Cheers.</li>
    <li><strong>Group walk members:</strong> your name and your messages in the walk's chat. After the walk, those who came see who else came. If you tap “I would come again”, only the organiser is told.</li>
    <li><strong>A group walk’s recap:</strong> one shared post with the walk’s title, day and city, never its meeting point. Your name shows only if you say yes or if you publish it yourself, and you can change your mind at any time; otherwise you are counted among the “more”. A photo goes in only if the person who uploaded it chooses it. It is seen by those who came and by the audience chosen by whoever published it.</li>
    <li><strong>Old walks:</strong> your feed may remind you of a walk you once made with a Walking Buddy. Only you see it, and you can turn it off in Settings.</li>
    <li><strong>Direct messages:</strong> only you and the recipient. You decide who can message you (buddies, people you follow, or nobody). If you report a message, the moderation team sees only that message.</li>
    <li><strong>Challenge participants:</strong> your name and progress on the leaderboard, unless you choose not to appear. Never your routes.</li>
    <li><strong>Squad members:</strong> if you join a squad, its members see your name, your kilometres this week and whether you walked this week. Never routes, places or times. A member can send you a “Coming?” once a day. You join only when a Walking Buddy invites you, and you leave whenever you like; if you block a member, you are not left together in any squad.</li>
    <li><strong>Weekly bingo:</strong> your card is measured from what the app already records (walks, cheers, Moments, invitations, posts, routes, tour stops). Your Walking Buddies see only how many squares and lines you have that week and whether you filled the card, never which ones. Turn it off whenever you like on the bingo screen.</li>
    <li><strong>Fog and neighbourhoods:</strong> your city’s fog is made from the hexagons we already keep for your private map, and only you see it. If you are in the city ranking, whoever holds a neighbourhood in a month is shown to other users by their pseudonym and how many hexagons they walked there, never by their name or routes. Only the route outside your privacy zones counts. To name neighbourhoods we ask OpenStreetMap (the Overpass API) once per city for the area names inside the city’s bounds, with no user data at all.</li>
    <li><strong>Place cards:</strong> which cards you have unlocked comes from the hexagons of your private map, and only you see it, with the date and the walk that unlocked each one. Others see only the related achievements, if you show your achievements. If you add a place to a post, those who see the post learn that you have been there. We ask OpenStreetMap (the Overpass API) for a city’s sights once and Wikipedia for their articles’ summaries, with no user data at all. The “From Wikipedia” link opens the article in your browser, only if you tap it.</li>
    <li><strong>Voice coach:</strong> its settings stay on your phone and the voice comes from your phone’s own speech engine. What it says (distance, time, pace, a card near you) is worked out on the phone and sent nowhere.</li>
    <li><strong>Processors:</strong> our hosting provider, email provider and Google (Sign-In, and Firebase Cloud Messaging for notifications). They receive only what they need to do their job.</li>
    <li><strong>Maps:</strong> the map background comes from OpenFreeMap (openfreemap.org), a free map service built on OpenStreetMap data. When a map opens, your browser or phone asks it for the pieces of the map, so it sees your IP address, as any website does. We send it nothing about you or your walks. On the few devices that cannot draw that map, the background comes the same way from OpenStreetMap's own map server.</li>
    <li><strong>Routes you draw:</strong> when you draw a route, the points you tap on the map are sent from our server, with nothing else about you, to openrouteservice (run by HeiGIT gGmbH in Germany), to find the line along streets and footpaths. If that service is off, the points are joined with straight lines and never leave us. A route you draw stays yours until you share it by link; then anyone with the link sees it, with the times of those who walked it. Your time goes on its leaderboard only if you walk the route with "Walk it", and you can take it off whenever you like.</li>
    <li><strong>Walking tours:</strong> when you walk a tour, the app checks on your phone how near you are to its next stop. Only when you get there does it send your position at that moment, so we can check you are within a few dozen metres; we keep which stops you reached and when, your answers to its questions and your rating, not that position. The guide sees how many people finished the tour and the average rating, not who rated what. A guide's tour, its stops, stories and photos are public once published. Only our team reads a guide application.</li>
    <li><strong>Partner shops:</strong> they see how many of their coupons were given, how many were used and when, and by how many different people; when you show a coupon, they see whether it is valid. Never your name, profile or routes. A shop's chest appears because your walk passes close to it, not based on your profile. Some shops pay to take part.</li>
    <li><strong>City ranking:</strong> only if you join the ranking from the app, the city’s page at cityrova.gr shows, with the pseudonym you pick, your kilometres, walks and points of the month and of all time in that city. Never your name, username, profile or routes. The ranking shows only with at least 5 people in it. We keep who were each month’s top three, for the “City ambassador” badge. Leave whenever you like, and you no longer appear. A city’s total kilometres and walkers are shown only as totals, with at least 5 walkers, and cities are compared by these totals in the battle of the cities.</li>
    <li><strong>Signing in from your browser:</strong> when you sign in at cityrova.gr/app, we store one necessary cookie that keeps you signed in. It is not used for statistics or advertising and it is deleted when you sign out.</li>
    <li id="analytics"><strong>Website statistics:</strong> on the cityrova.gr website, and only if you tap “Accept” on the cookie message, we use Google Analytics, from Google Ireland Limited, to count how many people visit and which pages they read. It sets cookies (_ga) and receives your IP address, your browser and device, the page you read without the parameters in its address, and the page you came from. We do not load it in the admin area, on password reset, email confirmation or account deletion. We do not tell it who you are, and the app does not use it. Advertising features and Google signals are off. Google may also process the data in the USA, under the EU-US Data Privacy Framework. Change your mind whenever you like from “Cookie settings” at the bottom of every page.</li>
</ul>
<p>We do not sell personal data and do not use it for targeted advertising.</p>

<h2>6. How long we keep it</h2>
<ul>
    <li>We keep your account data while the account is active.</li>
    <li>The raw GPS points of a walk are deleted <?= \Cityrova\Modules\Walk\WalkSessionService::KEEP_POINTS_DAYS ?> days after the walk. Its route, distance and time stay until you delete the walk or your account.</li>
    <li>Chests are deleted after <?= \Cityrova\Modules\Rewards\RewardService::KEEP_CHEST_DAYS ?> days. Coupons and a guide application are deleted with your account.</li>
    <li>Notifications in the app are deleted 90 days after they arrive once you have seen them, and after 180 days if you never did.</li>
    <li>Security records (such as sign-ins) are kept for a limited time.</li>
    <li>Website statistics are deleted from Google Analytics after 14 months. Its cookies expire after 2 years, or when you withdraw your consent.</li>
    <li>After account deletion your personal data is deleted or anonymised, and the city map is recalculated without it.</li>
</ul>

<h2>7. Your rights</h2>
<p>You have the right of access, rectification, erasure, restriction, portability and objection. You can exercise most of them yourself in the app (Settings). For the rest write to <a href="mailto:<?= e($privacyEmail) ?>"><?= e($privacyEmail) ?></a>. You can also complain to the Hellenic Data Protection Authority (www.dpa.gr), or to the data protection authority of the country where you live or work, in any EU or EEA country (Iceland, Liechtenstein, Norway). In the United Kingdom that is the Information Commissioner’s Office (ico.org.uk), and in Switzerland the Federal Data Protection and Information Commissioner (FDPIC, edoeb.admin.ch).</p>

<h2>8. Deleting your account</h2>
<p>Delete your account in the app or on the <a href="<?= e(url('/account-deletion')) ?>">Delete account</a> page, even if you no longer have the app. The account is deactivated at once and permanently deleted after <?= $grace ?> days. Until then you can cancel the deletion by signing in again.</p>

<h2>9. Age</h2>
<p>CITYROVA is for adults aged 18 and over only. If we learn that an account belongs to a minor, we will delete it.</p>

<h2>10. Changes</h2>
<p>If we change anything important in this policy, we will tell you in the app before it takes effect.</p>
