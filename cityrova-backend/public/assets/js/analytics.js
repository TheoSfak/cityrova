// Google Analytics 4, only with consent. The layout adds this script and <meta name="cityrova-ga"> only when an ID
// is saved in Admin → Settings and the page carries no token. Nothing loads from Google until the visitor taps
// "Accept"; "Reject" is just as easy, and "Cookie settings" in the footer changes the choice at any time.
// The reported address never includes the query string (only ?lang= is kept).
(function () {
    var meta = document.querySelector('meta[name="cityrova-ga"]');
    var banner = document.querySelector('[data-consent]');
    if (!meta || !banner) return;
    var id = meta.getAttribute('content');
    var KEY = 'cityrova_analytics_consent';
    var YEAR = 365 * 864e5;

    function choice() {
        try {
            var v = (window.localStorage.getItem(KEY) || '').split(':');
            if ((v[0] === 'yes' || v[0] === 'no') && Date.now() - parseInt(v[1] || '0', 10) < YEAR) return v[0];
        } catch (e) {}
        return null;
    }
    function remember(v) {
        try { window.localStorage.setItem(KEY, v + ':' + Date.now()); } catch (e) {}
    }
    function clean(url) {
        try {
            var u = new URL(url, window.location.href);
            var lang = u.origin === window.location.origin ? u.searchParams.get('lang') : null;
            return u.origin + u.pathname + (lang ? '?lang=' + encodeURIComponent(lang) : '');
        } catch (e) { return ''; }
    }
    function load() {
        if (window.__cityrovaGa) return;
        window.__cityrovaGa = true;
        window.dataLayer = window.dataLayer || [];
        window.gtag = function () { window.dataLayer.push(arguments); };
        window.gtag('consent', 'default', { analytics_storage: 'granted', ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied' });
        window.gtag('js', new Date());
        window.gtag('config', id, {
            page_location: clean(window.location.href),
            page_referrer: document.referrer ? clean(document.referrer) : '',
            allow_google_signals: false,
            allow_ad_personalization_signals: false
        });
        var s = document.createElement('script');
        s.async = true;
        s.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(id);
        document.head.appendChild(s);
    }
    // After a withdrawal: remove the Google Analytics cookies on this host and on the parent domain.
    function forget() {
        var host = window.location.hostname;
        var domains = ['', host, '.' + host.split('.').slice(-2).join('.')];
        document.cookie.split(';').forEach(function (c) {
            var name = c.split('=')[0].trim();
            if (!/^_ga/.test(name)) return;
            domains.forEach(function (d) {
                document.cookie = name + '=; Max-Age=0; path=/' + (d ? '; domain=' + d : '');
            });
        });
    }
    function show() { banner.hidden = false; }

    banner.addEventListener('click', function (event) {
        var button = event.target.closest('[data-consent-choice]');
        if (!button) return;
        var v = button.getAttribute('data-consent-choice');
        var was = window.__cityrovaGa;
        remember(v);
        banner.hidden = true;
        if (v === 'yes') {
            load();
        } else if (was) {
            forget();
            window.location.reload(); // stop the tag already running on this page
        } else {
            forget();
        }
    });
    document.querySelectorAll('[data-consent-open]').forEach(function (el) {
        el.addEventListener('click', show);
    });

    var c = choice();
    if (c === 'yes') load();
    else if (c === null) show();
})();
