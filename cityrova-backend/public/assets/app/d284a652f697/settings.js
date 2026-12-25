// Settings, in groups: the account (with changing the password), who sees and writes to me, notifications, the
// language, help. Every switch and list saves by itself; when it cannot, it goes back to what it was and says why.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycles are safe.

import { tr, languageChoice, setLanguage } from './i18n.js';
import { app, api, esc, show, goBack, isCurrent, siteUrl, store, signOut, fieldErrors, showPassword, Recorder, AppPlugin, DEBUG, endSession } from './app.js';
import { web } from './web.js';
import { sheet, forgetMe } from './social.js';
import { confirmSheet, tellSheet } from './leave.js';
import { pushToken, registerPush } from './notifications.js';
import { startIntro } from './walkthrough.js';
import { POST_VISIBILITY } from './posts.js';

/** A switch that keeps one privacy setting of the account; off until the server says how it stands. */
const toggle = (key, text) => `<div class="setting"><label class="switch"><input type="checkbox" data-setting="${key}" disabled><span>${text}</span></label></div>`;
const choice = (key, label, options) => `<div class="setting"><label>${label} <select data-setting="${key}" disabled>${
    Object.entries(options).map(([v, t]) => `<option value="${v}">${t}</option>`).join('')}</select></label></div>`;
const row = (go, icon, label) => `<button type="button" data-row="${go}"><span class="menu__main"><i class="menu__ico" aria-hidden="true">${icon}</i><span>${label}</span></span><span aria-hidden="true">›</span></button>`;

export function viewSettings() {
    app.innerHTML = `
        <button class="back" data-back>${tr('‹ Πίσω')}</button>
        <h1>${tr('Ρυθμίσεις')}</h1>
        ${DEBUG ? `<form id="settings">
            <label>${tr('Διακομιστής API')} <input name="api" type="url" value="${esc(store.api)}" required></label>
            <button class="button button--quiet" type="submit">${tr('Αποθήκευση')}</button>
        </form>` : ''}
        <div id="load-err"></div>

        <h2 class="section-title">${tr('Λογαριασμός')}</h2>
        <nav class="menu menu--tight" aria-label="${esc(tr('Λογαριασμός'))}">
            ${row('editProfile', '✏️', tr('Επεξεργασία προφίλ'))}
            ${row('password', '🔑', `<span id="pw-label">${tr('Αλλαγή κωδικού')}</span>`)}
        </nav>

        <h2 class="section-title">${tr('Απόρρητο και ασφάλεια')}</h2>
        <nav class="menu menu--tight" aria-label="${esc(tr('Απόρρητο και ασφάλεια'))}">${row('safety', '🛡️', tr('Κέντρο Ασφάλειας'))}</nav>
        <p class="muted small" style="margin-top:0.4rem">${tr('Ζώνες απορρήτου, σίγαση και αποκλεισμοί, τα δεδομένα σου και διαγραφή λογαριασμού.')}</p>
        ${choice('allow_messages_from', tr('Ποιοι μου στέλνουν μηνύματα'), { buddies: tr('Μόνο οι Walking Buddies μου'), following: tr('Όσοι ακολουθώ'), nobody: tr('Κανείς') })}
        ${choice('default_post_visibility', tr('Ποιος βλέπει τις νέες αναρτήσεις μου'), POST_VISIBILITY)}
        <p class="muted small" style="margin-top:0.3rem">${tr('Το αλλάζεις και σε κάθε ανάρτηση ξεχωριστά.')}</p>
        ${toggle('allow_live_cheers', tr('Cheers: όσο περπατάω, οι Walking Buddies μου μπορούν να το βλέπουν και να μου στέλνουν ένα μπράβο. Το ανοίγεις σε κάθε βόλτα.'))}
        ${toggle('contribute_city_heatmap', tr('Συμμετοχή στον χάρτη της πόλης. Οι βόλτες σου μετρούν ανώνυμα, μόνο σε περιοχές με τουλάχιστον 5 περιπατητές και χωρίς την αρχή ή το τέλος τους.'))}

        <h2 class="section-title">${tr('Ειδοποιήσεις και υπενθυμίσεις')}</h2>
        ${web ? `<p class="muted small">${tr('Οι ειδοποιήσεις φτάνουν μόνο στην εφαρμογή Android, όχι στον browser. Οι επιλογές ισχύουν για όλες τις συσκευές σου.')}</p>` : ''}
        ${toggle('allow_walk_pings', tr('Ειδοποίηση όταν ένας Walking Buddy ρωτά «Πάμε μια βόλτα;»'))}
        ${toggle('monthly_recap', tr('Ειδοποίηση στην αρχή κάθε μήνα με τον μήνα μου'))}
        ${toggle('city_battle_nudges', tr('Ειδοποίηση όταν η πόλη μου πλησιάζει την από πάνω στη μάχη των πόλεων'))}
        ${toggle('show_memories', tr('Να μου θυμίζει στη ροή παλιές βόλτες με Walking Buddies. Τις βλέπω μόνο εγώ.'))}

        <h2 class="section-title">${tr('Γλώσσα')}</h2>
        <select id="lang" aria-label="${esc(tr('Γλώσσα'))}">
            <option value="">${tr('Όπως η συσκευή')}</option>
            <option value="el" lang="el">Ελληνικά</option>
            <option value="en" lang="en">English</option>
        </select>

        <h2 class="section-title">${tr('Βοήθεια')}</h2>
        <nav class="menu menu--tight" data-support aria-label="${esc(tr('Βοήθεια'))}">
            ${row('features', '🧭', tr('Τι μπορώ να κάνω εδώ'))}
            ${row('intro', '💡', tr('Δες ξανά την ξενάγηση της εφαρμογής'))}
            ${[['💬', siteUrl('/help'), tr('Βοήθεια και συχνές ερωτήσεις')], ['✉️', siteUrl('/about') + '#contact', tr('Επικοινωνία')],
        ['📄', siteUrl('/terms'), tr('Όροι χρήσης')], ['🔒', siteUrl('/privacy'), tr('Πολιτική απορρήτου')]].map(([icon, url, label]) => `
            <a href="${esc(url)}" target="_blank" rel="noopener"><span class="menu__main"><i class="menu__ico" aria-hidden="true">${icon}</i><span>${esc(label)}</span></span><span aria-hidden="true">↗</span></a>`).join('')}
        </nav>
        <div class="stack-buttons" style="margin-top:1.8rem"><button class="button button--quiet" data-signout>${tr('Αποσύνδεση')}</button>
            <button class="button button--danger" data-signout-all>${tr('Αποσύνδεση από όλες τις συσκευές')}</button></div>
        <p class="error" id="signout-err" role="alert"></p>
        <p class="muted small" id="app-version" style="margin-top:1.5rem">CITYROVA${web ? ` ${esc(web.app)} web (${esc(web.version.slice(0, 7))})` : ''}</p>
        <p class="muted small">${tr('Οι φωτογραφίες στα μενού είναι από το Pexels, και κάποιες φτιάχτηκαν με AI.')}</p>`;
    // The version this build was made with (build.gradle), and its number in brackets.
    AppPlugin?.getInfo().then((i) => {
        const line = app.querySelector('#app-version');
        if (line) line.textContent = `CITYROVA ${i.version} (${i.build})`;
    }).catch(() => { /* the name alone */ });
    app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
    let hasPassword = true;
    const rows = { password: () => passwordSheet(hasPassword), intro: startIntro };
    app.querySelectorAll('[data-row]').forEach((b) => b.addEventListener('click', () => (rows[b.dataset.row] ?? (() => show(b.dataset.row)))()));
    const lang = app.querySelector('#lang');
    lang.value = languageChoice();
    lang.addEventListener('change', () => setLanguage(lang.value));

    const controls = [...app.querySelectorAll('[data-setting]')];
    const set = (el, v) => {
        if (el.type === 'checkbox') el.checked = v !== false;
        else if (v) el.value = v;
        el.dataset.saved = el.value; // what a choice goes back to when it is not saved
    };
    const load = async () => {
        const out = app.querySelector('#load-err');
        out.innerHTML = '';
        try {
            const me = (await api('/profile/me')).data;
            if (!isCurrent('settings')) return;
            for (const el of controls) {
                set(el, me.privacy?.[el.dataset.setting]);
                el.disabled = false;
            }
            hasPassword = me.has_password !== false;
            if (!hasPassword) app.querySelector('#pw-label').textContent = tr('Βάλε κωδικό');
        } catch (e) {
            if (!isCurrent('settings')) return;
            out.innerHTML = `<div class="notice" role="alert"><p>${tr('Οι ρυθμίσεις σου δεν φόρτωσαν, οπότε δεν αλλάζουν τώρα.')} ${esc(e.message)}</p>
                <div class="row"><button type="button" class="button button--quiet" data-again>${tr('Δοκίμασε ξανά')}</button></div></div>`;
            out.querySelector('[data-again]').addEventListener('click', load);
        }
    };
    load();
    for (const el of controls) {
        const key = el.dataset.setting;
        el.addEventListener('change', async () => {
            const box = el.closest('.setting');
            const value = el.type === 'checkbox' ? el.checked : el.value;
            box.querySelector('.error')?.remove();
            el.disabled = true;
            try {
                const r = await api('/profile/me/privacy', { method: 'PATCH', body: { [key]: value } });
                set(el, r.data.privacy?.[key]);
                forgetMe(); // the copy kept for the other screens has the old setting
                if (key === 'allow_live_cheers' && !el.checked) store.liveCheers = false;
            } catch (e) {
                if (el.type === 'checkbox') el.checked = !value;
                else el.value = el.dataset.saved;
                box.insertAdjacentHTML('beforeend', `<p class="error small" role="alert">${tr('Δεν αποθηκεύτηκε.')} ${esc(e.message)}</p>`);
            } finally {
                el.disabled = false;
            }
        });
    }

    app.querySelector('#settings')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        store.api = String(new FormData(e.target).get('api')).replace(/\/+$/, '');
        await Recorder?.configure({ apiBase: store.api, token: store.tokens?.access_token });
        show('settings');
    });
    app.querySelector('[data-signout]').addEventListener('click', async () => {
        if (store.tokens?.refresh_token) endSession(store.tokens.refresh_token, pushToken());
        signOut();
    });
    app.querySelector('[data-signout-all]').addEventListener('click', async (e) => {
        const btn = e.currentTarget;
        const ok = await confirmSheet({
            title: tr('Αποσύνδεση από όλες τις συσκευές;'), text: tr('Και από αυτήν. Θα χρειαστεί να συνδεθείς ξανά παντού.'),
            yes: tr('Αποσύνδεση'), danger: true,
        });
        if (!ok) return;
        btn.disabled = true;
        try {
            await api('/auth/logout-all', { method: 'POST', retry: false });
            signOut();
        } catch (error) {
            app.querySelector('#signout-err').textContent = error.message;
            btn.disabled = false;
        }
    });
}

/**
 * A new password (or a first one, for an account made with Google). The server signs out every device and answers
 * with a new session for this one, so the person here stays signed in.
 */
function passwordSheet(hasPassword) {
    const el = sheet(`<form novalidate>
        <h2>${hasPassword ? tr('Αλλαγή κωδικού') : tr('Βάλε κωδικό')}</h2>
        <p class="muted small">${hasPassword ? tr('Οι άλλες συσκευές σου θα αποσυνδεθούν.') : tr('Με κωδικό μπαίνεις και με το email σου, χωρίς Google.')}</p>
        ${hasPassword ? `<label>${tr('Ο κωδικός που έχεις τώρα')} <input name="current_password" type="password" autocomplete="current-password" required></label>` : ''}
        <label>${tr('Νέος κωδικός')} <input name="password" type="password" autocomplete="new-password" minlength="10" maxlength="128" required>
            <small class="muted">${tr('Τουλάχιστον 10 χαρακτήρες.')}</small></label>
        <p class="error" role="alert" data-err></p>
        <div class="row"><button class="button button--route" type="submit">${tr('Αποθήκευση')}</button>
            <button class="button button--quiet" type="button" data-close>${tr('Άκυρο')}</button></div>
    </form>`);
    const form = el.querySelector('form');
    const out = el.querySelector('[data-err]');
    showPassword(form);
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        out.textContent = '';
        const body = { password: form.password.value };
        if (hasPassword) body.current_password = form.current_password.value;
        const local = {};
        if (hasPassword && !body.current_password) local.current_password = tr('Γράψε τον κωδικό που έχεις τώρα.');
        if (body.password.length < 10) local.password = tr('Τουλάχιστον 10 χαρακτήρες.');
        if (fieldErrors(form, local)) return;
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            const r = await api('/profile/me/password', { method: 'POST', body });
            store.tokens = r.data.tokens;
            await Recorder?.setToken({ token: store.tokens.access_token });
            registerPush();
            forgetMe();
            el.remove();
            if (isCurrent('settings') && !hasPassword) show('settings'); // its row now says "Change password"
            if (hasPassword) tellSheet(tr('Ο κωδικός άλλαξε'), tr('Από εδώ και πέρα συνδέεσαι με τον νέο.'));
            else tellSheet(tr('Ο κωδικός αποθηκεύτηκε'), tr('Μπαίνεις πια και με το email σου.'));
        } catch (x) {
            if (!fieldErrors(form, x.fields)) out.textContent = x.message;
            btn.disabled = false;
        }
    });
}
