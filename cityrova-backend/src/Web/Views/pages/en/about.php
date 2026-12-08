<?php $support = config('app.support_email'); ?>
<h1>About CITYROVA</h1>
<p class="lede">We believe a walk is better with company. CITYROVA makes it easy to say “shall we?” and to find people who walk in your city.</p>

<h2>Why we made it</h2>
<p>Walking is the simplest way to get out, clear your head and see your city. Fitness apps count steps and kilometres. We wanted an app about the people you walk with: a last-minute stroll with friends, a group walk with neighbours, a club that walks by the sea every morning.</p>

<h2>What we care about</h2>
<ul>
    <li><strong>Privacy from the start.</strong> A walking app knows where you walk, so your location stays yours. Your profile is private by default, your routes are private until you share them, and nobody sees where you are now.</li>
    <li><strong>Real people, real places.</strong> CITYROVA is for adults who want to walk together, not to scroll alone.</li>
    <li><strong>Your data is not for sale.</strong> We do not sell personal data and do not use it for targeted advertising.</li>
    <li><strong>All of Europe.</strong> More than 1,100 cities in the EU, the EEA, Switzerland and the United Kingdom, in English and Greek.</li>
</ul>

<h2>Contact</h2>
<p>For questions, ideas, partnerships, the press, or to add your city, write to us at <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>. For urgent safety matters, use the same address and see the <a href="<?= e(url('/safety')) ?>">Safety Center</a>.</p>
<p>CITYROVA is run by <?= e(config('app.legal_entity')) ?>. Read our <a href="<?= e(url('/privacy')) ?>">Privacy Policy</a> and <a href="<?= e(url('/terms')) ?>">Terms of Use</a>.</p>
