// Before building a release for Google Play: what the owner's accounts have put on this machine, and what is
// still missing. The server has its own report (php bin/console.php preflight); docs/OWNER_SWITCH_ON.md says
// where each thing comes from.
//   upload key      android/keystore.properties and the keystore it names (prints the key's fingerprints)
//   Firebase push   android/app/google-services.json, for gr.cityrova.app
//   Google sign-in  cityrovaGoogleClientId (gradle.properties, ~/.gradle/gradle.properties or the environment)
// It never prints a password or a key. Exit 1 when something is wrong or the release cannot be signed.
// Run: npm run release-check    (--android DIR checks another copy of the android folder; used by its test)

import { existsSync, readFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { dirname, isAbsolute, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';

const PACKAGE = 'gr.cityrova.app';
const GOOGLE_CLIENT_ID = /^[0-9]+-[a-z0-9]+\.apps\.googleusercontent\.com$/;

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const argAt = process.argv.indexOf('--android');
const android = argAt > 0 ? resolve(process.argv[argAt + 1]) : join(root, 'android');

const rows = [];
let blocking = 0;
// state: set | missing | wrong. A wrong one always blocks; a missing one blocks when the release needs it.
const report = (name, state, detail, requiredForRelease) => {
    const blocks = state === 'wrong' || (state === 'missing' && requiredForRelease);
    blocking += blocks ? 1 : 0;
    rows.push(`  ${state.padEnd(8)} ${name}  (${detail})${blocks ? '  <- blocks the release' : ''}`);
};
const properties = (file) => {
    const out = {};
    if (!existsSync(file)) return out;
    for (const line of readFileSync(file, 'utf8').split(/\r?\n/)) {
        const m = line.match(/^\s*([^#!=:\s][^=:]*?)\s*[=:]\s*(.*?)\s*$/);
        if (m) out[m[1]] = m[2];
    }
    return out;
};

// The upload key.
const keystoreProps = join(android, 'keystore.properties');
const ks = properties(keystoreProps);
let fingerprints = null;
if (!existsSync(keystoreProps)) {
    report('Upload key: android/keystore.properties', 'missing', 'the release bundle would be unsigned', true);
} else {
    const emptyFields = ['storeFile', 'storePassword', 'keyAlias', 'keyPassword'].filter((k) => !ks[k]);
    // Gradle reads storeFile relative to android/ (rootProject.file).
    const store = ks.storeFile ? (isAbsolute(ks.storeFile) ? ks.storeFile : join(android, ks.storeFile)) : '';
    if (emptyFields.length) {
        report('Upload key: android/keystore.properties', 'wrong', `empty: ${emptyFields.join(', ')}`, true);
    } else if (!existsSync(store)) {
        report('Upload key: android/keystore.properties', 'wrong', `no keystore at ${store}`, true);
    } else {
        const keytool = [
            process.env.JAVA_HOME && join(process.env.JAVA_HOME, 'bin', process.platform === 'win32' ? 'keytool.exe' : 'keytool'),
            'C:\\Program Files\\Android\\Android Studio\\jbr\\bin\\keytool.exe',
            '/Applications/Android Studio.app/Contents/jbr/Contents/Home/bin/keytool',
        ].find((p) => p && existsSync(p)) || 'keytool';
        // The password goes through the environment, never the command line.
        const run = spawnSync(keytool, ['-list', '-v', '-keystore', store, '-alias', ks.keyAlias, '-storepass:env', 'CITYROVA_STOREPASS'], {
            env: { ...process.env, CITYROVA_STOREPASS: ks.storePassword }, encoding: 'utf8',
        });
        const text = `${run.stdout || ''}`;
        const sha256 = text.match(/SHA256:\s*([0-9A-F:]{95})/);
        const sha1 = text.match(/SHA1:\s*([0-9A-F:]{59})/);
        if (run.error) {
            report('Upload key: android/keystore.properties', 'set', `keystore found; keytool not found, fingerprints not read`, true);
        } else if (run.status !== 0 || !sha256) {
            report('Upload key: android/keystore.properties', 'wrong', `keytool could not open alias "${ks.keyAlias}" with the store password`, true);
        } else {
            report('Upload key: android/keystore.properties', 'set', `alias ${ks.keyAlias}`, true);
            fingerprints = { sha256: sha256[1], sha1: sha1 ? sha1[1] : '' };
        }
    }
}

// Firebase push.
const servicesFile = join(android, 'app', 'google-services.json');
let firebaseProject = '';
if (!existsSync(servicesFile)) {
    report('Firebase push: android/app/google-services.json', 'missing', 'the app is built without push notifications', false);
} else {
    let json = null;
    try { json = JSON.parse(readFileSync(servicesFile, 'utf8')); } catch { /* reported below */ }
    const packages = (json?.client || []).map((c) => c?.client_info?.android_client_info?.package_name).filter(Boolean);
    firebaseProject = json?.project_info?.project_id || '';
    if (!json) {
        report('Firebase push: android/app/google-services.json', 'wrong', 'not a JSON file', false);
    } else if (!packages.includes(PACKAGE)) {
        report('Firebase push: android/app/google-services.json', 'wrong', `has no Android app ${PACKAGE} (it has: ${packages.join(', ') || 'none'})`, false);
    } else {
        report('Firebase push: android/app/google-services.json', 'set', `project ${firebaseProject}`, false);
    }
}

// Google sign-in: the same lookup order as Gradle (environment, then the user's, then the project's properties).
const gradleHome = process.env.GRADLE_USER_HOME || join(homedir(), '.gradle');
const clientSources = [
    ['the environment', process.env.ORG_GRADLE_PROJECT_cityrovaGoogleClientId],
    [join(gradleHome, 'gradle.properties'), properties(join(gradleHome, 'gradle.properties')).cityrovaGoogleClientId],
    ['android/gradle.properties', properties(join(android, 'gradle.properties')).cityrovaGoogleClientId],
];
const [clientFrom, clientId] = clientSources.find(([, v]) => v) || ['', ''];
if (!clientId) {
    report('Google sign-in: cityrovaGoogleClientId', 'missing', 'the app shows no Google button; or pass -PcityrovaGoogleClientId=…', false);
} else if (!GOOGLE_CLIENT_ID.test(clientId)) {
    report('Google sign-in: cityrovaGoogleClientId', 'wrong', `from ${clientFrom}: not …apps.googleusercontent.com`, false);
} else {
    report('Google sign-in: cityrovaGoogleClientId', 'set', `${clientId}, from ${clientFrom}`, false);
}

const gradle = readFileSync(join(android, 'app', 'build.gradle'), 'utf8');
const version = `${gradle.match(/versionName\s+"([^"]+)"/)?.[1] || '?'} (versionCode ${gradle.match(/versionCode\s+(\d+)/)?.[1] || '?'})`;

console.log(`Release ${version}: what this machine has for Google Play`);
console.log(rows.join('\n'));
console.log('\nOn the server (php bin/console.php preflight), these must match:');
if (fingerprints) {
    console.log(`  upload key SHA-256  ${fingerprints.sha256}`);
    console.log('                      goes into ANDROID_SHA256_FINGERPRINTS, next to the app signing key from Play Console');
    if (fingerprints.sha1) console.log(`  upload key SHA-1    ${fingerprints.sha1}  (Google Cloud: the Android OAuth client for internal tests)`);
}
if (firebaseProject) console.log(`  FCM_PROJECT_ID      ${firebaseProject}`);
if (clientId && GOOGLE_CLIENT_ID.test(clientId)) console.log(`  GOOGLE_CLIENT_IDS   must include ${clientId}`);
if (!fingerprints && !firebaseProject && !clientId) console.log('  (nothing set up on this machine yet)');
console.log(blocking ? `\n${blocking} problem(s) block the release.` : '\nReady to build the release bundle.');
process.exit(blocking ? 1 : 0);
