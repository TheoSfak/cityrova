// /iphone-test: can this phone record a walk from a web page? Counts the GPS fixes, how good they are and every time
// they stop, with the page open, behind a black "pocket" screen and with the phone locked. Nothing leaves the phone;
// the report has numbers and times only, never a position.
(() => {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const KEY = 'gpsTest';
    const GAP = 15; // seconds without a fix worth noting
    const clock = (s) => Math.floor(s / 60) + ':' + String(Math.floor(s % 60)).padStart(2, '0');
    const at = (t) => new Date(t).toLocaleTimeString('el-GR');
    const installed = navigator.standalone === true || matchMedia('(display-mode: standalone)').matches;

    let run = null;   // the numbers so far
    let last = null;  // the last fix, in memory only: { t, lat, lng }
    let watch = null, lock = null, timer = 0;

    const rows = (el, list) => el.replaceChildren(...list.flatMap(([k, v]) => {
        const dt = document.createElement('dt'), dd = document.createElement('dd');
        dt.textContent = k;
        dd.textContent = v;
        return [dt, dd];
    }));
    const say = (text, bad = false) => {
        $('message').textContent = text;
        $('message').classList.toggle('message--bad', bad);
    };

    // ---- the phone
    const system = /OS (\d+[_.]\d+(?:[_.]\d+)?) like Mac/.exec(navigator.userAgent)?.[1].replaceAll('_', '.');
    const version = /Version\/([\d.]+)/.exec(navigator.userAgent)?.[1];
    const facts = [
        ['Σύστημα', system ? 'iOS ' + system : /Android [\d.]+/.exec(navigator.userAgent)?.[0] || 'άλλο'],
        ['Browser', version ? 'Safari ' + version : /(?:Chrome|CriOS|Firefox|FxiOS)\/[\d]+/.exec(navigator.userAgent)?.[0] || 'άλλος'],
        ['Άνοιξε από', installed ? 'την οθόνη Αφετηρίας' : 'τον browser'],
        ['Θέση', 'geolocation' in navigator ? 'υπάρχει' : 'δεν υπάρχει'],
        ['Οθόνη πάντα ανοιχτή', 'wakeLock' in navigator ? 'υπάρχει' : 'δεν υπάρχει'],
    ];
    const showFacts = () => rows($('device'), facts);
    showFacts();
    navigator.permissions?.query({ name: 'geolocation' }).then((p) => {
        facts.push(['Άδεια θέσης', { granted: 'δόθηκε', denied: 'κλειστή', prompt: 'θα ρωτήσει' }[p.state] || p.state]);
        showFacts();
    }).catch(() => {});

    // ---- keeping the screen on
    async function keepOn() {
        if (!('wakeLock' in navigator) || !run || document.hidden || (lock && !lock.released)) return;
        try {
            lock = await navigator.wakeLock.request('screen');
            run.lockOk++;
            lock.addEventListener('release', () => { if (run) run.lockLost++; });
        } catch (e) {
            run.lockFailed++;
            run.lockError = e.name;
        }
    }

    // ---- the fixes
    function metres(a, b) {
        const rad = Math.PI / 180, dLat = (b.lat - a.lat) * rad, dLng = (b.lng - a.lng) * rad;
        const h = Math.sin(dLat / 2) ** 2 + Math.cos(a.lat * rad) * Math.cos(b.lat * rad) * Math.sin(dLng / 2) ** 2;
        return 12742000 * Math.asin(Math.sqrt(h));
    }
    /** A stretch without fixes ends now, whether a fix, the end or another start of the page ended it. */
    function gapUntil(now) {
        const seconds = (now - run.lastAt) / 1000;
        if (seconds > GAP) run.gaps.push({ from: run.lastAt, seconds: Math.round(seconds), hidden: run.hiddenSince !== null || run.wasHidden });
        run.wasHidden = false;
    }
    function onFix(pos) {
        if (!run) return;
        const now = Date.now(), accuracy = Math.round(pos.coords.accuracy);
        if (!run.fixes) run.firstAfter = Math.round((now - run.start) / 1000);
        gapUntil(now);
        run.fixes++;
        run.lastAt = now;
        run.acc[accuracy <= 10 ? 0 : accuracy <= 25 ? 1 : accuracy <= 50 ? 2 : 3]++;
        run.lastAccuracy = accuracy;
        const here = { t: now, lat: pos.coords.latitude, lng: pos.coords.longitude };
        if (accuracy <= 50) {
            if (last) {
                const d = metres(last, here);
                if (d >= Math.max(5, accuracy / 2)) { run.metres += d; last = here; }
            } else last = here;
        }
        say('Καταγράφει.');
        save();
        draw();
    }
    function onError(e) {
        if (!run) return;
        const kind = ['', 'η άδεια δεν δόθηκε', 'η θέση δεν βρέθηκε', 'άργησε πολύ'][e.code] || 'σφάλμα ' + e.code;
        run.errors[kind] = (run.errors[kind] || 0) + 1;
        say(e.code === 1 ? 'Το κινητό δεν έδωσε άδεια για τη θέση.' : 'Προσωρινά χωρίς θέση: ' + kind + '.', true);
        save();
        draw();
    }

    // ---- the page goes away and comes back
    document.addEventListener('visibilitychange', () => {
        if (!run) return;
        const now = Date.now();
        if (document.hidden) {
            run.hiddenSince = now;
            run.wasHidden = true;
        } else {
            if (run.hiddenSince !== null) run.away.push({ from: run.hiddenSince, seconds: Math.round((now - run.hiddenSince) / 1000) });
            run.hiddenSince = null;
            keepOn();
        }
        save();
    });
    const save = () => { try { localStorage.setItem(KEY, JSON.stringify(run)); } catch { /* full or not allowed */ } };

    // ---- start, stop
    function begin() {
        watch = navigator.geolocation.watchPosition(onFix, onError, { enableHighAccuracy: true, maximumAge: 0, timeout: 30000 });
        keepOn();
        clearInterval(timer);
        timer = setInterval(() => { keepOn(); draw(); }, 1000);
        $('start').disabled = true;
        $('pocket').disabled = $('stop').disabled = false;
        $('result').hidden = true;
        draw();
    }
    $('start').addEventListener('click', () => {
        if (!('geolocation' in navigator)) return say('Αυτός ο browser δεν δίνει θέση.', true);
        const now = Date.now();
        run = {
            start: now, lastAt: now, fixes: 0, firstAfter: null, acc: [0, 0, 0, 0], lastAccuracy: null, metres: 0, gaps: [], errors: {}, away: [],
            hiddenSince: null, wasHidden: false, lockOk: 0, lockLost: 0, lockFailed: 0, lockError: '', pocket: 0, reloads: 0,
        };
        last = null;
        say('Περιμένει την πρώτη θέση…');
        begin();
    });
    $('stop').addEventListener('click', () => {
        gapUntil(Date.now());
        const done = run;
        run = null;
        navigator.geolocation.clearWatch(watch);
        clearInterval(timer);
        lock?.release().catch(() => {});
        lock = null;
        localStorage.removeItem(KEY);
        $('start').disabled = false;
        $('pocket').disabled = $('stop').disabled = true;
        say('Τελείωσε.');
        $('report').textContent = report(done);
        $('result').hidden = false;
        $('result').scrollIntoView({ block: 'start' });
    });

    function draw() {
        if (!run) return;
        const seconds = (Date.now() - run.start) / 1000, quiet = (Date.now() - run.lastAt) / 1000;
        rows($('live'), [
            ['Χρόνος', clock(seconds)], ['Σημεία', String(run.fixes)], ['Ακρίβεια', run.lastAccuracy === null ? '–' : run.lastAccuracy + ' m'],
            ['Απόσταση', (run.metres / 1000).toFixed(2) + ' km'], ['Από το τελευταίο σημείο', Math.floor(quiet) + ' δευτ.'],
            ['Κενά', String(run.gaps.length)], ['Οθόνη πάντα ανοιχτή', lock && !lock.released ? 'ναι' : 'όχι'],
        ]);
        $('dark-time').textContent = clock(seconds);
    }

    function report(r) {
        const total = (Date.now() - r.start) / 1000, lost = r.gaps.reduce((a, g) => a + g.seconds, 0);
        const lines = [
            'CITYROVA, δοκιμή GPS', at(r.start) + ', ' + new Date(r.start).toLocaleDateString('el-GR'), '',
            ...facts.map(([k, v]) => k + ': ' + v), '',
            'Διάρκεια: ' + clock(total),
            'Σημεία: ' + r.fixes + (r.fixes ? ' (ένα κάθε ' + (Math.max(0, total - lost) / r.fixes).toFixed(1) + ' δευτ. εκτός κενών)' : ''),
            'Πρώτο σημείο μετά από: ' + (r.firstAfter === null ? 'ποτέ' : r.firstAfter + ' δευτ.'),
            'Ακρίβεια έως 10 / 25 / 50 m / χειρότερη: ' + r.acc.join(' / '),
            'Απόσταση: ' + (r.metres / 1000).toFixed(2) + ' km',
            'Κενά πάνω από ' + GAP + ' δευτ.: ' + r.gaps.length + ' (σύνολο ' + clock(lost) + ')',
            ...r.gaps.slice(0, 40).map((g) => '  ' + at(g.from) + ' για ' + clock(g.seconds) + (g.hidden ? ', με τη σελίδα κρυμμένη' : ', με τη σελίδα ανοιχτή')),
            'Η σελίδα κρύφτηκε: ' + r.away.length + ' φορές' + (r.away.length ? ' (' + r.away.slice(0, 40).map((a) => clock(a.seconds)).join(', ') + ')' : ''),
            'Οθόνη ανοιχτή: δόθηκε ' + r.lockOk + ', χάθηκε ' + r.lockLost + ', αρνήθηκε ' + r.lockFailed + (r.lockError ? ' (' + r.lockError + ')' : ''),
            'Οθόνη τσέπης: ' + r.pocket + ' φορές', 'Η σελίδα ξαναφορτώθηκε: ' + r.reloads + ' φορές',
        ];
        const errors = Object.entries(r.errors);
        if (errors.length) lines.push('Σφάλματα: ' + errors.map(([k, n]) => k + ' ×' + n).join(', '));
        return lines.join('\n');
    }

    $('copy').addEventListener('click', async () => {
        const button = $('copy');
        try {
            await navigator.clipboard.writeText($('report').textContent);
            button.textContent = 'Αντιγράφηκε';
        } catch {
            getSelection().selectAllChildren($('report'));
            button.textContent = 'Κράτα πατημένο το κείμενο για αντιγραφή';
        }
        setTimeout(() => { button.textContent = 'Αντιγραφή'; }, 3000);
    });

    // ---- the pocket screen: black, and only a long press leaves it
    let press = 0;
    $('pocket').addEventListener('click', () => { run.pocket++; $('dark').hidden = false; });
    $('dark').addEventListener('pointerdown', () => { clearTimeout(press); press = setTimeout(() => { $('dark').hidden = true; }, 2000); });
    for (const type of ['pointerup', 'pointercancel', 'pointerleave']) $('dark').addEventListener(type, () => clearTimeout(press));
    $('dark').addEventListener('contextmenu', (e) => e.preventDefault());

    // ---- the phone closed the page in the middle of a test: it goes on, and says so
    try {
        const saved = JSON.parse(localStorage.getItem(KEY));
        if (saved?.start && Date.now() - saved.start < 6 * 3600000) {
            run = saved;
            run.reloads++;
            if (run.hiddenSince !== null) run.away.push({ from: run.hiddenSince, seconds: Math.round((Date.now() - run.hiddenSince) / 1000) });
            run.hiddenSince = null;
            say('Η σελίδα είχε κλείσει. Η δοκιμή συνεχίζει.');
            begin();
        }
    } catch { /* nothing saved */ }
})();
