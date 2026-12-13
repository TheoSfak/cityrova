<?php /** @var string $content */ $lang = \Cityrova\Core\Lang::locale(); ?><!DOCTYPE html>
<html lang="<?= e($lang) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#14324A">
    <title><?= e($title ?? 'CITYROVA') ?> | <?= e(__('shop.brand')) ?></title>
    <link rel="icon" href="<?= e(asset('img/favicon.svg')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e(asset('css/admin.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('css/shop.css')) ?>">
    <script src="<?= e(asset('js/shop.js')) ?>" defer></script>
</head>
<body class="shop">
<header class="shop__top"><a href="<?= e(url('/m')) ?>"><strong>CITYROVA</strong> <span><?= e(__('shop.for_shops')) ?></span></a></header>
<main class="shop__main">
<?= $content ?>
</main>
<footer class="shop__foot muted small">
    <?php if (!empty($signedIn)): ?><p><?= e(__('shop.keep_secret')) ?></p><?php endif; ?>
    <p><?= e(__('shop.help')) ?> <a href="mailto:<?= e((string) config('app.support_email')) ?>"><?= e((string) config('app.support_email')) ?></a> · <a href="<?= e(url('/partners')) ?>#terms"><?= e(__('shop.terms')) ?></a>
        · <?= $lang === 'en' ? '<a href="?lang=el" lang="el">Ελληνικά</a>' : '<a href="?lang=en" lang="en">English</a>' ?></p>
</footer>
</body>
</html>
