<?php
/**
 * Image helpers for the two home pages (site/el/home.php, site/en/home.php).
 *
 * $photo: a Pexels stock photo from public/assets/img/people, 640 and 1200 wide (WebP, re-encoded
 *         without metadata). The people in them are models, not CITYROVA users, so app screens sit
 *         next to them in their own phone frame, never inside their hands.
 * $screen: a real app screen (the Play listing screenshots, 540 × 960) in the page's language.
 */

$photo = static function (string $id, string $alt, bool $lazy = true, string $sizes = '(max-width: 900px) 92vw, 620px'): string {
    return sprintf(
        '<img src="%s" srcset="%s 640w, %s 1200w" sizes="%s" width="1200" height="800" alt="%s"%s decoding="async">',
        e(asset("img/people/pexels-$id-1200.webp")),
        e(asset("img/people/pexels-$id-640.webp")),
        e(asset("img/people/pexels-$id-1200.webp")),
        e($sizes),
        e($alt),
        $lazy ? ' loading="lazy"' : ' fetchpriority="high"'
    );
};

$screen = static function (string $name, string $alt, bool $lazy = true): string {
    $lang = \Cityrova\Core\Lang::locale() === 'en' ? 'en' : 'el';
    return sprintf(
        '<img src="%s" width="540" height="960" alt="%s"%s decoding="async">',
        e(asset("img/screens/$lang/$name.webp")),
        e($alt),
        $lazy ? ' loading="lazy"' : ''
    );
};

/** The route that draws itself in the hero and comes back, dotted, in the download panel. */
$trail = static function (string $class = ''): string {
    $d = 'M24 352c58-6 84-58 146-68s104 44 168 14 54-118 128-138 86 18 112-36';
    return '<svg class="trail ' . e($class) . '" viewBox="0 0 600 380" aria-hidden="true" focusable="false">'
        . '<path class="trail__casing" pathLength="1" d="' . $d . '"/>'
        . '<path class="trail__line" pathLength="1" d="' . $d . '"/>'
        . '<circle class="trail__start" cx="24" cy="352" r="12"/>'
        . '<circle class="trail__end" cx="578" cy="124" r="14"/>'
        . '</svg>';
};
