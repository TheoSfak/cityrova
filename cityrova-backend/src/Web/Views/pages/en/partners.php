<?php
/** @var ?string $flash @var array $errors @var array $old */
$support = config('app.support_email');
$entity = (string) config('app.legal_entity', 'CITYROVA');
$o = static fn (string $k): string => e((string) ($old[$k] ?? ''));
$bad = static fn (string $k): string => isset($errors[$k]) ? ' field--invalid' : '';
$categories = ['cafe' => 'Café', 'food' => 'Food', 'bakery' => 'Bakery', 'sweets' => 'Sweets', 'bar' => 'Bar', 'shop' => 'Shop', 'sport' => 'Sport', 'beauty' => 'Beauty', 'culture' => 'Culture', 'other' => 'Something else'];
?>
<section class="panel panel--lemon page-hero" aria-labelledby="page-title">
    <div class="panel__inner split">
        <div>
            <h1 id="page-title">For shops and local businesses</h1>
            <p class="lede">Every day, the people walking with CITYROVA hunt for their city's treasure chests. Put a chest at your shop, with a real gift or discount inside, and bring them to your door.</p>
            <ul class="page-hero__stickers" aria-label="In short">
                <li class="sticker sticker--pink">🎁 Chests at your shop</li>
                <li class="sticker">🏅 Gifts for achievements</li>
                <li class="sticker sticker--mint">🎉 Free to start</li>
            </ul>
        </div>
        <div class="page-hero__stage">
            <figure class="ticket">
                <figcaption class="ticket__head"><strong>🎁 You found a chest!</strong><span>The neighbourhood café</span></figcaption>
                <dl>
                    <div><dt aria-hidden="true">☕</dt><dd>-20% on all coffees</dd><dd>Good for 7 days. Show the coupon at the counter.</dd></div>
                    <div><dt aria-hidden="true">🔳</dt><dd>K7MP2XQA</dd><dd>A code and a QR, used once.</dd></div>
                </dl>
            </figure>
        </div>
    </div>
</section>

<section class="panel panel--sky" aria-labelledby="how-title">
    <div class="panel__inner">
        <div class="section-head">
            <h2 id="how-title">How it works.</h2>
            <p class="sticker sticker--pink section-head__sticker" aria-hidden="true">👟 They walk, they find, they come in</p>
        </div>
        <ul class="tiles">
            <li class="tile"><span class="tile__icon" aria-hidden="true">🗺️</span><h3>1. A chest at your door</h3><p>When someone's walk passes your street (within 250 m of the shop), a chest with your shop's name appears on their map. To open it, they have to come right to your door.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🎟️</span><h3>2. A coupon, used once</h3><p>Inside is your gift: a coupon with a code and a QR, good for as many days as you choose. You choose how many coupons one customer can get: say one a month, one a week, or once for the whole offer.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">✅</span><h3>3. Redeemed at the counter</h3><p>Scan the QR with your phone's camera and see at once, in big letters and colour: <strong>valid</strong>, <strong>already used</strong>, <strong>expired</strong> or <strong>another shop's</strong>. If it's valid, one tap and you're done. No app and no card machine needed.</p></li>
        </ul>
    </div>
</section>

<section class="panel panel--mint" aria-labelledby="you-title">
    <div class="panel__inner split">
        <div>
            <h2 id="you-title">You decide.</h2>
            <p class="lede">We email you the link to your shop's page. There you can also set a password, to sign in with your email from any phone or computer. There you make your own offers, whenever you like.</p>
            <ul class="check-list">
                <li><strong>What you give:</strong> a discount, a gift, or something just for walkers.</li>
                <li><strong>On which product</strong> and on what terms.</li>
                <li><strong>How many coupons:</strong> from 1 to 1,000. When they run out, the offer stops by itself.</li>
                <li><strong>When:</strong> from when to when, and how many days each coupon is good for.</li>
                <li><strong>Where:</strong> in a chest at your shop, as a gift for an achievement (say "50 km walked": whoever earns it gets it, even without walking by your shop), or both.</li>
                <li><strong>Groups:</strong> when 2 to 4 people walk together, each finds their own chest and gets their own coupon, since each one is your customer. Your limit per customer and your total number of coupons always hold.</li>
            </ul>
            <p>We check every new offer before it shows in the app, usually within one working day.</p>
        </div>
        <figure class="ticket">
            <figcaption class="ticket__head"><strong>Your shop's page</strong><span>What you see</span></figcaption>
            <dl>
                <div><dt aria-hidden="true">📷</dt><dd>Scanning</dd><dd>One button for the camera, and a clear answer for every coupon.</dd></div>
                <div><dt aria-hidden="true">📊</dt><dd>Statistics</dd><dd>Coupons given and used, by day and by offer, and how many customers came.</dd></div>
                <div><dt aria-hidden="true">🧾</dt><dd>History</dd><dd>Your latest redemptions, with day and time. A coupon that was used never goes through again.</dd></div>
                <div><dt aria-hidden="true">⏸️</dt><dd>Control</dd><dd>Pause or stop an offer in one tap.</dd></div>
                <div><dt aria-hidden="true">🔒</dt><dd>Privacy</dd><dd>You don't see who got a coupon or where they walk. We never share anyone's details.</dd></div>
            </dl>
        </figure>
    </div>
</section>

<section class="panel panel--blush" aria-labelledby="price-title">
    <div class="panel__inner">
        <div class="section-head">
            <h2 id="price-title">Free to start.</h2>
            <p class="sticker sticker--lemon section-head__sticker" aria-hidden="true">🎉 3 months free</p>
        </div>
        <ul class="tiles tiles--two">
            <li class="tile"><span class="tile__icon" aria-hidden="true">🎉</span><h3>New partners start free</h3><p>So you can see how it works in your city, taking part is free for the first 3 months. If you need more time, we can extend it once, by another 3 months.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🤝</span><h3>Then, a small monthly fee</h3><p>After the free period, if you want to go on, there is a small monthly fee agreed beforehand and invoiced. No commitment: stop whenever you like. You set the cost of your own gift.</p></li>
        </ul>
    </div>
</section>

<section class="panel panel--lemon form-panel" id="join" aria-labelledby="join-title">
    <div class="panel__inner split form-split">
        <div class="form-page">
            <h2 id="join-title">Want to join?</h2>
            <p>Already a partner? <a href="<?= e(url('/m')) ?>">Sign in to your shop's page</a>.</p>
            <p>Tell us a little about your shop and we'll get in touch. Or email us at <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>.</p>
            <?php if ($flash): ?><div class="notice" role="status"><p><strong><?= e($flash) ?></strong></p></div><?php endif; ?>
            <?php if (isset($errors['form'])): ?><div class="notice notice--error" role="alert"><p><?= e($errors['form']) ?></p></div><?php endif; ?>
            <form class="form" method="post" action="<?= e(url('/partners')) ?>#join">
                <?= \Cityrova\Core\Csrf::field() ?>
                <div class="field field--trap" aria-hidden="true"><label for="website">Website</label><input id="website" name="website" type="text" tabindex="-1" autocomplete="off"></div>
                <div class="field<?= $bad('name') ?>"><label for="p-name">Shop name</label><input id="p-name" name="name" maxlength="120" required value="<?= $o('name') ?>"></div>
                <div class="field"><label for="p-cat">Kind</label>
                    <select id="p-cat" name="category"><?php foreach ($categories as $k => $label): ?><option value="<?= $k ?>"<?= ($old['category'] ?? '') === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                <div class="field<?= $bad('city') ?>"><label for="p-city">City</label><input id="p-city" name="city" maxlength="120" required value="<?= $o('city') ?>"></div>
                <div class="field"><label for="p-addr">Address</label><input id="p-addr" name="address" maxlength="200" value="<?= $o('address') ?>"></div>
                <div class="field"><label for="p-who">Your name</label><input id="p-who" name="contact_name" maxlength="120" autocomplete="name" value="<?= $o('contact_name') ?>"></div>
                <div class="field<?= $bad('contact') ?>"><label for="p-mail">Email</label><input id="p-mail" name="contact_email" type="email" maxlength="190" autocomplete="email" value="<?= $o('contact_email') ?>"></div>
                <div class="field<?= $bad('contact') ?>"><label for="p-tel">Phone</label><input id="p-tel" name="contact_phone" type="tel" maxlength="40" autocomplete="tel" value="<?= $o('contact_phone') ?>"></div>
                <div class="field"><label for="p-msg">What would you like to offer? <span class="field__hint">optional</span></label><textarea id="p-msg" name="message" rows="4" maxlength="2000"><?= $o('message') ?></textarea></div>
                <p class="field__hint">We use these details only to contact you about the partnership. See the <a href="<?= e(url('/privacy')) ?>">privacy policy</a>.</p>
                <button class="button" type="submit">Send</button>
            </form>
        </div>
        <?= \Cityrova\Core\View::partial('site/_form_stage', ['emoji' => '🤝', 'steps' => ['You tell us about your shop.', 'You start with 3 months free and we send you the link to your page.', 'You make your first offer and your chest goes on the map.'], 'here' => $flash ? 2 : 1]) ?>
    </div>
</section>

<section class="panel panel--plain" id="terms" aria-labelledby="terms-title">
    <div class="panel__inner partner-terms"><div class="sheet prose">
        <h2 id="terms-title">Partner terms for shops</h2>
        <p>These terms apply to every shop or business ("the partner") giving coupons or gifts through CITYROVA (provided by <?= e($entity) ?>). By sending an offer from its shop page, the partner accepts them.</p>
        <h3>1. The partnership</h3>
        <p>CITYROVA shows the partner's approved offers in treasure chests at the shop, to people whose walk passes near it, and, if it chooses, as gifts for achievements, to whoever earns them, wherever they are. Each person, even when walking in a group, gets their own coupon, within the offer's limit per customer. We do not guarantee any number of visits, coupons or sales.</p>
        <h3>2. Offers</h3>
        <ul>
            <li>The partner sets the offer, its terms, the number of coupons and the dates. It is responsible for the product or service it offers and for following the law (prices, tax, consumer law).</li>
            <li>An offer must be true, clear and lawful. Offers for tobacco, gambling, or alcohol aimed at minors are not allowed, nor is misleading or offensive content.</li>
            <li>We check every offer before it shows and may reject or remove it whenever it breaks these terms.</li>
            <li>The partner honours every valid coupon given, until it expires, even if it has since paused or stopped the offer.</li>
        </ul>
        <h3>3. Users' data</h3>
        <p>The partner sees only numbers (coupons given and used, by day, how many customers redeemed) and its redemptions with day, time and half the code. We never give it names, contact details, locations or routes of users. The partner does not ask customers for their details as a condition of redeeming.</p>
        <h3>4. The shop's link and password</h3>
        <p>The link to the shop's page and the password the partner sets work like keys. The partner keeps them confidential and tells us at once if they are lost, so we can replace them.</p>
        <h3>5. Fees</h3>
        <p>New partners start with a free period of 3 months from the day the partnership is activated, which we may extend once by another 3 months. After it, taking part goes on only if the partner wants, for a monthly fee agreed beforehand and invoiced. If it is not renewed, offers stop showing, while coupons already given are still redeemed as normal.</p>
        <h3>6. Ending</h3>
        <p>The partner can stop at any time, with an email. We can stop too, especially if these terms are broken or coupons are not honoured.</p>
        <h3>7. Liability</h3>
        <p>CITYROVA is the platform that shows the offers. The partner is responsible for the quality, availability and delivery of its product or service. As far as the law allows, we are not liable for disputes between a partner and a customer.</p>
        <h3>8. Governing law</h3>
        <p>These terms are governed by Greek law. Questions: <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>.</p>
    </div></div>
</section>
