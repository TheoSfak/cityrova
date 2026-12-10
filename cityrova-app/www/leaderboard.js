// The city ranking: a card on Discover with where you stand this month, and the sheet to join it under a
// pseudonym (also reached from Settings). The full ranking lives on the city's page at cityrova.gr.
// The same card says where your city stands against the others (the battle of the cities), with its sheet.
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
        const cr = d.city_rank;
        const cityLine = cr
            ? tr('Η πόλη σου είναι #{rank} από {of} πόλεις αυτόν τον μήνα, με {km}.', { rank: cr.rank, of: cr.of, km: kmText(cr.km) })
            : tr('Η πόλη σου μπαίνει στη μάχη των πόλεων μόλις περπατήσουν εκεί {k} άνθρωποι μέσα στον μήνα.', { k: d.ranking.min_walkers });
        box.hidden = false;
        box.innerHTML = `<div class="section-head"><h2 class="section-title">🏆 ${tr('Κατάταξη')} · ${esc(cityName(d.city))}</h2></div>
            <div class="ranking-card">
                <p>${line}</p>
                <p class="ranking-card__cities">🏙️ ${cityLine} <button type="button" class="board__who" data-cities>${tr('Η μάχη των πόλεων')} ›</button></p>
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
        box.querySelector('[data-cities]').addEventListener('click', () => citiesSheet(d.city.id));
    }).catch(() => {});
}

/**
 * The battle of the cities: every city with enough walkers this month, by total km or km per walker, with
 * the person's own city marked and a story card for it. Only city totals, never a person.
 */
export function citiesSheet(myCityId) {
    let sort = 'km';
    const el = sheetOf(`<h2>🏙️ ${tr('Η μάχη των πόλεων')}</h2>
        <p class="muted small">${tr('Ποια πόλη περπατάει περισσότερο αυτόν τον μήνα; Μετράνε οι βόλτες όλων όσων περπατούν σε κάθε πόλη, μόνο ως σύνολα. Με τη σειρά «km ανά περπατητή» μια μικρή πόλη μπορεί να νικήσει μια μεγάλη.')}</p>
        <div class="segments segments--2" role="tablist">
            <button type="button" role="tab" data-sort="km" aria-selected="true">${tr('Συνολικά km')}</button>
            <button type="button" role="tab" data-sort="avg" aria-selected="false">${tr('km ανά περπατητή')}</button>
        </div>
        <div class="cities-board" data-list><p class="muted">${tr('Φόρτωση…')}</p></div>
        <p class="error small" data-share-out role="alert"></p>
        <div class="row">
            <button type="button" class="button button--route" data-web hidden>${tr('Στο cityrova.gr')} ↗</button>
            <button type="button" class="button button--quiet" data-share hidden>📤 ${tr('Μοιράσου')}</button>
            <button type="button" class="button button--quiet" data-close>${tr('Κλείσιμο')}</button>
        </div>`);
    const list = el.querySelector('[data-list]');
    const web = el.querySelector('[data-web]');
    const share = el.querySelector('[data-share]');
    let data = null;
    web.addEventListener('click', () => data && window.open(data.web_url, '_blank'));
    // The story card shows the city's place and kilometres, as the page at cityrova.gr does.
    shareButton(share, el.querySelector('[data-share-out]'), () => {
        const mine = data.cities.find((c) => c.city.id === myCityId);
        return {
            file: 'cities-' + mine.city.slug, dialogTitle: tr('Μοιράσου τη θέση της πόλης σου'),
            kicker: tr('Η μάχη των πόλεων'),
            big: '#' + mine.rank, title: cityName(mine.city),
            lines: [data.sort === 'avg' ? tr('{km} ανά περπατητή', { km: kmText(mine.km_per_walker) }) : tr('{km} αυτόν τον μήνα', { km: kmText(mine.km) }), monthLabel()],
            footer: tr('Περπάτα κι εσύ για την πόλη σου'),
            link: data.web_url,
        };
    });
    const load = () => api('/cities/ranking?sort=' + sort).then((r) => {
        if (!el.isConnected) return;
        data = r.data;
        const winner = data.last_winner
            ? `<p class="small">🏆 ${tr('{city}, πρώτη πόλη τον προηγούμενο μήνα', { city: esc(cityName(data.last_winner.city)) })}</p>` : '';
        list.innerHTML = winner + (data.cities.length
            ? `<ol class="board">${data.cities.map((c) => `<li class="${c.city.id === myCityId ? 'board--me' : ''}">
                <span class="board__rank">${c.rank <= 3 ? ['', '🥇', '🥈', '🥉'][c.rank] : c.rank}</span>
                <span class="board__name">${esc(cityName(c.city))}<small class="muted">${tr('{n} περπατητές', { n: c.walkers })}</small></span>
                <span class="board__value">${sort === 'avg' ? tr('{km} ανά περπατητή', { km: kmText(c.km_per_walker) }) : kmText(c.km)}</span>
            </li>`).join('')}</ol>`
            : `<p class="muted">${tr('Καμία πόλη δεν έχει ακόμα {k} περπατητές αυτόν τον μήνα. Η πρώτη που θα φτάσει ανοίγει τη μάχη.', { k: data.min_walkers })}</p>`);
        web.hidden = false;
        share.hidden = !data.cities.some((c) => c.city.id === myCityId);
    }).catch((err) => {
        if (el.isConnected) list.innerHTML = `<p class="error">${esc(err.message || tr('Δεν υπάρχει σύνδεση με τον διακομιστή.'))}</p>`;
    });
    el.querySelectorAll('[data-sort]').forEach((b) => b.addEventListener('click', () => {
        sort = b.dataset.sort;
        el.querySelectorAll('[data-sort]').forEach((x) => x.setAttribute('aria-selected', String(x === b)));
        load();
    }));
    load();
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
