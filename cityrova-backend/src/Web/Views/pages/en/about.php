<?php
require __DIR__ . '/../../site/_home_media.php';
$support = config('app.support_email');
?>
<section class="panel panel--pink page-hero" aria-labelledby="page-title">
    <div class="panel__inner split">
        <div>
            <h1 id="page-title">About CITYROVA</h1>
            <p class="lede">We believe a walk is better with company. CITYROVA makes it easy to say “shall we?” and to find people who walk in your city.</p>
        </div>
        <div class="about-mark">
            <div class="about-mark__tile"><?= brand_mark('light', 'about-mark__svg') ?></div>
            <p class="sticker sticker--lemon about-mark__word about-mark__word--1" aria-hidden="true">🚶 Walk.</p>
            <p class="sticker about-mark__word about-mark__word--2" aria-hidden="true">🔎 Discover.</p>
            <p class="sticker sticker--mint about-mark__word about-mark__word--3" aria-hidden="true">🤝 Connect.</p>
            <p class="about-mark__caption">Our logo: two paths from two homes that meet and become one walk.</p>
        </div>
    </div>
</section>

<section class="panel panel--sky" aria-labelledby="why-title">
    <div class="panel__inner split">
        <div class="collage collage--solo">
            <figure class="snap"><?= $photo('28134946', 'Four friends walk by the sea in the golden evening light, under a tall cliff.') ?></figure>
            <figure class="snap snap--round snap--mini"><?= $photo('8972326', 'An older couple walk arm in arm, chatting along a city pavement.', true, '240px') ?></figure>
            <p class="sticker sticker--pink sticker--a" aria-hidden="true">Shall we?</p>
        </div>
        <div>
            <h2 id="why-title">Why we made it.</h2>
            <p class="lede">Walking is the simplest way to get out, clear your head and see your city.</p>
            <p>Fitness apps count steps and kilometres. We wanted an app about the people you walk with: a last-minute stroll with friends, a group walk with neighbours, a club that walks by the sea every morning.</p>
        </div>
    </div>
</section>

<section class="panel panel--lemon" aria-labelledby="care-title">
    <div class="panel__inner">
        <div class="section-head">
            <h2 id="care-title">What we care about.</h2>
        </div>
        <ul class="tiles tiles--two">
            <li class="tile"><span class="tile__icon" aria-hidden="true">🔒</span><h3>Privacy from the start</h3><p>A walking app knows where you walk, so your location stays yours. Your profile is private by default, your routes are private until you share them, and nobody sees where you are now.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🧑‍🤝‍🧑</span><h3>Real people, real places</h3><p>CITYROVA is for adults who want to walk together, not to scroll alone.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🙅</span><h3>Your data is not for sale</h3><p>We do not sell personal data and do not use it for targeted advertising.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🌍</span><h3>All of Europe</h3><p>More than 1,100 cities in the EU, the EEA, Switzerland and the United Kingdom, in English and Greek.</p></li>
        </ul>
    </div>
</section>

<section class="panel panel--mint" id="contact" aria-labelledby="contact-title">
    <div class="panel__inner">
        <div class="mail-card">
            <p class="sticker sticker--pink mail-card__sticker" aria-hidden="true">👋 Say hi</p>
            <span class="mail-card__icon" aria-hidden="true">✉️</span>
            <div>
                <h2 id="contact-title">Contact</h2>
                <p>For questions, ideas, partnerships, the press, or to add your city, write to us at <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>. For urgent safety matters, use the same address and see the <a href="<?= e(url('/safety')) ?>">Safety Center</a>.</p>
                <p class="mail-card__legal">CITYROVA is run by <?= e(config('app.legal_entity')) ?>. Read our <a href="<?= e(url('/privacy')) ?>">Privacy Policy</a> and <a href="<?= e(url('/terms')) ?>">Terms of Use</a>.</p>
            </div>
        </div>
    </div>
</section>
