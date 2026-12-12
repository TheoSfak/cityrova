<?php /** @var string $content */ ?><!DOCTYPE html>
<html lang="el">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($title ?? 'CITYROVA') ?> | CITYROVA για καταστήματα</title>
    <link rel="icon" href="<?= e(asset('img/favicon.svg')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e(asset('css/admin.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('css/shop.css')) ?>">
</head>
<body class="shop">
<header class="shop__top"><strong>CITYROVA</strong> <span>για καταστήματα</span></header>
<main class="shop__main">
<?= $content ?>
</main>
<footer class="shop__foot muted small">Μη δώσεις αυτόν τον σύνδεσμο σε κανέναν εκτός του καταστήματος. Χρειάζεσαι βοήθεια; <a href="mailto:<?= e((string) config('app.support_email')) ?>"><?= e((string) config('app.support_email')) ?></a> · <a href="<?= e(url('/partners')) ?>#terms">Όροι συνεργασίας</a></footer>
</body>
</html>
