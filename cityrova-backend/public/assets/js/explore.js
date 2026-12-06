// City Explorer map: the aggregated heat cells (levels 1–5, no counts) and the curated routes, drawn
// with Leaflet from the inert JSON the page embeds. Colours come from site.css (class names), and
// popups are built as DOM nodes, never from HTML strings.
(function () {
    var el = document.getElementById('explore-map');
    var dataEl = document.getElementById('explore-data');
    if (!el || !dataEl || typeof L === 'undefined') return;
    var data;
    try { data = JSON.parse(dataEl.textContent); } catch (e) { return; }
    el.textContent = '';
    el.classList.add('is-live');

    var map = L.map(el, { scrollWheelZoom: false, zoomControl: true, attributionControl: true });
    var attribution = document.createElement('a');
    attribution.href = data.tiles.attribution_url;
    attribution.rel = 'noopener';
    attribution.textContent = data.tiles.attribution;
    L.tileLayer(data.tiles.url, { maxZoom: data.tiles.max_zoom, attribution: attribution.outerHTML }).addTo(map);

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
