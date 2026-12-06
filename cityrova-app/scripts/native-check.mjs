// Checks that Android and iOS offer the web layer the same native plugins: every method www/*.js calls
// on WalkRecorder or Links exists in the Kotlin plugin (@PluginMethod) and in the Swift one
// (CAPPluginMethod + @objc func), both register under the same JavaScript name, both apps register
// the plugins, and the iOS project declares what recording and links need. It reads source text only:
// it does not compile the Swift (that needs a Mac with Xcode).
// Run: node scripts/native-check.mjs   (exit 1 on any problem)

import { readFileSync, readdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const read = (p) => readFileSync(join(root, p), 'utf8');
const problems = [];

const plugins = [
    { js: 'WalkRecorder', variable: 'Recorder', kotlin: 'android/app/src/main/java/gr/cityrova/app/walk/WalkRecorderPlugin.kt', swift: 'ios/App/App/Walk/WalkRecorderPlugin.swift' },
    { js: 'Links', variable: 'Links', kotlin: 'android/app/src/main/java/gr/cityrova/app/links/LinksPlugin.kt', swift: 'ios/App/App/Links/LinksPlugin.swift' },
];
// Provided by Capacitor's plugin base classes on both platforms.
const BUILT_IN = new Set(['addListener', 'removeAllListeners']);

const web = readdirSync(join(root, 'www')).filter((f) => f.endsWith('.js')).map((f) => read('www/' + f)).join('\n');

for (const p of plugins) {
    const kt = read(p.kotlin);
    const sw = read(p.swift);
    if (!kt.includes(`name = "${p.js}"`)) problems.push(`${p.kotlin}: not registered as "${p.js}"`);
    if (!sw.includes(`jsName = "${p.js}"`)) problems.push(`${p.swift}: jsName is not "${p.js}"`);
    if (!web.includes(`registerPlugin('${p.js}')`)) problems.push(`www: does not register "${p.js}"`);

    const ktMethods = new Set([...kt.matchAll(/@PluginMethod\s+fun\s+(\w+)/g)].map((m) => m[1]));
    // checkPermissions / requestPermissions come from Capacitor's Plugin class on Android.
    if (kt.includes('permissions = [')) ['checkPermissions', 'requestPermissions'].forEach((m) => ktMethods.add(m));
    const swDeclared = new Set([...sw.matchAll(/CAPPluginMethod\(name:\s*"(\w+)"/g)].map((m) => m[1]));
    const swFuncs = new Set([...sw.matchAll(/@objc\s+(?:override\s+)?(?:public\s+)?func\s+(\w+)\(_ call: CAPPluginCall\)/g)].map((m) => m[1]));

    for (const m of swDeclared) if (!swFuncs.has(m)) problems.push(`${p.swift}: "${m}" is declared but has no @objc func ${m}(_ call:)`);
    for (const m of swFuncs) if (!swDeclared.has(m)) problems.push(`${p.swift}: @objc func ${m} is not in pluginMethods`);
    for (const m of ktMethods) if (!swDeclared.has(m)) problems.push(`${p.js}.${m}: on Android, missing on iOS`);
    for (const m of swDeclared) if (!ktMethods.has(m)) problems.push(`${p.js}.${m}: on iOS, missing on Android`);

    const called = new Set([...web.matchAll(new RegExp(`\\b${p.variable}\\??\\.(\\w+)\\(`, 'g'))].map((m) => m[1]));
    for (const m of called) {
        if (BUILT_IN.has(m)) continue;
        if (!ktMethods.has(m)) problems.push(`www calls ${p.js}.${m}, Android has no such method`);
        if (!swDeclared.has(m)) problems.push(`www calls ${p.js}.${m}, iOS has no such method`);
    }
}

// Both apps register the plugins.
const activity = read('android/app/src/main/java/gr/cityrova/app/MainActivity.java');
const bridge = read('ios/App/App/CityrovaViewController.swift');
for (const cls of ['WalkRecorderPlugin', 'LinksPlugin']) {
    if (!activity.includes(`registerPlugin(${cls}.class)`)) problems.push(`MainActivity does not register ${cls}`);
    if (!bridge.includes(`registerPluginInstance(${cls}())`)) problems.push(`CityrovaViewController does not register ${cls}`);
}
if (!read('ios/App/App/CapacitorView.swift').includes('CityrovaViewController()')) problems.push('CapacitorView does not use CityrovaViewController');

// The iOS project: every Swift file is compiled, and the plist/entitlements declare what is needed.
const pbx = read('ios/App/App.xcodeproj/project.pbxproj');
const swiftFiles = (dir) => readdirSync(join(root, dir), { withFileTypes: true }).flatMap((e) =>
    e.isDirectory() ? (e.name === 'public' ? [] : swiftFiles(join(dir, e.name))) : e.name.endsWith('.swift') ? [e.name] : []);
for (const f of swiftFiles('ios/App/App')) {
    if (!pbx.includes(`/* ${f} in Sources */,`)) problems.push(`ios: ${f} is not in the App target's Sources`);
}
const plist = read('ios/App/App/Info.plist');
for (const key of ['NSLocationWhenInUseUsageDescription', 'NSCameraUsageDescription', 'NSPhotoLibraryAddUsageDescription', 'CityrovaApiBase', 'CityrovaLinkHost']) {
    if (!plist.includes(`<key>${key}</key>`)) problems.push(`Info.plist: no ${key}`);
}
if (!/<key>UIBackgroundModes<\/key>\s*<array>\s*<string>location<\/string>/.test(plist)) problems.push('Info.plist: no "location" background mode (recording would stop with the screen off)');
if (/NSLocationAlways/.test(plist)) problems.push('Info.plist: asks for "Always" location; recording needs only "When In Use"');
for (const lang of ['en', 'el']) {
    const strings = read(`ios/App/App/${lang}.lproj/InfoPlist.strings`);
    for (const key of ['NSLocationWhenInUseUsageDescription', 'NSCameraUsageDescription', 'NSPhotoLibraryAddUsageDescription']) {
        if (!strings.includes(`"${key}"`)) problems.push(`${lang}.lproj/InfoPlist.strings: no ${key}`);
    }
}
if (!read('ios/App/App/App.entitlements').includes('applinks:$(CITYROVA_LINK_HOST)')) problems.push('App.entitlements: no applinks domain');
if (!pbx.includes('CODE_SIGN_ENTITLEMENTS = App/App.entitlements;')) problems.push('pbxproj: entitlements not used');

if (problems.length) {
    console.error(problems.join('\n'));
    console.error(`\n${problems.length} problem(s)`);
    process.exit(1);
}
console.log('native ok: Android and iOS expose the same WalkRecorder and Links methods the app calls');
