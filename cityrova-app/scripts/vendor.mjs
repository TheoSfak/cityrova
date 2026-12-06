// Copies the browser files the WebView loads from www/vendor (no bundler in this app).
import fs from 'fs';
const copy = (from, to) => { fs.mkdirSync(to.replace(/\/[^/]+$/, ''), { recursive: true }); fs.copyFileSync(from, to); };
copy('node_modules/@capacitor/core/dist/capacitor.js', 'www/vendor/capacitor.js');
for (const f of ['leaflet.js', 'leaflet.css', 'images/layers.png', 'images/layers-2x.png', 'images/marker-icon.png', 'images/marker-icon-2x.png', 'images/marker-shadow.png']) {
  copy(`node_modules/leaflet/dist/${f}`, `www/vendor/leaflet/${f}`);
}
copy('node_modules/leaflet/LICENSE', 'www/vendor/leaflet/LICENSE');
console.log('vendor files copied');
