// City Explorer map: the aggregated heat cells (levels 1–5, no counts) and the curated routes, drawn
// with Leaflet from the inert JSON the page embeds. Colours come from site.css (class names), and
// popups are built as DOM nodes, never from HTML strings. The background is the vector map (MapLibre
// inside Leaflet, OpenFreeMap by default), loaded only here; without WebGL2, or if it fails, raster tiles.
(function () {
    var el = document.getElementById('explore-map');
    var dataEl = document.getElementById('explore-data');
    if (!el || !dataEl || typeof L === 'undefined') return;
    var data;
    try { data = JSON.parse(dataEl.textContent); } catch (e) { return; }
    var vendor = new URL('../vendor/maplibre/', document.currentScript.src);
    el.textContent = '';
    el.classList.add('is-live');

    var tiles = data.tiles;
    var map = L.map(el, { scrollWheelZoom: false, zoomControl: true, attributionControl: true, maxZoom: tiles.max_zoom });

    // Credits ({text, url} pairs) as the HTML Leaflet's attribution control takes, built as DOM nodes.
    function credits(list) {
        var box = document.createElement('span');
        list.forEach(function (c, i) {
            var part = document.createElement(c.url ? 'a' : 'span');
            if (c.url) { part.href = c.url; part.rel = 'noopener'; }
            part.textContent = c.text;
            if (i) box.append(' ');
            box.append(part);
        });
        return box.innerHTML;
    }
    function raster() {
        L.tileLayer(tiles.tile_url, { maxZoom: tiles.max_zoom, attribution: credits([{ text: tiles.attribution, url: tiles.attribution_url }]) }).addTo(map);
    }
    function webgl2() {
        try {
            var gl = document.createElement('canvas').getContext('webgl2');
            var lose = gl && gl.getExtension('WEBGL_lose_context');
            if (lose) lose.loseContext();
            return !!gl;
        } catch (e) { return false; }
    }
    // Place and street names in the page's language, the local name when there is none.
    function localize(style) {
        var name = data.lang === 'el'
            ? ['coalesce', ['get', 'name:el'], ['get', 'name']]
            : ['coalesce', ['get', 'name:en'], ['get', 'name:latin'], ['get', 'name']];
        (style.layers || []).forEach(function (layer) {
            var field = layer.layout && layer.layout['text-field'];
            if (field && /["{]name[:_"}]/.test(JSON.stringify(field))) layer.layout['text-field'] = name;
        });
        return style;
    }
    function load(tag, attrs) {
        return new Promise(function (resolve, reject) {
            var node = Object.assign(document.createElement(tag), attrs);
            node.onload = resolve;
            node.onerror = function () { reject(new Error(attrs.src || attrs.href)); };
            document.head.append(node);
        });
    }

    if (!tiles.style_url || !webgl2()) {
        raster();
    } else {
        Promise.all([import(new URL('maplibre-gl.js', vendor).href), fetch(tiles.style_url)]).then(function (got) {
            if (!got[1].ok) throw new Error('map style ' + got[1].status);
            got[0].setWorkerUrl(new URL('maplibre-gl-worker.js', vendor).href);
            window.maplibregl = got[0];
            return Promise.all([
                got[1].json(),
                load('script', { src: new URL('leaflet-maplibre-gl.js', vendor).href }),
                load('link', { rel: 'stylesheet', href: new URL('maplibre-gl.css', vendor).href }),
            ]);
        }).then(function (got) {
            L.maplibreGL({ style: localize(got[0]), maxZoom: tiles.max_zoom, attributionControl: { customAttribution: credits(tiles.style_attribution || []) } }).addTo(map);
        }).catch(function (e) {
            if (window.console) console.warn('Vector map unavailable, using raster tiles', e);
            raster();
        });
    }

    var bounds = L.latLngBounds([]);
    (data.cells || []).forEach(function (c) {
        var poly = L.polygon(c.b, { className: 'heat heat--' + c.l, interactive: false });
        poly.addTo(map);
        bounds.extend(poly.getBounds());
    });
    (data.routes || []).forEach(function (r) {
        var group = [];
        r.lines.forEach(function (line) {
            group.push(L.polyline(line, { className: 'explore-route__casing', interactive: false }));
            group.push(L.polyline(line, { className: 'explore-route' }));
        });
        var layer = L.featureGroup(group).addTo(map);
        var start = r.lines[0] && r.lines[0][0];
        if (start) L.circleMarker(start, { radius: 6, className: 'explore-route__start' }).addTo(layer);
        var box = document.createElement('div');
        box.className = 'explore-popup';
        var title = document.createElement('strong');
        title.textContent = r.title || '';
        var meta = document.createElement('span');
        meta.textContent = r.km + ' km';
        var link = document.createElement('a');
        link.href = r.url;
        link.textContent = data.labels.open;
        box.append(title, meta, link);
        layer.bindPopup(box);
        bounds.extend(layer.getBounds());
    });

    if (bounds.isValid()) {
        map.fitBounds(bounds, { padding: [24, 24], maxZoom: 16 });
    } else if (data.center) {
        map.setView([data.center.lat, data.center.lng], 13);
    } else {
        map.setView([38.2, 23.7], 6);
    }
    // Let the page scroll past the map; zooming by wheel only after the map is clicked.
    map.once('focus', function () { map.scrollWheelZoom.enable(); });
    map.on('click', function () { map.scrollWheelZoom.enable(); });
})();
