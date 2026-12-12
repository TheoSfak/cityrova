<?php
$entity = config('app.legal_entity');
$support = config('app.support_email');
?>
<h1>Terms of Use</h1>
<p class="lede">These terms apply to the CITYROVA app and website. By creating an account you accept them.</p>

<h2>1. The service</h2>
<p>CITYROVA (provided by <?= e($entity) ?>) is a social network for walking. It lets you record walks, share moments and routes, take part in group walks, Walking Clubs and challenges, send messages and talk to other users.</p>

<h2>2. Who can use it</h2>
<ul>
    <li>You must be at least 18 years old.</li>
    <li>The details you give must be true, and your account is personal.</li>
    <li>You are responsible for keeping your password safe.</li>
</ul>

<h2>3. Your safety when walking</h2>
<p>CITYROVA is not a navigation or safety app. Watch the traffic, the weather and your own fitness, and do not look at your phone while crossing a street. When you meet people you don't know, follow the advice in the <a href="<?= e(url('/safety')) ?>">Safety Center</a>: meet only in public places, and tell someone close to you.</p>

<h2>4. What is not allowed</h2>
<ul>
    <li>Harassment, threats, hate speech or bullying.</li>
    <li>Tracking others or publishing someone's location or home without their consent, or passing on a live location someone shared with you.</li>
    <li>Fake accounts, impersonation, spam or unsolicited commercial invitations, in direct messages too.</li>
    <li>Cheating in challenges, for example walks in a vehicle or fake GPS points. Such walks do not count and the account may be suspended.</li>
    <li>Group walks whose meeting point is a private home.</li>
    <li>Illegal, nude or violent content, or content that infringes other people's rights.</li>
    <li>Automated data collection (scraping) or attempts to get around security.</li>
</ul>

<h2>5. Your content</h2>
<p>The content you post stays yours. You give us a non-exclusive, free licence to store it and show it to the audience you choose, as far as the service needs. The licence ends when you delete the content or your account.</p>

<h2>6. Moderation and reports</h2>
<p>You can report users, posts, comments, routes, walks, challenges and messages. We review reports and, when needed, remove content or suspend accounts. Every such action is recorded.</p>

<h2>7. Treasure chests and coupons</h2>
<ul>
    <li>Treasure chests open only during a real walk, once you get close to them. Cheating (such as fake GPS points) voids points and coupons.</li>
    <li>Some chests and achievements give coupons or gifts from local shops that partner with us. The shop gives the offer, on the terms written on the coupon, and is responsible for its product or service.</li>
    <li>Each coupon is good until its expiry date, is used once, is personal and cannot be exchanged for money. No purchase or payment on CITYROVA is needed for coupons.</li>
    <li>We do not give shops your name, details or routes. They see only how many coupons were given and used.</li>
</ul>

<h2>8. Termination</h2>
<p>You can delete your account at any time. We can suspend or close accounts that break these terms.</p>

<h2>9. Liability</h2>
<p>We provide the service "as is". As far as the law allows, we are not liable for harm from taking part in walks or from meetings between users. Nothing in these terms limits your rights as a consumer.</p>

<h2>10. Governing law</h2>
<p>These terms are governed by Greek law. If you live in another country, you keep every protection the law of your country gives you as a consumer, and you can also go to its courts. For questions write to <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>.</p>
