<?php /** @var string $content A printable page (tour QR codes): no site header, footer or analytics; not indexed. */ ?><!DOCTYPE html>
<html lang="<?= e(\Cityrova\Core\Lang::locale()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e(($title ?? 'CITYROVA') . ' | CITYROVA') ?></title>
    <link rel="icon" href="<?= e(asset('img/favicon.svg')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e(asset('css/print-qr.css')) ?>">
    <script src="<?= e(asset('js/print.js')) ?>" defer></script>
</head>
<body>
<?= $content ?>
</body>
</html>
