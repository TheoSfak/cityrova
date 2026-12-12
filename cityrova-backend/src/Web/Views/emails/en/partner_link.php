<h1 style="font-size:22px;margin:0 0 12px;">Welcome to CITYROVA, <?= e($name) ?>!</h1>
<p>This is your shop's page. There you:</p>
<ul>
    <li><strong>make your offers:</strong> what the customer gets, on which product, how many coupons and for how long,</li>
    <li><strong>redeem coupons</strong> at the counter, with the code or by scanning the customer's QR,</li>
    <li><strong>see</strong> how many coupons were given and how many were used.</li>
</ul>
<p><a href="<?= e($url) ?>" style="display:inline-block;background:#14324A;color:#ffffff;padding:12px 20px;border-radius:10px;text-decoration:none;font-weight:600;">Open your shop's page</a></p>
<p>Open it once on the phone you keep at the counter. From then on, scanning a customer's QR with the camera opens the redemption straight away.</p>
<?php if (!empty($free_until)): ?><p>🎉 Taking part is free until <strong><?= e(date('d/m/Y', strtotime((string) $free_until))) ?></strong>.</p><?php endif; ?>
<p style="color:#6b6b6b;font-size:13px;">The link works like a password: don't forward it outside the shop. If it's lost, write to us and we'll send a new one.</p>
<p style="color:#6b6b6b;font-size:13px;"><?= e($url) ?></p>
