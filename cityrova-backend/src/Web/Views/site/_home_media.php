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

/** The Google Play triangle, in the brand's ink and lemon. */
$playIcon = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 2.8v18.4c0 .5.5.8.9.6l10.4-9.8L4.9 2.2c-.4-.2-.9.1-.9.6Z" fill="currentColor"/><path d="m15.3 12 3 2.8 2.9-1.6c.7-.4.7-1.4 0-1.8L18.3 9.8 15.3 12Z" fill="#F2C230"/></svg>';

/** A curved line that runs along the inside of a panel and keeps going past its edge, $side 'left' or 'right'. */
$sideCurve = static function (string $side = 'right'): string {
    $d = 'M20 10C100 80 30 180 115 260 170 330 40 420 120 500 175 560 50 650 140 740';
    return '<svg class="side-curve side-curve--' . e($side) . '" viewBox="0 0 140 780" preserveAspectRatio="none" aria-hidden="true" focusable="false">'
        . '<path pathLength="1" d="' . $d . '"/>'
        . '</svg>';
};

// One generic walking photo per country or city, always the same for the same place.
// They are illustrations, not pictures of that place.
$placePhoto = static function (string $key): string {
    $pool = ['4557303', '5838858', '6382981', '13546166', '17837422', '20068460'];
    return $pool[crc32($key) % count($pool)];
};
