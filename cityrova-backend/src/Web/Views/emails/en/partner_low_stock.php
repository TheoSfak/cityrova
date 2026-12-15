<h1 style="font-size:22px;margin:0 0 12px;">Low coupon stock — <?= e($name) ?></h1>
<p>Your offer "<strong><?= e($offer_title) ?></strong>" has only <strong><?= (int) $remaining ?></strong> coupons left out of <?= (int) $stock ?>.</p>
<p>To keep your shop appearing in nearby treasure chests, you can top up the stock or create a new offer from your shop's page.</p>
<p><a href="<?= e($url) ?>" style="display:inline-block;background:#14324A;color:#ffffff;padding:12px 20px;border-radius:10px;text-decoration:none;font-weight:600;">Manage offers</a></p>
