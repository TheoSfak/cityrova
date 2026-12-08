// Copies the browser files the WebView loads from www/vendor (no bundler in this app). The MapLibre files
// also go to the website's public/assets/vendor, which serves the same City Explorer map.
import fs from 'fs';
const copy = (from, to) => { fs.mkdirSync(to.replace(/\/[^/]+$/, ''), { recursive: true }); fs.copyFileSync(from, to); };
copy('node_modules/@capacitor/core/dist/capacitor.js', 'www/vendor/capacitor.js');
for (const f of ['leaflet.js', 'leaflet.css', 'images/layers.png', 'images/layers-2x.png', 'images/marker-icon.png', 'images/marker-icon-2x.png', 'images/marker-shadow.png']) {
  copy(`node_modules/leaflet/dist/${f}`, `www/vendor/leaflet/${f}`);
}
copy('node_modules/leaflet/LICENSE', 'www/vendor/leaflet/LICENSE');

// MapLibre (the vector map) and its Leaflet layer. MapLibre 6 ships ES modules as .mjs; they are served
// as .js, which every server and the Android WebView type as JavaScript (the app sets the worker's URL
// itself). The source map comments go, since the maps are not shipped.
const maplibre = {
  'maplibre-gl/dist/maplibre-gl.mjs': 'maplibre-gl.js',
  'maplibre-gl/dist/maplibre-gl-worker.mjs': 'maplibre-gl-worker.js',
  'maplibre-gl/dist/maplibre-gl.css': 'maplibre-gl.css',
  'maplibre-gl/LICENSE.txt': 'LICENSE.txt',
  '@maplibre/maplibre-gl-leaflet/leaflet-maplibre-gl.js': 'leaflet-maplibre-gl.js',
  '@maplibre/maplibre-gl-leaflet/LICENSE': 'LICENSE-leaflet-maplibre-gl.txt',
};
for (const dir of ['www/vendor/maplibre', '../cityrova-backend/public/assets/vendor/maplibre']) {
  for (const [from, to] of Object.entries(maplibre)) {
    copy(`node_modules/${from}`, `${dir}/${to}`);
    if (to.endsWith('.js')) {
      const file = `${dir}/${to}`;
      fs.writeFileSync(file, fs.readFileSync(file, 'utf8').replace(/\n\/\/# sourceMappingURL=\S+\s*$/, '\n'));
    }
  }
}
console.log('vendor files copied');
