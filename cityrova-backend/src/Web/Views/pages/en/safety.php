<?php $support = config('app.support_email'); ?>
<h1>Safety Center</h1>
<p class="lede">We walk together, safely. Here are the tools that protect you in CITYROVA and some simple advice for meeting new people.</p>

<h2>Your location</h2>
<ul>
    <li><strong>Privacy zones.</strong> Set your home, your work or any other place. The parts of a route inside these zones are never shown to anyone.</li>
    <li><strong>Hidden start and end.</strong> On every shared route the start and end are cut automatically.</li>
    <li><strong>No live dot unless you want one.</strong> Your buddies only see that you are walking. If you want someone to "walk you home", for example on an evening walk, turn on live location sharing for that walk and choose which buddies see you. It stops with one tap and ends by itself when the walk ends. Inside your privacy zones you do not show.</li>
    <li><strong>Clean photos.</strong> We remove GPS coordinates and other metadata from every photo.</li>
</ul>

<h2>Who sees you and who talks to you</h2>
<ul>
    <li><strong>Private profile.</strong> Your profile is private by default. You approve who follows you.</li>
    <li><strong>Blocking.</strong> When you block someone, they cannot see your profile, posts or walks and cannot send you messages or invitations. A block overrides every other relationship.</li>
    <li><strong>Who messages you.</strong> By default only your Walking Buddies. You can change this to "people I follow" or "nobody", and mute a conversation.</li>
    <li><strong>Muting.</strong> Hide someone from your feed without them knowing.</li>
    <li><strong>Reporting.</strong> In the app, report a profile, post, club, group walk, route, challenge or message with its "Report" button (on posts, in the "⋯" menu). The moderation team reviews every report.</li>
</ul>

<h2>When you meet new people</h2>
<div class="callout">
    <p>Before your first group walk with strangers, the app will remind you of the points below.</p>
</div>
<ul>
    <li>Meet in a public, busy place. A group walk's meeting point cannot be a home.</li>
    <li>Tell someone close to you where you will be and when you will be back.</li>
    <li>Don't share your address, phone number or financial details.</li>
    <li>Trust your instincts. You can leave a walk at any time.</li>
    <li>In danger, call <strong>112</strong>.</li>
</ul>

<h2>Your data</h2>
<ul>
    <li><strong>Data export.</strong> Ask for a copy of your data in the app.</li>
    <li><strong>Account deletion.</strong> In the app or on the <a href="<?= e(url('/account-deletion')) ?>">Delete account</a> page.</li>
</ul>

<h2>Contact</h2>
<p>For urgent safety matters write to <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>.</p>
