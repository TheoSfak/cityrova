<?php
require __DIR__ . '/../../site/_home_media.php';
$support = config('app.support_email');
?>
<section class="panel panel--mint page-hero" aria-labelledby="page-title">
    <div class="panel__inner split">
        <div>
            <h1 id="page-title">Help</h1>
            <p class="lede">Answers to the most common questions. Can’t find yours? Write to us at <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>.</p>
            <ul class="topic-chips" aria-label="Topics">
                <li><a href="#start"><span aria-hidden="true">🚀</span> Getting started</a></li>
                <li><a href="#walks"><span aria-hidden="true">🚶</span> Walks</a></li>
                <li><a href="#tours"><span aria-hidden="true">🎧</span> Walking tours</a></li>
                <li><a href="#routes"><span aria-hidden="true">✏️</span> Routes</a></li>
                <li><a href="#people"><span aria-hidden="true">🤝</span> People</a></li>
                <li><a href="#achievements"><span aria-hidden="true">🏅</span> Achievements</a></li>
                <li><a href="#account"><span aria-hidden="true">⚙️</span> Your account</a></li>
            </ul>
        </div>
        <div class="page-hero__stage">
            <div class="collage collage--solo">
                <figure class="snap snap--arch"><?= $photo('15141438', 'People walk a stone path between olive trees on a sunny day.', false, '(max-width: 900px) 92vw, 560px') ?></figure>
                <p class="sticker sticker--pink sticker--a" aria-hidden="true">💬 Ask us anything</p>
            </div>
        </div>
    </div>
</section>

<section class="panel panel--plain qa-panel" aria-label="Questions">
    <div class="panel__inner">
        <section class="qa-group" id="start" aria-labelledby="start-title">
            <div class="qa-group__head">
                <span class="tile__icon" aria-hidden="true">🚀</span>
                <h2 id="start-title">Getting started</h2>
                <p>Phones, countries, cities, languages and the price.</p>
            </div>
            <div class="faq">
            <details>
                <summary>Which phones does it work on?</summary>
                <p>Android phones with Android 8.0 or newer, from Google Play. On an iPhone, a tablet or a computer you use the same account at <a href="<?= e(url('/app')) ?>">cityrova.gr/app</a>, with everything except recording a walk.</p>
            </details>
            <details>
                <summary>Which countries is it in?</summary>
                <p>All over Europe: the 27 countries of the EU, Iceland, Liechtenstein and Norway, Switzerland and the United Kingdom, with more than 1,100 cities. See them all on the <a href="<?= e(url('/explore')) ?>">Cities</a> page.</p>
            </details>
            <details>
                <summary>My city is not on the list. What do I do?</summary>
                <p>Choose the nearest city for now and write to us at <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a> with your city’s name and country. We add cities regularly.</p>
            </details>
            <details>
                <summary>Who can sign up?</summary>
                <p>Adults only, 18 and over.</p>
            </details>
            <details>
                <summary>Which languages is it in?</summary>
                <p>English and Greek. The app starts in your phone’s language, and you can switch whenever you like.</p>
            </details>
            <details>
                <summary>Does it cost anything?</summary>
                <p>No. CITYROVA is free.</p>
            </details>
            </div>
        </section>
        <section class="qa-group" id="walks" aria-labelledby="walks-title">
            <div class="qa-group__head">
                <span class="tile__icon" aria-hidden="true">🚶</span>
                <h2 id="walks-title">Walks</h2>
                <p>Recording, who sees your walks, group walks.</p>
            </div>
            <div class="faq">
            <details>
                <summary>How do I record a walk?</summary>
                <p>Tap “Walk”. GPS records the distance, time, pace and route until you stop. Location in the background is used only while you record a walk you started.</p>
            </details>
            <details>
                <summary>What does the walk map show?</summary>
                <p>While you walk, under the distance you see your line, the locked place cards (❔) around you and, if a Walking Buddy is sharing their own walk with you right then, their dot. Nobody else appears. Your phone draws your line from its own recording. If you don’t want it, tap “Hide the map”.</p>
            </details>
            <details>
                <summary>What if someone drives or cycles?</summary>
                <p>Only walking counts. Wherever a walk moves faster than about 11 km/h for two minutes, that stretch is cut from the distance, the time and the route, and your walk says how many kilometres were not counted. The walking before and after counts as usual. While you ride, your phone tells you so and suggests pausing the walk.</p>
                <p>If you allow it, the phone also counts your steps during the walk. A walk faster than 8 km/h with almost no steps does not count for points, the ranking or challenges. With a wheelchair or a pushchair at walking pace you are never affected.</p>
            </details>
            <details>
                <summary>What if I forget to end a walk?</summary>
                <p>If you don’t move for 15 minutes, your phone asks “Still walking?”. Tap “End walk” and the walk ends where you stopped, or “Keep going” if you are just taking a break. If you don’t answer and stay still for an hour, the walk ends by itself, again where you stopped.</p>
                <p>Wherever you stay in one spot for five minutes or more (a coffee, a bench), that time does not count as walking time.</p>
            </details>
            <details>
                <summary>Who sees my walks?</summary>
                <p>Nobody, until you press “Post to the feed”. Even then, the start and end of the route are cut off, and the parts inside your privacy zones are never shown.</p>
            </details>
            <details>
                <summary>Who sees where I am right now?</summary>
                <p>Nobody, unless you turn it on. On the Map, “Friends on the map” → “Show friends where I am” shows where you are, rounded, only to the Walking Buddies you pick and for as long as you choose: 15 minutes, 1 hour, 3 hours or until tonight. Inside your privacy zones you are not shown. You can stop sharing whenever you like. Live location during a walk stops when the walk ends.</p>
            </details>
            <details>
                <summary>How do I join a group walk?</summary>
                <p>Find it in Discover, open it and tap “Join”. If the organiser approves requests, you are in once they accept. Then you see the exact meeting point and the walk’s chat.</p>
            </details>
            </div>
        </section>
        <section class="qa-group" id="tours" aria-labelledby="tours-title">
            <div class="qa-group__head">
                <span class="tile__icon" aria-hidden="true">🎧</span>
                <h2 id="tours-title">Walking tours</h2>
                <p>Walks with stops by verified guides.</p>
            </div>
            <div class="faq">
            <details>
                <summary>What are walking tours?</summary>
                <p>Routes with stops put together by a verified guide. Each stop has a story with text, photos or audio. Find them on Discover, under “Walking tours”, and on each guide’s profile.</p>
            </details>
            <details>
                <summary>How do I walk a tour?</summary>
                <p>Open it and tap to start. The app records your walk, and each stop opens as soon as you get there, within about 30 metres. The next stop always shows at the top of the screen.</p>
            </details>
            <details>
                <summary>How do I become a guide?</summary>
                <p>Guides are verified by the CITYROVA team. Write to us at <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a> with a few words about yourself and your city. Once verified, your profile shows the “Verified guide” badge.</p>
            </details>
            <details>
                <summary>How do I make a tour?</summary>
                <p>As a guide, tap “＋ New tour” on your profile and pick a route you have drawn. Tap on the route to add stops and write their stories. Until you publish it, it stays a draft that only you can see. Your published tours show on your profile and on your page at cityrova.gr.</p>
            </details>
            <details>
                <summary>How do I put QR codes at the stops?</summary>
                <p>Once your tour is published and its route has a link, open it in the app and tap “🖨️ QR codes for the stops”. A page to print opens, with one card for the start and one for each stop, two to an A4 page. Whoever scans a stop’s card sees the tour’s page with “You are at stop 3”. The stop’s story always opens in the app, once they are there. Put the cards up only where the place allows it.</p>
            </details>
            </div>
        </section>
        <section class="qa-group" id="routes" aria-labelledby="routes-title">
            <div class="qa-group__head">
                <span class="tile__icon" aria-hidden="true">✏️</span>
                <h2 id="routes-title">Routes</h2>
                <p>Draw, share and walk routes.</p>
            </div>
            <div class="faq">
            <details>
                <summary>How do I draw a route?</summary>
                <p>On the Map, tap ✏️ at the top right of the map, then “Draw a route”. Tap the points on the map you want to pass through. You see the distance and how long it will take.</p>
            </details>
            <details>
                <summary>What does “Walk it” do?</summary>
                <p>It starts a walk along the route, with its line on the map. When you finish, your time goes on the route’s leaderboard. You can take your time off the leaderboard whenever you like.</p>
            </details>
            <details>
                <summary>How do I challenge friends?</summary>
                <p>Open the route and tap “Challenge”. The friends you pick get the route, and whoever walks it goes on the leaderboard.</p>
            </details>
            </div>
        </section>
        <section class="qa-group" id="people" aria-labelledby="people-title">
            <div class="qa-group__head">
                <span class="tile__icon" aria-hidden="true">🤝</span>
                <h2 id="people-title">People</h2>
                <p>Buddies, messages, and what to do if someone bothers you.</p>
            </div>
            <div class="faq">
            <details>
                <summary>What are Walking Buddies?</summary>
                <p>When two people follow each other, they become Walking Buddies. Buddies can send each other walk invitations and Live Cheers.</p>
            </details>
            <details>
                <summary>Who can send me messages?</summary>
                <p>By default only your Walking Buddies. You can change it to “people I follow” or “nobody”, and mute a conversation.</p>
            </details>
            <details>
                <summary>Who sees my posts?</summary>
                <p>You choose for each post: everyone, your city, your followers, your Walking Buddies or only you. With “My city” it is also seen by people who declare the same city. We don’t check where anyone lives, so write what you would also say in a public square.</p>
            </details>
            <details>
                <summary>Can others see that I reacted?</summary>
                <p>Yes. Whoever sees the post can also see who reacted. In questions with votes, on the other hand, nobody sees what you chose.</p>
            </details>
            <details>
                <summary>How do I mention someone in a post or a comment?</summary>
                <p>Type @ and the first letters of their name, then pick them from the list. You can mention your Walking Buddies, members of a club you are both in, and people already writing in the conversation.</p>
            </details>
            <details>
                <summary>What is a group walk’s recap?</summary>
                <p>One post shared by those who came. On the first day it is the organiser’s to make, after that anyone who came can. Your name shows only if you say yes, a photo goes in only if the person who uploaded it chooses it, and the meeting point never shows.</p>
            </details>
            <details>
                <summary>Who can ask a question with votes?</summary>
                <p>Anyone who has organised a group walk that took place with at least one more person, and the staff of a Walking Club inside their club. Two to five answers, for one day, three days or a week.</p>
            </details>
            <details>
                <summary>Someone is bothering me. What can I do?</summary>
                <p>Block them, and they can no longer see your profile, posts or walks or send you anything. Use “Report” on the profile, post or message, and the moderation team will review it. In danger, call 112.</p>
            </details>
            </div>
        </section>
        <section class="qa-group" id="achievements" aria-labelledby="achievements-title">
            <div class="qa-group__head">
                <span class="tile__icon" aria-hidden="true">🏅</span>
                <h2 id="achievements-title">Achievements and points</h2>
                <p>Badges, tiers and what shows on your profile.</p>
            </div>
            <div class="faq">
            <details>
                <summary>How do I earn achievements?</summary>
                <p>By walking: walks, group walks, routes, tours and buddies. Many have tiers, Bronze, Silver and Gold. Some are secret and only show once you unlock them. They are all under Profile → “Achievements and points”.</p>
            </details>
            <details>
                <summary>Who sees my achievements and points?</summary>
                <p>Your achievements are seen by anyone who can see your profile. Nobody else sees your points, except the month’s points if you join the city ranking.</p>
            </details>
            <details>
                <summary>What is the city ranking?</summary>
                <p>Each city’s page at cityrova.gr shows the 20 walkers with the most kilometres this month, and an all-time ranking. You are in only if you want to be, from the app: Discover → 🏆 Ranking. You appear under a pseudonym you pick, with the month’s kilometres, walks and points. Your name, profile and routes never show. The ranking appears once at least 5 walkers of the city have joined. Each month’s top three get the “City ambassador” badge. Leave whenever you like, from the same place.</p>
            </details>
            <details>
                <summary>What is the battle of the cities?</summary>
                <p>Cities play against each other: the page cityrova.gr/explore/ranking shows which city walked the most kilometres this month, and which walked the most per walker, so a small city can beat a big one. The checked walks of everyone walking in each city count, only as totals: no walker is shown on their own and there is nothing to join. A city takes part once at least 5 people have walked there this month. A new round starts on the 1st of every month. In the app, find it in Discover, on the 🏆 Ranking card.</p>
                <p>When your city closes in on the one above it, the app tells you with a notification, at most once every three days and only if you walked in the last month. You can turn it off in Settings.</p>
            </details>
            <details>
                <summary>What is the mission of the day?</summary>
                <p>On the walk screen, tap “🎲 Give me a mission” for a small challenge for today: 2 kilometres, half an hour, streets you have never walked, a new place card, a Moment, a loop that ends where it began, or a spot 1 kilometre away. If you don’t like it, you can change it once. The first walk that finishes after it and meets it completes it, for 15 points. There is a new one every day.</p>
            </details>
            <details>
                <summary>What are treasure chests?</summary>
                <p>Each day, as soon as you start your first walk, 3 chests appear around you on the walk map, usually at landmarks you haven't walked by yet. Get close to one during the walk and it opens by itself: points, and if it's a shop's chest (🎁), a coupon. The walk screen tells you how far the nearest one is. New ones tomorrow.</p>
            </details>
            <details>
                <summary>How do I use a coupon?</summary>
                <p>Coupons are gifts and discounts from shops in your city that partner with CITYROVA. You find them in chests and with some achievements (the ones marked 🎁). They're on the walk screen, under "🎟️ My coupons". At the counter, open the coupon: the shop scans the QR or types the code. Each coupon is used once, before it expires, and each shop sets how many you can get (usually one a month). The shop doesn't see your name or your walks. Own a shop? See <a href="<?= e(url('/partners')) ?>">For businesses</a>.</p>
            </details>
            <details>
                <summary>How do I race my past self?</summary>
                <p>Before you start, tap “👻 Race your past self” and pick one of your past walks. As you walk, the screen shows how far ahead or behind its pace you are, and the voice coach tells you. At the end you find out who won. The race lasts one walk and stays on your phone.</p>
            </details>
            <details>
                <summary>How do I ask my friends for a walk right now?</summary>
                <p>On the home screen, tap “Walk with me?” and pick a ready invitation, such as “🚶 Walk now? Who’s coming?” or “☕ Coffee and a walk?”. It goes at once to all your Walking Buddies, for your city, and lasts an hour. You can also write your own. Your friends answer “I’m in!”, “Maybe” or “⏱️ In 15′”, and whoever is coming agrees the details in the invitation’s chat. No spot on a map is ever shown, only the city.</p>
            </details>
            <details>
                <summary>What is “My month”?</summary>
                <p>In Profile → 📅 My month you see your kilometres, walks, the days you walked, your longest walk, new achievements and, if you are in the city ranking, where you stand. You can go back to earlier months. Only you see this page. “Share your month” makes a card for stories with the numbers, never your route. At the start of each month you get a notification with the month just gone. Turn it off in Settings.</p>
            </details>
            <details>
                <summary>What are squads?</summary>
                <p>A squad is 2 to 5 Walking Buddies with one shared distance goal every week (Monday to Sunday). You hit it when you reach the kilometres all together and everyone walks at least once; someone who joins mid-week helps but is not waited for. Every week you make it, your streak 🔥 grows and those who walked get 15 points. One week a month can go without the goal and the streak is not lost. A 👋 “Coming?” reminds someone who has not walked yet. Members see only the week’s kilometres and whether each one walked, never routes, places or times. Find them in Profile → 👯 My squads.</p>
            </details>
            <details>
                <summary>How does the weekly bingo work?</summary>
                <p>Every Monday a new 3×3 card comes out, the same for everyone: a walk in the centre and small missions around it, like a morning walk, 3 cheers, a Moment or a neighbourhood you have never walked. Squares fill in by themselves from what you do in the app. Each line, across, down or diagonal, gives 10 points and a full card 50 plus the season’s stamp. Your Walking Buddies see only how many squares and lines you have, never which ones, and you can turn that off on the bingo screen.</p>
            </details>
            <details>
                <summary>What are the fog and the neighbourhoods?</summary>
                <p>In “Explore the city” your city is covered in fog, and every walk clears it from the streets you walk, in hexagons of about 70 metres. You see how much of the city and of each neighbourhood you have explored, and a walk with 25 new hexagons gives 5 points. Your fog is private: only you see where you walked.</p>
                <p>If you are in the city ranking, you also compete for neighbourhoods: whoever walks a neighbourhood most in the month holds it (each hexagon counts once per walk, with at least 15). At the end of the month each neighbourhood you hold gives 20 points. Others see only your pseudonym and how much you walked there, never your routes, and privacy zones never count. Neighbourhood names come from OpenStreetMap.</p>
            </details>
            <details>
                <summary>What are place cards?</summary>
                <p>Every sight in your city, a castle, a museum, a church, a fountain, a square, is a card. Walk within about 100 metres of it and the card goes into your album with the date you unlocked it. Locked ones show as ❔ on the fog map, so you know where to go. Rare cards (★) have a Wikipedia article, and its summary is their story.</p>
                <p>A new card gives 3 points, a rare one 10. Unlock every card of a neighbourhood and you get the “A whole neighbourhood” achievement. The album is private: others see only your achievements, if you show them. Sights come from OpenStreetMap and stories from Wikipedia.</p>
            </details>
            <details>
                <summary>How does the voice coach work?</summary>
                <p>On the walk screen tap “🔊 Voice coach” and switch it on. It tells you your distance, time and average pace every kilometre, every half kilometre or every 5 or 10 minutes, and also when the walk is paused, resumed and finished. If you like, it also tells you when you get near a locked place card, without giving away which one.</p>
                <p>It talks with the screen off, in the app’s language, turning your music down a little while it speaks. Your phone itself makes the voice, so it works offline too. If you hear nothing, check the volume and that your phone has an English voice installed (Settings → Text-to-speech).</p>
            </details>
            <details>
                <summary>Can I choose which show first?</summary>
                <p>Yes. Tap an achievement you have unlocked, then “Pin”. Up to 3 pinned achievements show first on your profile.</p>
            </details>
            </div>
        </section>
        <section class="qa-group" id="account" aria-labelledby="account-title">
            <div class="qa-group__head">
                <span class="tile__icon" aria-hidden="true">⚙️</span>
                <h2 id="account-title">Your account</h2>
                <p>Your city, your data and deleting your account.</p>
            </div>
            <div class="faq">
            <details>
                <summary>How do I change my city?</summary>
                <p>In the app, open your profile, edit it, and choose another country and city.</p>
            </details>
            <details>
                <summary>Can I get a copy of my data?</summary>
                <p>Yes. Ask for it in the app’s Safety Center, and you get a file with your data.</p>
            </details>
            <details>
                <summary>How do I delete my account?</summary>
                <p>From the Safety Center in the app, or on the <a href="<?= e(url('/account-deletion')) ?>">Delete account</a> page.</p>
            </details>
            </div>
        </section>
        <div class="mail-card">
            <p class="sticker sticker--pink mail-card__sticker" aria-hidden="true">🙋 Ask us</p>
            <span class="mail-card__icon" aria-hidden="true">✉️</span>
            <div>
                <h2>Still stuck?</h2>
                <p>Write to us at <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a> and tell us what happened. We answer in English and Greek.</p>
            </div>
        </div>
    </div>
</section>
