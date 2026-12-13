// Android smart app banner: shown only to Android visitors, dismissible for 30 days.
(function () {
    var banner = document.querySelector('[data-app-banner]');
    if (!banner) return;
    var key = 'cityrova_banner_dismissed';
    var dismissedAt = 0;
    try { dismissedAt = parseInt(window.localStorage.getItem(key) || '0', 10); } catch (e) {}
    if (Date.now() - dismissedAt < 30 * 864e5) return;
    banner.hidden = false;
    var close = banner.querySelector('[data-app-banner-close]');
    if (close) {
        close.addEventListener('click', function () {
            banner.hidden = true;
            try { window.localStorage.setItem(key, String(Date.now())); } catch (e) {}
        });
    }
})();

// Phone menu: on narrow screens the links fold behind a "Menu" button.
(function () {
    var header = document.querySelector('[data-site-header]');
    var toggle = header && header.querySelector('[data-menu-toggle]');
    if (!toggle) return;
    toggle.hidden = false;
    header.classList.add('js-menu');
    function set(open) {
        header.classList.toggle('is-open', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    toggle.addEventListener('click', function () {
        set(toggle.getAttribute('aria-expanded') !== 'true');
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && header.classList.contains('is-open')) {
            set(false);
            toggle.focus();
        }
    });
})();

// Scroll-in: on the playful pages, a panel (and the route line running along its edge) animates in
// the first time it reaches the viewport. Without this, or with reduced motion on, everything just shows.
(function () {
    var panels = document.querySelectorAll('.panel:not(.hero)');
    if (!panels.length) return;
    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (reduceMotion || !('IntersectionObserver' in window)) return;
    document.documentElement.classList.add('js-reveal');
    var observer = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
            if (!entry.isIntersecting) return;
            entry.target.classList.add('in-view');
            observer.unobserve(entry.target);
        });
    // Any part of a panel 60px inside the screen counts, however tall it is. A share of it (threshold) would never
    // be reached by a panel several screens tall on a phone, which then stayed invisible: a huge empty gap.
    }, { threshold: 0, rootMargin: '0px 0px -60px 0px' });
    panels.forEach(function (panel) { observer.observe(panel); });
})();
