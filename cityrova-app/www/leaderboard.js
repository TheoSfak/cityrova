// The city ranking: a card on Discover with where you stand this month, and the sheet to join it under a
// pseudonym (also reached from Settings). The full ranking lives on the city's page at cityrova.gr.
import { tr } from './i18n.js';
import { api, esc, cityName, onLeave, fieldErrors } from './app.js';
import { shareButton, monthLabel, kmText } from './sharecard.js';

const fmtKm = (km) => Number(km || 0).toLocaleString(undefined, { maximumFractionDigits: 1 });

function sheetOf(html) {
    document.querySelector('.sheet')?.remove();
    const el = document.createElement('div');
    el.className = 'sheet';
    el.innerHTML = `<div class="sheet__body" role="dialog">${html}</div>`;
    document.body.append(el);
    el.addEventListener('click', (e) => { if (e.target === el || e.target.closest('[data-close]')) el.remove(); });
    onLeave(() => el.remove());
    return el;
}

/** Discover: fills the box with the city ranking card; hidden when the person has no city. */
export function rankingCard(box) {
    api('/leaderboard').then((r) => {
        if (!box.isConnected) return;
        const d = r.data;
        if (!d.city) return;
        const me = d.me;
        const name = me.name ? `«${esc(me.name)}»` : '';
        let line;
        if (!me.opted_in) {
            line = tr('Μπες στην κατάταξη της πόλης με ψευδώνυμο και δες σε ποια θέση είσαι. Αυτόν τον μήνα έχεις {km} km εδώ.', { km: fmtKm(me.km) });
        } else if (me.rank) {
            line = `<strong class="ranking-card__rank">#${me.rank}</strong> ${tr('με {km} km αυτόν τον μήνα, ως {name}.', { km: fmtKm(me.km), name })}`;
        } else if (!d.ranking.published) {
            line = tr('Είσαι μέσα ως {name}. Η κατάταξη εμφανίζεται μόλις μπουν {k} περπατητές της πόλης.', { name, k: d.ranking.min_walkers });
        } else {
            line = tr('Είσαι μέσα ως {name}. Περπάτησε στην πόλη αυτόν τον μήνα για να μπεις στη λίστα.', { name });
        }
        box.hidden = false;
        box.innerHTML = `<div class="section-head"><h2 class="section-title">🏆 ${tr('Κατάταξη')} · ${esc(cityName(d.city))}</h2></div>
            <div class="ranking-card">
                <p>${line}</p>
                <div class="row">
                    <button type="button" class="button button--route" data-web>${tr('Δες την κατάταξη')} ↗</button>
                    <button type="button" class="button button--quiet" data-join>${me.opted_in ? tr('Ρυθμίσεις') : tr('Μπες στην κατάταξη')}</button>
                    ${me.rank ? `<button type="button" class="button button--quiet" data-share>📤 ${tr('Μοιράσου')}</button>` : ''}
                </div>
                <p class="error small" data-share-out role="alert"></p>
            </div>`;
        // The card shows the ranking pseudonym, as the city page does; never the name.
        shareButton(box.querySelector('[data-share]'), box.querySelector('[data-share-out]'), {
            file: 'ranking-' + d.city.slug, dialogTitle: tr('Μοιράσου τη θέση σου'),
            kicker: tr('Κατάταξη · {city}', { city: cityName(d.city) }),
            big: '#' + me.rank, title: me.name ? '«' + me.name + '»' : cityName(d.city),
            lines: [tr('{km} αυτόν τον μήνα', { km: kmText(me.km) }), monthLabel()],
            footer: tr('Περπάτα κι εσύ στην πόλη σου'),
            link: d.web_url,
        });
        box.querySelector('[data-web]').addEventListener('click', () => window.open(d.web_url, '_blank'));
        box.querySelector('[data-join]').addEventListener('click', () => rankingSheet(() => rankingCard(box)));
    }).catch(() => {});
}

/** Join or leave the ranking and pick the pseudonym. onDone runs after a save. */
export async function rankingSheet(onDone) {
    const me = (await api('/profile/me')).data;
    const p = me.privacy || {};
    const el = sheetOf(`<h2>🏆 ${tr('Κατάταξη της πόλης')}</h2>
        <p class="muted small">${tr('Η σελίδα της πόλης σου στο cityrova.gr δείχνει τους 20 πρώτους του μήνα: ψευδώνυμο, χιλιόμετρα, βόλτες και πόντους του μήνα. Μετρούν οι βόλτες σε αυτή την πόλη που πέρασαν τον έλεγχο. Το όνομα, το username, το προφίλ και οι διαδρομές σου δεν φαίνονται ποτέ εκεί.')}</p>
        <form class="stack" id="ranking-form" novalidate>
            <label class="switch"><input type="checkbox" name="leaderboard_opt_in"${p.leaderboard_opt_in ? ' checked' : ''}>
                <span>${tr('Να εμφανίζομαι στην κατάταξη')}</span></label>
            <label>${tr('Ψευδώνυμο')}
                <input name="leaderboard_name" maxlength="20" autocomplete="off" value="${esc(p.leaderboard_name || '')}" placeholder="${tr('π.χ. Γάτα των στενών')}"></label>
            <p class="muted small">${tr('Από 3 έως 20 χαρακτήρες. Διάλεξε κάτι που δεν σε προδίδει. Οι τρεις πρώτοι κάθε μήνα παίρνουν το σήμα «Πρέσβης της πόλης».')}</p>
            <p class="muted small">👑 ${tr('Με το ίδιο ψευδώνυμο παίζεις και στις γειτονιές: όποιος περπατήσει περισσότερο σε μια γειτονιά μέσα στον μήνα την κρατάει. Οι άλλοι βλέπουν μόνο το ψευδώνυμο και πόσο περπάτησες εκεί, ποτέ τις διαδρομές σου, και οι ζώνες ιδιωτικότητας δεν μετράνε.')}</p>
            <div class="row"><button class="button button--route" type="submit">${tr('Αποθήκευση')}</button>
                <button class="button button--quiet" type="button" data-close>${tr('Άκυρο')}</button></div>
        </form>`);
    const form = el.querySelector('#ranking-form');
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            await api('/profile/me/privacy', { method: 'PATCH', body: {
                leaderboard_name: form.leaderboard_name.value.trim(),
                leaderboard_opt_in: form.leaderboard_opt_in.checked,
            } });
            el.remove();
            onDone?.();
        } catch (err) {
            if (!fieldErrors(form, err.fields || {})) fieldErrors(form, { leaderboard_name: err.message || tr('Δεν υπάρχει σύνδεση με τον διακομιστή.') });
        } finally {
            btn.disabled = false;
        }
    });
}
