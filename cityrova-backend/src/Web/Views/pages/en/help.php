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
                <li><a href="#people"><span aria-hidden="true">🤝</span> People</a></li>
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
                <p>Android phones with Android 8.0 or newer, from Google Play. There is no iPhone app yet.</p>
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
                <summary>Who sees my walks?</summary>
                <p>Nobody, until you press “Post to the feed”. Even then, the start and end of the route are cut off, and the parts inside your privacy zones are never shown.</p>
            </details>
            <details>
                <summary>Who sees where I am right now?</summary>
                <p>Nobody, unless you turn on live location during a walk. Then only the buddies you pick see you, and sharing stops when the walk ends.</p>
            </details>
            <details>
                <summary>How do I join a group walk?</summary>
                <p>Find it in Discover, open it and tap “Join”. If the organiser approves requests, you are in once they accept. Then you see the exact meeting point and the walk’s chat.</p>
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
                <summary>Someone is bothering me. What can I do?</summary>
                <p>Block them, and they can no longer see your profile, posts or walks or send you anything. Use “Report” on the profile, post or message, and the moderation team will review it. In danger, call 112.</p>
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
