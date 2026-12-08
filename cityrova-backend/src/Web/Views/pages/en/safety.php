<?php
require __DIR__ . '/../../site/_home_media.php';
$support = config('app.support_email');
?>
<section class="panel panel--ink page-hero" aria-labelledby="page-title">
    <div class="panel__inner split">
        <div>
            <h1 id="page-title">Safety Center</h1>
            <p class="lede">We walk together, safely. Here are the tools that protect you in CITYROVA and some simple advice for meeting new people.</p>
            <div class="sos">
                <strong>112</strong>
                <p>In danger, call 112, the emergency number all over Europe.</p>
            </div>
        </div>
        <div class="phone-pair">
            <figure class="phone"><?= $screen('10_safety', 'The Safety Center in the app: a privacy zone around home, muted and blocked people.', false) ?></figure>
            <figure class="phone"><?= $screen('5_walk', 'A recorded walk: the grey ends of the route are seen only by you, the pink part can be shared.', false) ?></figure>
            <p class="sticker sticker--lemon sticker--a" aria-hidden="true">🏠 Privacy zones</p>
            <p class="sticker sticker--pink sticker--b" aria-hidden="true">✂️ Ends cut off</p>
        </div>
    </div>
</section>

<section class="panel panel--mint" aria-labelledby="location-title">
    <div class="panel__inner">
        <div class="section-head">
            <h2 id="location-title">Your location stays yours.</h2>
        </div>
        <ul class="tiles tiles--two">
            <li class="tile"><span class="tile__icon" aria-hidden="true">🏠</span><h3>Privacy zones</h3><p>Set your home, your work or any other place. The parts of a route inside these zones are never shown to anyone.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">✂️</span><h3>Hidden start and end</h3><p>On every shared route the start and end are cut automatically.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">📍</span><h3>No live dot unless you want one</h3><p>Your buddies only see that you are walking. If you want someone to “walk you home”, for example on an evening walk, turn on live location sharing for that walk and choose which buddies see you. It stops with one tap and ends by itself when the walk ends. Inside your privacy zones you do not show.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🧼</span><h3>Clean photos</h3><p>We remove GPS coordinates and other metadata from every photo.</p></li>
        </ul>
    </div>
</section>

<section class="panel panel--blush" aria-labelledby="people-title">
    <div class="panel__inner">
        <div class="section-head">
            <h2 id="people-title">Who sees you and who talks to you.</h2>
            <p class="sticker sticker--lemon section-head__sticker" aria-hidden="true">🔒 Private by default</p>
        </div>
        <ul class="tiles">
            <li class="tile"><span class="tile__icon" aria-hidden="true">🙈</span><h3>Private profile</h3><p>Your profile is private by default. You approve who follows you.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">⛔</span><h3>Blocking</h3><p>When you block someone, they cannot see your profile, posts or walks and cannot send you messages or invitations. A block overrides every other relationship.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">💬</span><h3>Who messages you</h3><p>By default only your Walking Buddies. You can change this to “people I follow” or “nobody”, and mute a conversation.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🔕</span><h3>Muting</h3><p>Hide someone from your feed without them knowing.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🚩</span><h3>Reporting</h3><p>In the app, report a profile, post, club, group walk, route, challenge or message with its “Report” button (on posts, in the “⋯” menu). The moderation team reviews every report.</p></li>
        </ul>
    </div>
</section>

<section class="panel panel--lemon" aria-labelledby="meet-title">
    <div class="panel__inner split">
        <div class="collage collage--solo">
            <figure class="snap"><?= $photo('1615815', 'People cross a busy, colourful city square in daylight.') ?></figure>
            <p class="sticker sticker--pink sticker--a" aria-hidden="true">👋 Nice to meet you!</p>
        </div>
        <div>
            <h2 id="meet-title">When you meet new people.</h2>
            <p class="lede">Before your first group walk with strangers, the app will remind you of these points.</p>
            <ul class="check-list">
                <li>Meet in a public, busy place. A group walk’s meeting point cannot be a home.</li>
                <li>Tell someone close to you where you will be and when you will be back.</li>
                <li>Don’t share your address, phone number or financial details.</li>
                <li>Trust your instincts. You can leave a walk at any time.</li>
                <li>In danger, call <strong>112</strong>.</li>
            </ul>
        </div>
    </div>
</section>

<section class="panel panel--mint" aria-labelledby="data-title">
    <div class="panel__inner">
        <div class="section-head">
            <h2 id="data-title">Your data.</h2>
        </div>
        <ul class="tiles tiles--two">
            <li class="tile"><span class="tile__icon" aria-hidden="true">📦</span><h3>Data export</h3><p>Ask for a copy of your data in the app.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🗑️</span><h3>Account deletion</h3><p>In the app or on the <a href="<?= e(url('/account-deletion')) ?>">Delete account</a> page.</p></li>
        </ul>
        <div class="mail-card mail-card--after">
            <p class="sticker sticker--pink mail-card__sticker" aria-hidden="true">🛟 We are here</p>
            <span class="mail-card__icon" aria-hidden="true">✉️</span>
            <div>
                <h2>Contact</h2>
                <p>For urgent safety matters write to <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>.</p>
            </div>
        </div>
    </div>
</section>
