<?php
/** Under a "get the app" button: the same thing in the browser, at /app. @var ?string $open the shared page's path, or null for the account */
$open ??= null;
?>
<p class="open-web"><?= e(__('site.web_or')) ?> <a href="<?= e(url('/app', $open === null ? [] : ['open' => $open])) ?>"><?= e(__($open === null ? 'site.web_sign_in' : 'site.web_open')) ?></a></p>
