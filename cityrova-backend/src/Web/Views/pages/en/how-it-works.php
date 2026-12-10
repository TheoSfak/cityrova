<?php require __DIR__ . '/../../site/_home_media.php'; ?>
<section class="panel panel--lemon page-hero" aria-labelledby="page-title">
    <div class="panel__inner split">
        <div>
            <h1 id="page-title">How CITYROVA works</h1>
            <p class="lede">CITYROVA is the social network for people who walk. You invite your buddies for a walk, record it, keep the moments, and find group walks and clubs in your city, anywhere in Europe.</p>
            <ul class="page-hero__stickers" aria-label="In short">
                <li class="sticker">🌍 1,100+ cities</li>
                <li class="sticker sticker--pink">🔒 Private by default</li>
                <li class="sticker sticker--mint">💸 Free</li>
            </ul>
        </div>
        <div class="page-hero__stage">
            <div class="collage">
                <figure class="snap"><?= $photo('5560606', 'Five friends in bright clothes walk together down a city street.', false, '(max-width: 900px) 92vw, 600px') ?></figure>
                <figure class="phone"><?= $screen('1_feed', 'The CITYROVA feed: an “Up for a walk?” invitation and a friend who is walking right now.', false) ?></figure>
                <p class="sticker sticker--lemon sticker--a" aria-hidden="true">🚶 7 stops, one walk</p>
            </div>
        </div>
    </div>
</section>

<section class="panel panel--mint" aria-labelledby="route-title">
    <div class="panel__inner">
        <div class="section-head section-head--center">
            <h2 id="route-title">Follow the route.</h2>
            <p class="lede">Every stop is one thing you do in the app, from signing up to your first achievement.</p>
        </div>
        <p class="route-start"><span class="sticker sticker--lemon">📍 Start here</span></p>
        <ol class="route-steps">
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Pick your country and your city</h3>
                    <p>When you sign up, you choose your country and then your city. CITYROVA works in the countries of the EU and the EEA, in Switzerland and in the United Kingdom, in more than 1,100 cities.</p>
                    <p>Your city decides what you see first: group walks, clubs, the city map and featured routes. You can change it at any time in your profile.</p>
                </div>
                <div class="route-step__media">
                    <figure class="phone"><?= $screen('3_discover', 'Discover: the group walks and Walking Clubs in your city.') ?></figure>
                    <p class="sticker sticker--lemon" aria-hidden="true">🏙️ Your city first</p>
                </div>
            </li>
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Find your Walking Buddies</h3>
                    <p>Look for friends by name or @username and follow them. When you follow each other, you become Walking Buddies.</p>
                    <p>Buddies can send each other walk invitations and Live Cheers, and you decide who can send you messages.</p>
                </div>
                <div class="route-step__media route-step__media--wide">
                    <figure class="snap"><?= $photo('6147393', 'Three friends with coffee cups chat as they walk through a park.') ?></figure>
                    <p class="sticker sticker--pink" aria-hidden="true">🤝 Buddies!</p>
                </div>
            </li>
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Ask “Up for a walk?”</h3>
                    <p>Say where and when, and the invitation goes to your buddies. They answer “I’m in!” or “Maybe”, and you sort out the details in a short chat.</p>
                    <p>If a friend is already out walking, tap “I’m coming too” and message them. They can ask with one tap: “Bring me a coffee!”</p>
                    <p>The invitation expires on its own, so it never hangs around.</p>
                </div>
                <div class="route-step__media">
                    <figure class="phone"><?= $screen('8_ping', 'Writing an “Up for a walk?” invitation: what’s the plan, the area and for how long it stays open.') ?></figure>
                    <p class="sticker sticker--pink" aria-hidden="true">“I’m in!”</p>
                </div>
            </li>
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Walk and record</h3>
                    <p>Tap “Walk”, and GPS records the distance, time, pace and your route. Your buddies see that you are walking, not where you are, and can send you Live Cheers.</p>
                    <p>If you want someone to follow you home on an evening walk, you can share your live location for that walk only, with the buddies you pick.</p>
                    <p>While you walk, the walk map shows your line and the cards around you, and the voice coach tells you how you are doing, even with the screen off. Only walking counts: stretches in a vehicle or on a bike are cut.</p>
                </div>
                <div class="route-step__media">
                    <figure class="phone"><?= $screen('5_walk', 'A recorded walk: the route, the distance, the time and the pace. The grey ends are seen only by you.') ?></figure>
                    <p class="sticker sticker--mint" aria-hidden="true">👏 Live Cheers</p>
                </div>
            </li>
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Keep the moment</h3>
                    <p>Add photos and short notes along the route, tag the people you walked with, and the walk becomes one shared post with a shared album.</p>
                    <p>The walk stays private until you press “Post to the feed”, and even then the start and end of the route are cut off. A Story Card puts your route, moments and crew in one picture for your stories.</p>
                </div>
                <div class="route-step__media route-step__media--wide">
                    <figure class="snap"><?= $photo('1072841', 'Four friends walk hand in hand along the beach at sunset.') ?></figure>
                    <p class="sticker sticker--lemon" aria-hidden="true">📸 Shared album</p>
                </div>
            </li>
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Meet more people</h3>
                    <ul class="mini-list">
                        <li><span aria-hidden="true">👟</span><p><strong>Group walks.</strong> Someone organises, everyone else just shows up. Every group walk has a time, a meeting point, a pace, a distance and a set number of places.</p></li>
                        <li><span aria-hidden="true">🏘️</span><p><strong>Walking Clubs.</strong> Neighbourhood and interest communities with their own feed and their own walks. Join one or <a href="<?= e(url('/organisers')) ?>">start your own</a>.</p></li>
                        <li><span aria-hidden="true">🗺️</span><p><strong>The city map.</strong> It shows which neighbourhoods fill up with walkers. Only areas where at least 5 people walked, 24 hours later, and never anyone’s route.</p></li>
                        <li><span aria-hidden="true">⭐</span><p><strong>Featured routes.</strong> Routes picked by the CITYROVA team, open to everyone on the <a href="<?= e(url('/explore')) ?>">Cities</a> page.</p></li>
                    </ul>
                </div>
                <div class="route-step__media">
                    <figure class="phone"><?= $screen('2_groupwalk', 'A group walk: the time, the meeting point, the pace, the distance and the places left.') ?></figure>
                    <p class="sticker sticker--pink" aria-hidden="true">11 of 20 going</p>
                </div>
            </li>
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Play your city</h3>
                    <ul class="mini-list">
                        <li><span aria-hidden="true">🌫️</span><p><strong>The fog.</strong> Your city starts covered, and every walk clears the streets you walked. Make a neighbourhood yours for the month. This map is private.</p></li>
                        <li><span aria-hidden="true">🃏</span><p><strong>Place cards.</strong> Every sight in your city is a card: walk near it and it goes into your album. Rare ones come with their story.</p></li>
                        <li><span aria-hidden="true">🎯</span><p><strong>The weekly bingo.</strong> Every Monday a new 3×3 card of small missions, the same for everyone.</p></li>
                        <li><span aria-hidden="true">🛡️</span><p><strong>Squads.</strong> A small crew with a shared weekly goal in kilometres that you reach together.</p></li>
                    </ul>
                </div>
                <div class="route-step__media">
                    <figure class="phone"><?= $screen('4_map', 'The city map in the app.') ?></figure>
                    <p class="sticker sticker--lemon" aria-hidden="true">★ Rare card!</p>
                </div>
            </li>
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Points, achievements and challenges</h3>
                    <p>You earn points for the walking you do, alone or together. You unlock achievements, such as your first group walk, and you can take part in challenges in your city.</p>
                </div>
                <div class="route-step__media">
                    <figure class="phone"><?= $screen('7_points', 'Achievements and points: your points and the achievements you have unlocked.') ?></figure>
                    <p class="sticker sticker--lemon" aria-hidden="true">🏅 Unlocked!</p>
                </div>
            </li>
        </ol>
        <p class="route-finish"><span class="sticker sticker--pink">🏁 That’s it. See you out there!</span></p>
    </div>
</section>

<section class="panel panel--ink" aria-labelledby="privacy-title">
    <div class="panel__inner split">
        <div>
            <h2 id="privacy-title">Your privacy comes first.</h2>
            <p class="lede">A walking app knows where you walk. So we built CITYROVA to keep that to yourself.</p>
            <ul class="check-list">
                <li><strong>Your profile is private by default.</strong> You approve who follows you.</li>
                <li><strong>Nobody sees where you are.</strong> Your buddies see that you are walking, not where.</li>
                <li><strong>Your routes are yours</strong> until you choose to share them, and the start and end are always cut off.</li>
            </ul>
            <p class="privacy-cta"><a class="sticker sticker--lemon" href="<?= e(url('/safety')) ?>">🛡️ See how in the Safety Center</a></p>
        </div>
        <div class="phone-pair">
            <p class="sticker sticker--pink sticker--a" aria-hidden="true">🔒 Only you decide</p>
            <figure class="phone"><?= $screen('10_safety', 'The Safety Center: privacy zones, muted and blocked people, your data and deleting your account.') ?></figure>
            <figure class="phone"><?= $screen('4_map', 'The city map: neighbourhoods coloured by how many people walk there, never anyone’s route.') ?></figure>
        </div>
    </div>
</section>
