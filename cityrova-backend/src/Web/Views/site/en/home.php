<?php
/** @var string $playUrl */
/** @var string $qrSvg */
require __DIR__ . '/../_home_media.php';
$playIcon = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 2.8v18.4c0 .5.5.8.9.6l10.4-9.8L4.9 2.2c-.4-.2-.9.1-.9.6Z" fill="currentColor"/><path d="m15.3 12 3 2.8 2.9-1.6c.7-.4.7-1.4 0-1.8L18.3 9.8 15.3 12Z" fill="#F2C230"/></svg>';
?>
<section class="panel panel--lemon hero" aria-labelledby="hero-title">
    <?= $trail() ?>
    <div class="panel__inner split">
        <div class="hero__copy">
            <h1 class="hero__ask" id="hero-title">Up for a walk?</h1>
            <p class="sticker sticker--pink hero__answer" aria-hidden="true">I’m in!</p>
            <p class="lede">
                CITYROVA is the social network for people who walk. Call your crew for a last-minute stroll,
                share your routes and moments, and find group walks in your neighbourhood.
            </p>
            <div class="get-app">
                <a class="play-button" href="<?= e($playUrl) ?>">
                    <?= $playIcon ?>
                    <span><small>Get it on</small> Google Play</span>
                </a>
                <?= \Cityrova\Core\View::partial('site/_open_web') ?>
                <figure class="get-app__qr">
                    <?= $qrSvg ?>
                    <figcaption>Scan with your phone to download it.</figcaption>
                </figure>
            </div>
            <p class="hero__note">For Android phones, in English and Greek. Adults 18+ only.</p>
        </div>

        <div class="hero__stage">
            <div class="collage">
                <figure class="snap"><?= $photo('5560293', 'Three friends in bright clothes look at their phones in front of a graffiti wall.', false, '(max-width: 900px) 92vw, 640px') ?></figure>
                <figure class="phone"><?= $screen('1_feed', 'The CITYROVA feed: an “Up for a walk?” invitation with the answers “I’m in!” and “Maybe”, and the weekly bingo.', false) ?></figure>
                <p class="sticker sticker--count" aria-hidden="true">3 friends said “I’m in!”</p>
                <p class="sticker sticker--lemon sticker--live" aria-hidden="true"><span class="live-dot"></span>Eleni is walking now</p>
            </div>
        </div>
    </div>
</section>

<div class="vibes">
    <div class="vibes__inner">
        <p class="vibes__label">Every moment of a walk has its vibe:</p>
        <ul class="vibes__list">
            <li>☕ Coffee walk</li>
            <li>🌅 Sunset</li>
            <li>🐕 With the dog</li>
            <li>📷 Photo hunt</li>
            <li>💬 Good talk</li>
            <li>🌊 Sea breeze</li>
            <li>🌃 City lights</li>
            <li>🌿 Nature</li>
        </ul>
    </div>
</div>

<section class="panel panel--plain walkthrough" aria-labelledby="walk-title">
    <div class="panel__inner split">
        <div class="walkthrough__photo">
            <figure class="snap snap--arch"><?= $photo('5588358', 'Two friends laugh as they look at a yellow phone together.') ?></figure>
            <p class="sticker sticker--mint" aria-hidden="true">👏 Bravo!</p>
        </div>
        <div>
            <h2 id="walk-title">From “shall we?” to the group photo.</h2>
            <p class="lede">No need to plan it days ahead. This is how a walk happens on CITYROVA:</p>
            <ol class="steps">
                <li>
                    <h3>You throw out the idea</h3>
                    <p>Tap “Up for a walk?”, say where and when, and the invitation goes to your Walking Buddies. It expires on its own, so it never hangs around.</p>
                </li>
                <li>
                    <h3>Your crew says “I’m in!”</h3>
                    <p>Your friends answer “I’m in!” or “Maybe”, and you sort out the details in a short chat. One tap: “Bring me a coffee!”</p>
                </li>
                <li>
                    <h3>You walk</h3>
                    <p>Tap “Walk” and GPS records the distance, time and route. Your buddies see that you are walking, not where, and send you Live Cheers: Bravo, Go on, Fire or Heart.</p>
                </li>
                <li>
                    <h3>You keep the moment</h3>
                    <p>Add photos and notes along the route, tag your crew, and the walk becomes one shared post with a shared album.</p>
                </li>
            </ol>
            <p class="buddies-note">
                <strong>Walking Buddies:</strong> when you follow each other, you become buddies. Then you can send each
                other walk invitations and Live Cheers. And you decide who can send you a message.
            </p>
        </div>
    </div>
</section>

<section class="panel panel--sea feature" aria-labelledby="groups-title">
    <?= $sideCurve('right') ?>
    <div class="panel__inner split">
        <div class="collage">
            <figure class="snap"><?= $photo('6147271', 'Three friends walk along a city pavement, one of them looking at his phone.') ?></figure>
            <figure class="phone phone--second"><?= $screen('6_club', 'A Walking Club page with its members and upcoming walks.') ?></figure>
            <figure class="phone"><?= $screen('2_groupwalk', 'A group walk in the app: time, places, duration, distance and the “Join” button.') ?></figure>
            <p class="sticker sticker--lemon" aria-hidden="true">11 of 20 places</p>
        </div>
        <div>
            <h2 id="groups-title">Want more company? There are group walks.</h2>
            <p class="lede">Someone organises, everyone else just shows up. It is the easiest way to meet people in your city.</p>
            <div class="feature__more">
                <div>
                    <h3>Group walks</h3>
                    <p>Every group walk has a time, a meeting point, a pace, a distance and a set number of places. Tap “Join” and, once you are approved, you are in the walk’s chat. Only the people going see the exact meeting point, and the chat closes 48 hours after the walk.</p>
                </div>
                <div>
                    <h3>Walking Clubs</h3>
                    <p>Neighbourhood and interest communities with their own feed and their own walks: the early-morning seafront crowd, the dog walkers, the sunset chasers. Join a club or start your own, open or private.</p>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="panel panel--plain feature" aria-labelledby="record-title">
    <?= $sideCurve('left') ?>
    <div class="panel__inner split split--flip">
        <div class="collage">
            <figure class="snap"><?= $photo('5896446', 'Two girls stop on the pavement to look at something on a phone.') ?></figure>
            <figure class="phone"><?= $screen('5_walk', 'A walk in the app: the route, distance, time and pace.') ?></figure>
            <p class="sticker sticker--pink" aria-hidden="true">🏅 First walk!</p>
        </div>
        <div>
            <h2 id="record-title">Every walk counts. And it stays yours.</h2>
            <p class="lede">
                GPS records the distance, time, pace and your route on the map. The walk stays private until you press
                “Post to the feed” yourself, and even then its start and end are cut off.
            </p>
            <div class="feature__more">
                <div>
                    <h3>Moments</h3>
                    <p>Photos and short notes pinned to the spot on the route where you took them, each with its own vibe.</p>
                </div>
                <div>
                    <h3>Story Card</h3>
                    <p>One picture with your route, your moments and your crew, in the right size for your stories.</p>
                </div>
                <div>
                    <h3>Voice coach and walk map</h3>
                    <p>It tells you distance, time and pace as you walk, even with the screen off, while the map shows your line. Only walking counts.</p>
                </div>
                <div>
                    <h3>Points, achievements, challenges</h3>
                    <p>Earn points for the walking you do, alone or together, unlock achievements such as your first group walk, and take part in challenges.</p>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="panel panel--blush feature" aria-labelledby="discover-title">
    <?= $sideCurve('right') ?>
    <div class="panel__inner split">
        <div class="collage">
            <figure class="snap"><?= $photo('5225107', 'A couple in a park point at something in the distance, phone in hand.') ?></figure>
            <figure class="phone phone--second"><?= $screen('3_discover', 'The Discover screen: people search and the next group walks.') ?></figure>
            <figure class="phone"><?= $screen('4_map', 'The city map, with hexagons showing where people walk.') ?></figure>
            <p class="sticker sticker--mint" aria-hidden="true">📍 Where to today?</p>
        </div>
        <div>
            <h2 id="discover-title">See where your city walks.</h2>
            <p class="lede">
                The city map shows the neighbourhoods that fill up with walkers, so you can find new places to explore.
                It shows only areas where at least 5 people walked, 24 hours late, and never anyone’s route.
            </p>
            <div class="feature__more">
                <div>
                    <h3>Discover</h3>
                    <p>The next group walks, your city’s Walking Clubs and featured routes, all in one place. You can also find friends by name or @username.</p>
                </div>
                <div>
                    <h3>Play your city</h3>
                    <p>Clear the fog from the streets you walk, collect cards for its sights, play the weekly bingo and reach a goal together in a squad.</p>
                </div>
                <div>
                    <h3>Take a look from here</h3>
                    <p>The map and the featured routes are open without the app too, on the <a href="<?= e(url('/explore')) ?>">Cities</a> page.</p>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="panel panel--ink privacy" aria-labelledby="privacy-title">
    <?= $sideCurve('left') ?>
    <div class="panel__inner split split--flip">
        <figure class="snap snap--round"><?= $photo('5560299', 'Two friends sit on a bench in a park, looking at their phones.') ?></figure>
        <div>
            <h2 id="privacy-title">Your location stays yours.</h2>
            <p class="lede">A walking app knows where you walk. That is why privacy is set up from the start, without you having to dig through settings.</p>
            <ul class="privacy-points">
                <li><strong>Nobody sees where you are now.</strong> There is no public live dot. Only on a walk where you turn it on, the buddies you pick see where you are, and sharing stops when the walk ends.</li>
                <li><strong>Your routes are private</strong> until you press “Post to the feed” yourself.</li>
                <li><strong>Your home does not show.</strong> The start and end of every route are cut automatically, and you can set privacy zones.</li>
                <li><strong>The city map is collective.</strong> Only areas with at least 5 people, 24 hours later, with no one’s route.</li>
                <li><strong>Photos are cleaned.</strong> We remove the hidden location data from every photo you upload.</li>
                <li><strong>You decide who sees you.</strong> Private profile, mute, block and report, all inside the app.</li>
            </ul>
            <p class="privacy__more"><a href="<?= e(url('/safety')) ?>">See how we protect you in the Safety Center</a></p>
        </div>
    </div>
</section>

<section class="panel panel--plain faq" aria-labelledby="faq-title">
    <div class="panel__inner faq__inner">
        <h2 id="faq-title">Before you download</h2>
        <details>
            <summary>Which phones does it work on?</summary>
            <p>Android phones with Android 8.0 or newer, from Google Play. On an iPhone, a tablet or a computer you use the same account at <a href="<?= e(url('/app')) ?>">cityrova.gr/app</a>, with everything except recording a walk.</p>
        </details>
        <details>
            <summary>Do I need to have a crew already?</summary>
            <p>No. You can record your walks on your own, join a group walk or a Walking Club and meet people there.</p>
        </details>
        <details>
            <summary>Who sees where I am?</summary>
            <p>Nobody, unless you turn it on during a walk, and then only the buddies you pick, until the walk ends. Location in the background is used only while you record a walk you started.</p>
        </details>
        <details>
            <summary>Who can sign up?</summary>
            <p>Adults only, 18 and over.</p>
        </details>
        <details>
            <summary>Which countries is it in?</summary>
            <p>All over Europe: the EU, Iceland, Liechtenstein, Norway, Switzerland and the UK, in more than 1,100 cities. You pick your country and then your city.</p>
        </details>
        <details>
            <summary>Which languages is it in?</summary>
            <p>English and Greek. The app starts in your phone’s language, and you can switch whenever you like.</p>
        </details>
        <details>
            <summary>How do I delete my account?</summary>
            <p>From the Safety Center in the app, or on the <a href="<?= e(url('/account-deletion')) ?>">Delete account</a> page. The Safety Center also lets you download a copy of your data.</p>
        </details>
    </div>
</section>

<section class="panel panel--pink download" id="download" aria-labelledby="download-title">
    <?= $trail() ?>
    <div class="panel__inner">
        <div class="download__grid">
            <div>
                <h2 id="download-title">Your next walk is looking for company.</h2>
                <p class="lede">Download CITYROVA, follow your friends and send your first “Up for a walk?”.</p>
                <a class="play-button" href="<?= e($playUrl) ?>">
                    <?= $playIcon ?>
                    <span><small>Get it on</small> Google Play</span>
                </a>
                <?= \Cityrova\Core\View::partial('site/_open_web') ?>
            </div>
            <figure class="download__qr">
                <?= $qrSvg ?>
                <figcaption>Open your phone’s camera and scan the code.</figcaption>
            </figure>
        </div>
    </div>
</section>
