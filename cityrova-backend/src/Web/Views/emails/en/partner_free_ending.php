<h1 style="font-size:22px;margin:0 0 12px;">Reminder for <?= e($name) ?></h1>
<p>Your shop's free period on CITYROVA ends on <strong><?= e(date('d/m/Y', strtotime((string) $free_until))) ?></strong>.</p>
<p>You can review your coupon stats and plan upcoming offers on your shop's page.</p>
<p><a href="<?= e($url) ?>" style="display:inline-block;background:#14324A;color:#ffffff;padding:12px 20px;border-radius:10px;text-decoration:none;font-weight:600;">Open your shop's page</a></p>
<p style="color:#6b6b6b;font-size:13px;">If you'd like to continue after that date, just reply to this email or reach out to our team.</p>
