<?php
require __DIR__ . '/../../site/_home_media.php';
$support = config('app.support_email');
?>
<section class="panel panel--blush page-hero" aria-labelledby="page-title">
    <div class="panel__inner split">
        <div>
            <h1 id="page-title">For organisers</h1>
            <p class="lede">Do you lead walks, run a walking group or want to get your neighbourhood moving? CITYROVA gives you the tools to organise group walks and build a community, for free.</p>
            <ul class="page-hero__stickers" aria-label="In short">
                <li class="sticker sticker--lemon">📣 Anyone can organise</li>
                <li class="sticker">🏘️ Walking Clubs</li>
                <li class="sticker sticker--mint">💸 Free</li>
            </ul>
        </div>
        <div class="page-hero__stage">
            <div class="collage">
                <figure class="snap"><?= $photo('8121793', 'Four friends with coffee cups walk along a park path.', false, '(max-width: 900px) 92vw, 600px') ?></figure>
                <figure class="phone"><?= $screen('9_newwalk', 'Organising a new group walk: the title, a description, when, how long and how far.', false) ?></figure>
                <p class="sticker sticker--pink sticker--a" aria-hidden="true">You lead, they show up</p>
            </div>
        </div>
    </div>
</section>

<section class="panel panel--sky" aria-labelledby="who-title">
    <div class="panel__inner">
        <div class="section-head">
            <h2 id="who-title">Who it is for.</h2>
            <p class="sticker sticker--pink section-head__sticker" aria-hidden="true">🫶 Groups big and small</p>
        </div>
        <ul class="tiles">
            <li class="tile tile--photo"><figure class="tile__photo"><?= $photo('32846940', 'Four women walk their dogs along a park path.', true, '(max-width: 600px) 92vw, 420px') ?></figure><span class="tile__icon" aria-hidden="true">🫶</span><h3>Friends and neighbours</h3><p>People who want to bring friends and neighbours together for regular walks.</p></li>
            <li class="tile tile--photo"><figure class="tile__photo"><?= $photo('18999129', 'A group strolls along a tree-lined path in a city park.', true, '(max-width: 600px) 92vw, 420px') ?></figure><span class="tile__icon" aria-hidden="true">🥾</span><h3>Walking groups</h3><p>Walking, hiking and running groups that need one place for their walks and their members.</p></li>
            <li class="tile tile--photo"><figure class="tile__photo"><?= $photo('6126480', 'Visitors walk up a cobbled street in an old town.', true, '(max-width: 600px) 92vw, 420px') ?></figure><span class="tile__icon" aria-hidden="true">🏛️</span><h3>Organisations</h3><p>Guides, associations, schools, municipalities and local businesses that organise walks in their city.</p></li>
        </ul>
    </div>
</section>

<section class="panel panel--lemon" aria-labelledby="walks-title">
    <div class="panel__inner split">
        <div>
            <h2 id="walks-title">Group walks, your way.</h2>
            <p class="lede">Anyone with a CITYROVA account can organise a group walk. You set the rules on one short form.</p>
            <ul class="numbers">
                <li><strong>15′–90 days</strong><span>how far ahead you can plan it</span></li>
                <li><strong>2–200</strong><span>places, or no limit</span></li>
                <li><strong>4</strong><span>ways to choose who sees it</span></li>
                <li><strong>48 h</strong><span>the group chat stays open after the walk</span></li>
            </ul>
        </div>
        <figure class="ticket">
            <figcaption class="ticket__head"><strong>Your group walk</strong><span>What you decide</span></figcaption>
            <dl>
                <div><dt aria-hidden="true">📍</dt><dd>When and where</dd><dd>The date and time, from 15 minutes to 90 days ahead, and a public meeting point. A meeting point cannot be a home.</dd></div>
                <div><dt aria-hidden="true">👟</dt><dd>Pace and distance</dd><dd>So people know what to expect.</dd></div>
                <div><dt aria-hidden="true">🎟️</dt><dd>Places</dd><dd>From 2 to 200 people, or no limit.</dd></div>
                <div><dt aria-hidden="true">👀</dt><dd>Who can see it</dd><dd>Everyone, only your buddies, only the people you invite, or only your club.</dd></div>
                <div><dt aria-hidden="true">✅</dt><dd>Approval</dd><dd>People can join right away, or you approve each request.</dd></div>
            </dl>
        </figure>
    </div>
</section>

<section class="panel panel--mint" aria-labelledby="day-title">
    <div class="panel__inner split split--flip">
        <div>
            <h2 id="day-title">On the day, it runs itself.</h2>
            <ul class="check-list">
                <li><strong>A private meeting point.</strong> Only the people going see the exact spot.</li>
                <li><strong>A reminder</strong> goes to everyone going before the walk.</li>
                <li><strong>A group chat</strong> for the details. It closes 48 hours after the walk.</li>
                <li><strong>A shared album.</strong> After the walk, everyone can add their photos.</li>
            </ul>
        </div>
        <div class="phone-pair">
            <figure class="phone"><?= $screen('2_groupwalk', 'A group walk: the time, the meeting point, the pace, the distance and the places left.') ?></figure>
            <figure class="phone"><?= $screen('3_discover', 'Discover: where people in your city find group walks and Walking Clubs.') ?></figure>
            <p class="sticker sticker--pink sticker--a" aria-hidden="true">🙋 I’m going!</p>
        </div>
    </div>
</section>

<section class="panel panel--sea" aria-labelledby="clubs-title">
    <div class="panel__inner split">
        <div class="phone-pair">
            <figure class="phone"><?= $screen('6_club', 'A Walking Club: its feed, its members and its walks.') ?></figure>
            <figure class="phone"><?= $screen('1_feed', 'The feed, where club walks and posts show up for the members.') ?></figure>
        </div>
        <div>
            <h2 id="clubs-title">Start a Walking Club.</h2>
            <p class="lede">A Walking Club is a community with its own feed, its own members and its own walks.</p>
            <ul class="check-list">
                <li><strong>Open or private.</strong> In an open club anyone can join. In a private club people ask to join, and only members see the posts and the members.</li>
                <li><strong>Roles.</strong> Admins run the club and can name moderators. Moderators approve requests and remove members who break the rules.</li>
                <li><strong>Club walks.</strong> Organise walks that only your members see.</li>
            </ul>
        </div>
    </div>
</section>

<section class="panel panel--blush" aria-label="Safety, featured routes and challenges">
    <div class="panel__inner">
        <ul class="tiles tiles--two">
            <li class="tile"><span class="tile__icon" aria-hidden="true">🛡️</span><h3>Safety for everyone</h3><p>Before their first group walk with strangers, people get simple safety advice. Anyone can report a walk, a club or a message, and the moderation team reviews every report. Read the <a href="<?= e(url('/safety')) ?>">Safety Center</a>.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">⭐</span><h3>Featured routes and challenges</h3><p>The CITYROVA team picks featured routes and runs challenges in cities. Do you know a route your city should walk, or want to run a challenge with us? Write to us at <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>.</p></li>
        </ul>
    </div>
</section>
