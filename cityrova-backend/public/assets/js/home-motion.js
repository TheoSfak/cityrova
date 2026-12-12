// CITYROVA home page motion. Everything here is decoration on top of a page that already works
// without it: no JavaScript, or "reduce motion" switched on, and the page is simply still.
//
//  - the hero question does a Mexican wave, and each letter hops under the pointer
//  - a little shoe walks the hero route (and the dotted one in the download panel), leaving footprints
//  - Live Cheers float up from the hero phone, like reactions on a live walk
//  - the mouse leaves footprints as it moves over the page
//  - the vibe band runs like a ticker, faster (and backwards) as you scroll
//  - photo collages tilt in 3D under the pointer; stickers slap on and burst into cheers when clicked
//  - the four steps are joined by a route that fills in as you scroll
//  - a pedometer counts the steps you "walk" down the page, and celebrates at the finish
//  - the privacy photo gets a turning privacy zone; the Play buttons lean towards the pointer
(function () {
    'use strict';

    var root = document.documentElement;
    var body = document.body;
    if (!body || !body.classList.contains('home')) return;
    if (!window.matchMedia || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    if (!('IntersectionObserver' in window) || !('requestAnimationFrame' in window)) return;

    root.classList.add('js-motion');

    var SVGNS = 'http://www.w3.org/2000/svg';
    var CHEERS = ['👏', '🔥', '❤️', '💪', '🎉', '⭐', '👟'];
    var lang = (root.getAttribute('lang') || 'en').slice(0, 2) === 'el' ? 'el' : 'en';
    var finePointer = window.matchMedia('(hover: hover) and (pointer: fine)').matches;

    function rand(min, max) { return min + Math.random() * (max - min); }
    function pick(list) { return list[Math.floor(Math.random() * list.length)]; }
    function clamp(v, min, max) { return v < min ? min : v > max ? max : v; }
    function make(tag, className, parent) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (parent) parent.appendChild(node);
        return node;
    }
    function svg(tag, attrs, parent) {
        var node = document.createElementNS(SVGNS, tag);
        for (var key in attrs) node.setAttribute(key, attrs[key]);
        if (parent) parent.appendChild(node);
        return node;
    }
    function tabVisible() { return document.visibilityState !== 'hidden'; }

    /** Calls back with true/false as the element comes on and off screen. */
    function watch(element, callback, margin) {
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) { callback(entry.isIntersecting); });
        }, { rootMargin: margin || '0px' });
        io.observe(element);
    }

    /** A burst of cheer emoji from a point on the screen (viewport coordinates). */
    function burst(x, y, count) {
        if (!Element.prototype.animate) return;
        for (var i = 0; i < count; i++) {
            var bit = make('span', 'cheer-bit', body);
            bit.setAttribute('aria-hidden', 'true');
            bit.textContent = pick(CHEERS);
            bit.style.left = x + 'px';
            bit.style.top = y + 'px';
            var angle = rand(-Math.PI, 0) + rand(-.35, .35);
            var power = rand(70, 170);
            var dx = Math.cos(angle) * power;
            var dy = Math.sin(angle) * power;
            var spin = rand(-200, 200);
            bit.animate([
                { transform: 'translate(-50%, -50%) scale(.3)', opacity: 1 },
                { transform: 'translate(calc(-50% + ' + dx * .75 + 'px), calc(-50% + ' + (dy - 30) + 'px)) rotate(' + spin * .6 + 'deg) scale(1.15)', opacity: 1, offset: .45 },
                { transform: 'translate(calc(-50% + ' + dx + 'px), calc(-50% + ' + (dy + 90) + 'px)) rotate(' + spin + 'deg) scale(.8)', opacity: 0 }
            ], { duration: rand(900, 1300), easing: 'cubic-bezier(.2, .7, .4, 1)' }).onfinish = (function (node) {
                return function () { node.remove(); };
            })(bit);
        }
    }

    // ------------------------------------------------------------------ the hero question: a Mexican wave

    (function () {
        var heading = document.querySelector('.hero__ask');
        if (!heading) return;
        var text = heading.textContent.trim();
        var spoken = make('span', 'motion-sr');
        spoken.textContent = text;
        var shown = make('span', 'hero__letters');
        shown.setAttribute('aria-hidden', 'true');
        var index = 0;
        text.split(/(\s+)/).forEach(function (part) {
            if (!part) return;
            if (/^\s+$/.test(part)) { shown.appendChild(document.createTextNode(' ')); return; }
            var word = make('span', 'hero__word', shown);
            Array.from(part).forEach(function (ch) {
                var letter = make('span', 'hero__letter', word);
                letter.textContent = ch;
                letter.style.setProperty('--i', index++);
            });
        });
        heading.textContent = '';
        heading.appendChild(spoken);
        heading.appendChild(shown);

        function replay(node, className) {
            node.classList.remove(className);
            void node.offsetWidth;
            node.classList.add(className);
        }
        shown.querySelectorAll('.hero__letter').forEach(function (letter) {
            letter.addEventListener('pointerenter', function () { replay(letter, 'is-hop'); });
            letter.addEventListener('animationend', function () { letter.classList.remove('is-hop'); });
        });

        var onScreen = true;
        watch(heading, function (v) { onScreen = v; });
        setTimeout(function () { replay(heading, 'is-waving'); }, 1500);
        setInterval(function () { if (onScreen && tabVisible()) replay(heading, 'is-waving'); }, 7000);
    })();

    // ------------------------------------------------------------------ a shoe walks the route, leaving footprints

    function walkTrail(trail, options) {
        var path = trail.querySelector('.trail__line');
        if (!path || !path.getTotalLength) return;
        var length;
        try { length = path.getTotalLength(); } catch (e) { return; }
        if (!length) return;

        var prints = svg('g', { 'class': 'trail__prints' });
        trail.insertBefore(prints, trail.querySelector('.trail__start'));
        var walker = svg('g', { 'class': 'trail__walker' }, trail);
        var bob = svg('g', {}, walker);
        svg('circle', { r: 19, 'class': 'trail__walker-body' }, bob);
        var shoe = svg('text', { 'class': 'trail__walker-shoe', 'text-anchor': 'middle', 'dominant-baseline': 'central', 'font-size': 20, transform: 'scale(-1 1)' }, bob);
        shoe.textContent = '👟';

        var duration = options.duration;
        var running = false, started = null, last = 0, side = 1, nextPrint = 0, frame = 0;

        function step(now) {
            frame = 0;
            if (!running) return;
            if (started === null) { started = now; nextPrint = 0; }
            var t = (now - started) / duration;
            if (t > 1.25) { started = now; t = 0; nextPrint = 0; }   // a short rest at the finish, then again
            var walked = clamp(t, 0, 1);
            var eased = walked < .5 ? 2 * walked * walked : 1 - Math.pow(-2 * walked + 2, 2) / 2;
            var at = eased * length;
            var p = path.getPointAtLength(at);
            var q = path.getPointAtLength(Math.min(length, at + 2));
            var angle = Math.atan2(q.y - p.y, q.x - p.x);
            var hop = t < 1 ? Math.abs(Math.sin(now / 120)) * -6 : 0;
            walker.setAttribute('transform', 'translate(' + p.x.toFixed(1) + ' ' + p.y.toFixed(1) + ')');
            bob.setAttribute('transform', 'translate(0 ' + hop.toFixed(1) + ') rotate(' + clamp(angle * 57.3, -28, 28).toFixed(1) + ')');
            walker.classList.toggle('is-resting', t >= 1);

            while (t < 1 && at >= nextPrint) {
                var pp = path.getPointAtLength(nextPrint);
                var pq = path.getPointAtLength(Math.min(length, nextPrint + 2));
                var a = Math.atan2(pq.y - pp.y, pq.x - pp.x);
                var off = 17 * side;
                var print = svg('ellipse', {
                    'class': 'trail__print', rx: 5.5, ry: 9,
                    transform: 'translate(' + (pp.x - Math.sin(a) * off).toFixed(1) + ' ' + (pp.y + Math.cos(a) * off).toFixed(1) + ') rotate(' + (a * 57.3 + 90).toFixed(1) + ')'
                }, prints);
                print.addEventListener('animationend', function () { this.remove(); });
                side = -side;
                nextPrint += 22;
            }
            last = now;
            frame = requestAnimationFrame(step);
        }

        watch(trail.closest('.panel') || trail, function (visible) {
            running = visible;
            if (visible && !frame) {
                setTimeout(function () { if (running && !frame) frame = requestAnimationFrame(step); }, options.delay || 0);
                options.delay = 0;
            }
        });
        document.addEventListener('visibilitychange', function () {
            if (tabVisible()) started = null;   // start over instead of jumping ahead after a background tab
        });
    }

    document.querySelectorAll('.trail').forEach(function (trail) {
        if (!trail.getBoundingClientRect().width) return;   // hidden on small screens
        walkTrail(trail, trail.closest('.hero') ? { duration: 7000, delay: 1800 } : { duration: 9000 });
    });

    // ------------------------------------------------------------------ Live Cheers floating up from the hero phone

    (function () {
        var collage = document.querySelector('.hero__stage .collage');
        if (!collage) return;
        var stream = make('div', 'cheer-stream', collage);
        stream.setAttribute('aria-hidden', 'true');
        var onScreen = true;
        watch(collage, function (v) { onScreen = v; });
        function next() {
            setTimeout(next, rand(700, 1500));
            if (!onScreen || !tabVisible() || stream.childElementCount > 9) return;
            var cheer = make('span', 'cheer', stream);
            cheer.textContent = pick(CHEERS);
            cheer.style.setProperty('--drift', rand(-40, 40).toFixed(0) + 'px');
            cheer.style.setProperty('--size', rand(1.3, 2.3).toFixed(2) + 'rem');
            cheer.style.setProperty('--x', rand(0, 70).toFixed(0) + '%');
            cheer.addEventListener('animationend', function () { cheer.remove(); });
        }
        setTimeout(next, 2200);
    })();

    // ------------------------------------------------------------------ footprints where the mouse walks

    if (finePointer) (function () {
        var pool = [], cursor = 0, lastX = null, lastY = null, side = 1;
        for (var i = 0; i < 28; i++) {
            var print = make('span', 'footprint', body);
            print.setAttribute('aria-hidden', 'true');
            pool.push(print);
        }
        document.addEventListener('pointermove', function (event) {
            if (event.pointerType !== 'mouse') return;
            if (lastX === null) { lastX = event.clientX; lastY = event.clientY; return; }
            var dx = event.clientX - lastX, dy = event.clientY - lastY;
            if (dx * dx + dy * dy < 38 * 38) return;
            var angle = Math.atan2(dy, dx);
            var x = event.clientX - Math.sin(angle) * 9 * side;
            var y = event.clientY + Math.cos(angle) * 9 * side;
            var node = pool[cursor];
            cursor = (cursor + 1) % pool.length;
            node.classList.remove('is-on');
            node.style.transform = 'translate(' + x.toFixed(0) + 'px, ' + y.toFixed(0) + 'px) rotate(' + (angle * 57.3 + 90).toFixed(0) + 'deg)' + (side < 0 ? ' scaleX(-1)' : '');
            void node.offsetWidth;
            node.classList.add('is-on');
            side = -side;
            lastX = event.clientX;
            lastY = event.clientY;
        }, { passive: true });
    })();

    // ------------------------------------------------------------------ the vibe band runs like a ticker

    (function () {
        var band = document.querySelector('.vibes');
        var list = band && band.querySelector('.vibes__list');
        if (!list) return;
        var viewport = make('div', 'vibes__viewport');
        var track = make('div', 'vibes__track', viewport);
        list.parentNode.insertBefore(viewport, list);
        track.appendChild(list);
        var copies = [];
        for (var i = 0; i < 2; i++) {
            var copy = list.cloneNode(true);
            copy.setAttribute('aria-hidden', 'true');
            track.appendChild(copy);
            copies.push(copy);
        }
        var offset = 0, speed = 0, boost = 0, direction = 1, hovered = false, running = false, previous = 0, lastScroll = window.scrollY;
        band.addEventListener('pointerenter', function () { hovered = true; });
        band.addEventListener('pointerleave', function () { hovered = false; });
        window.addEventListener('scroll', function () {
            var dy = window.scrollY - lastScroll;
            lastScroll = window.scrollY;
            if (dy) direction = dy > 0 ? 1 : -1;
            boost = Math.min(900, boost + Math.abs(dy) * 6);
        }, { passive: true });
        function tick(now) {
            if (!running) { previous = 0; return; }
            var dt = previous ? Math.min(.05, (now - previous) / 1000) : 0;
            previous = now;
            var target = hovered ? 0 : (45 + boost) * direction;
            speed += (target - speed) * Math.min(1, dt * 4);
            boost *= Math.pow(.08, dt);
            var width = list.offsetWidth;
            offset = (offset + speed * dt) % width;
            if (offset < 0) offset += width;
            track.style.transform = 'translate3d(' + (-offset).toFixed(1) + 'px, 0, 0)';
            requestAnimationFrame(tick);
        }
        watch(band, function (v) {
            if (v && !running) { running = true; requestAnimationFrame(tick); }
            else if (!v) running = false;
        });
    })();

    // ------------------------------------------------------------------ headings rise word by word as their panel arrives

    document.querySelectorAll('.panel:not(.hero) h2').forEach(function (heading) {
        var words = heading.textContent.trim().split(/\s+/);
        heading.textContent = '';
        words.forEach(function (word, i) {
            if (i) heading.appendChild(document.createTextNode(' '));
            var outer = make('span', 'rise', heading);
            var inner = make('span', 'rise__in', outer);
            inner.textContent = word;
            inner.style.setProperty('--i', i);
        });
    });

    // ------------------------------------------------------------------ collages tilt in 3D under the pointer

    if (finePointer) document.querySelectorAll('.collage').forEach(function (collage) {
        var frame = 0, nx = 0, ny = 0;
        function apply() {
            frame = 0;
            collage.style.setProperty('--tx', nx.toFixed(3));
            collage.style.setProperty('--ty', ny.toFixed(3));
        }
        collage.addEventListener('pointermove', function (event) {
            var box = collage.getBoundingClientRect();
            nx = clamp((event.clientX - box.left) / box.width * 2 - 1, -1, 1);
            ny = clamp((event.clientY - box.top) / box.height * 2 - 1, -1, 1);
            collage.classList.add('is-tilting');
            if (!frame) frame = requestAnimationFrame(apply);
        });
        collage.addEventListener('pointerleave', function () {
            nx = ny = 0;
            collage.classList.remove('is-tilting');
            if (!frame) frame = requestAnimationFrame(apply);
        });
    });

    // ------------------------------------------------------------------ stickers burst into cheers when clicked

    document.querySelectorAll('.panel .sticker').forEach(function (sticker) {
        sticker.addEventListener('click', function (event) {
            burst(event.clientX, event.clientY, 14);
        });
    });

    // ------------------------------------------------------------------ the four steps: a route that fills in as you scroll

    (function () {
        var steps = document.querySelector('.steps');
        if (!steps) return;
        var items = steps.querySelectorAll('li');
        if (items.length < 2) return;
        var route = make('div', 'steps__route');
        make('div', 'steps__line', route);
        make('div', 'steps__head', route);
        steps.insertBefore(route, steps.firstChild);
        var top = 0, height = 0, queued = false;

        function measure() {
            var half = parseFloat(getComputedStyle(root).fontSize) * 1.5;   // the number circles are 3rem
            top = items[0].offsetTop + half;
            height = items[items.length - 1].offsetTop - items[0].offsetTop;
            route.style.top = top + 'px';
            route.style.height = height + 'px';
        }
        function update() {
            queued = false;
            var box = steps.getBoundingClientRect();
            var line = window.innerHeight * .62;            // the walker is a little below the middle of the screen
            var p = clamp((line - box.top - top) / height, 0, 1);
            route.style.setProperty('--p', p.toFixed(4));
            items.forEach(function (item, i) {
                item.classList.toggle('is-reached', p >= i / (items.length - 1) - .001);
            });
        }
        function queue() { if (!queued) { queued = true; requestAnimationFrame(update); } }
        measure();
        update();
        window.addEventListener('scroll', queue, { passive: true });
        window.addEventListener('resize', function () { measure(); queue(); });
        window.addEventListener('load', function () { measure(); queue(); });
    })();

    // ------------------------------------------------------------------ the pedometer: the steps you walk down the page

    (function () {
        var hero = document.querySelector('.hero');
        var finish = document.querySelector('#download');
        if (!hero || !finish) return;
        var words = lang === 'el'
            ? { steps: 'βήματα', done: 'βήματα! Τώρα και έξω;' }
            : { steps: 'steps', done: 'steps! Now take them outside?' };
        var meter = make('div', 'pedometer', body);
        meter.setAttribute('aria-hidden', 'true');
        var shoe = make('span', 'pedometer__shoe', meter);
        shoe.textContent = '👟';
        var count = make('b', 'pedometer__count', meter);
        var label = make('span', 'pedometer__label', meter);
        var stepsTaken = 0, lastY = window.scrollY, idle = 0, done = false, celebrated = false;
        var format = window.Intl && Intl.NumberFormat ? new Intl.NumberFormat(lang === 'el' ? 'el-GR' : 'en-GB') : { format: String };

        function render() {
            count.textContent = format.format(Math.round(stepsTaken));
            label.textContent = done ? words.done : words.steps;
        }
        render();

        window.addEventListener('scroll', function () {
            var y = window.scrollY;
            stepsTaken += Math.abs(y - lastY) / 7;
            lastY = y;
            meter.classList.toggle('is-shown', y > hero.offsetHeight * .55);
            meter.classList.add('is-walking');
            clearTimeout(idle);
            idle = setTimeout(function () { meter.classList.remove('is-walking'); }, 220);
            render();
        }, { passive: true });

        watch(finish, function (visible) {
            done = visible;
            meter.classList.toggle('is-done', visible);
            render();
            if (visible && !celebrated) {
                celebrated = true;
                setTimeout(function () {
                    var box = meter.getBoundingClientRect();
                    if (box.width) burst(box.left + box.width / 2, box.top, 22);
                }, 350);
            }
        }, '0px 0px -35% 0px');
    })();

    // ------------------------------------------------------------------ privacy: a turning privacy zone around the photo

    (function () {
        var photo = document.querySelector('.privacy .snap--round');
        if (!photo) return;
        var zone = make('div', 'zone');
        photo.parentNode.insertBefore(zone, photo);
        zone.appendChild(photo);
        var ring = make('span', 'zone__ring', zone);
        ring.setAttribute('aria-hidden', 'true');
        var ping = make('span', 'zone__ping', zone);
        ping.setAttribute('aria-hidden', 'true');
        var lock = make('span', 'zone__lock', zone);
        lock.setAttribute('aria-hidden', 'true');
        lock.textContent = '🔒';
    })();

    // ------------------------------------------------------------------ the Play buttons lean towards the pointer

    if (finePointer) document.querySelectorAll('.play-button').forEach(function (button) {
        button.addEventListener('pointermove', function (event) {
            var box = button.getBoundingClientRect();
            var x = (event.clientX - box.left - box.width / 2) * .25;
            var y = (event.clientY - box.top - box.height / 2) * .35;
            button.style.transform = 'translate(' + x.toFixed(1) + 'px, ' + y.toFixed(1) + 'px)';
        });
        button.addEventListener('pointerleave', function () { button.style.transform = ''; });
    });
})();
