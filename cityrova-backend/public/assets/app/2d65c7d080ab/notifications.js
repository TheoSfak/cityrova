// Notifications (Phase 9 step 8): the list with what each one is about, the unread count on the Feed's bell, and
// push: asking Android for permission, sending the phone's token to the server, and opening the right screen when
// a push is tapped. Push is on only in builds made with the owner's Firebase file (Links.config().push).
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr, intl } from './i18n.js';
import { app, api, esc, name, show, goBack, isCurrent, isShowing, ago, clock } from './app.js';
import { avatar } from './profile.js';
import { ACHIEVEMENTS } from './points.js';
import { listNames } from './postparts.js';
import { myId } from './social.js';
import { checkAnswers } from './answers.js';

const backButton = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;
const REACTION = { like: '👍', kudos: '🙌', fire: '🔥', heart: '❤️' };
const CHEER = { bravo: '👏', clap: '🙌', fire: '🔥', heart: '❤️' };
const PING_ANSWER = { in: tr('«Μέσα!»'), maybe: tr('«Ίσως»') };

const num = (v) => (/^[1-9]\d{0,15}$/.test(String(v ?? '')) ? Number(v) : null);

/**
 * What a notification says (HTML: the person's name in bold, a walk's or challenge's title quoted) and the screen it
 * opens, as [view, arg] or null. Works for a stored notification and for a push's data (where every value is a string).
 * others, count: the next person who did the same and how many they are in all, when it stands for several.
 */
function describe(type, data, actor, others = [], count = 1) {
    const names = [actor, ...others].slice(0, count > 1 ? 2 : 1).map((u) => `<strong>${esc(u ? name(u) : tr('Κάποιος'))}</strong>`);
    const who = listNames(names, Math.max(0, count - names.length));
    const many = count > 1;
    const title = esc(data.title || '');
    const post = num(data.post_id);
    const event = num(data.event_id);
    const actorId = actor?.id ?? num(data.actor_id);
    const p = { name: who, title };
    switch (type) {
        case 'new_follower': return many ? ['👤', tr('{name} σε ακολουθούν.', p), ['myFollowers']] : ['👤', tr('{name} σε ακολουθεί.', p), actorId && ['user', actorId]];
        case 'follow_request': return ['👤', tr('{name} θέλει να σε ακολουθήσει.', p), ['requests']];
        case 'follow_accepted': return ['👤', tr('{name} αποδέχτηκε το αίτημά σου.', p), actorId && ['user', actorId]];
        case 'buddy_joined': return ['👟', tr('{name} δέχτηκε την πρόσκλησή σου. Είστε Walking Buddies!', p), actorId && ['user', actorId]];
        case 'post_reaction': return [REACTION[data.reaction] || '👍', many ? tr('{name} αντέδρασαν στην ανάρτησή σου.', p) : tr('{name} αντέδρασε στην ανάρτησή σου.', p), post && ['post', post]];
        case 'post_comment': return ['💬', many ? tr('{name} σχολίασαν την ανάρτησή σου.', p) : tr('{name} σχολίασε την ανάρτησή σου.', p), post && ['post', post]];
        case 'comment_reaction': return ['❤️', many ? tr('{name} έδωσαν καρδιά στο σχόλιό σου.', p) : tr('{name} έδωσε καρδιά στο σχόλιό σου.', p), post && ['post', post]];
        case 'mention': return ['💬', num(data.comment_id) ? tr('{name} σε ανέφερε σε ένα σχόλιο.', p) : tr('{name} σε ανέφερε σε μια ανάρτηση.', p), post && ['post', post]];
        case 'comment_reply': return ['💬', tr('{name} σου απάντησε σε ένα σχόλιο.', p), post && ['post', post]];
        case 'club_join_request': return ['👥', tr('{name} θέλει να μπει στο club σου.', p), num(data.club_id) && ['clubMembers', num(data.club_id)]];
        case 'club_join_approved': return ['👥', tr('Έγινες μέλος του club.', p), num(data.club_id) && ['club', num(data.club_id)]];
        case 'club_deleted': return ['👥', tr('Το club «{title}» διαγράφηκε από τον δημιουργό του.', p), ['clubs']];
        case 'club_removed': return ['👥', tr('Το club «{title}» διαγράφηκε από την ομάδα του CITYROVA. Λόγος: {reason}', { ...p, reason: esc(data.reason || '') }), ['clubs']];
        case 'walk_ping': return ['🚶', tr('{name} ρωτά: Πάμε μια βόλτα;', p), num(data.ping_id) && ['ping', num(data.ping_id)]];
        case 'walk_invite': return ['🚶', tr('{name} σε καλεί για βόλτα. Πάμε;', p), num(data.ping_id) && ['ping', num(data.ping_id)]];
        case 'ping_message': return ['💬', tr('{name} έγραψε στη συζήτηση για τη βόλτα.', p), num(data.ping_id) && ['ping', num(data.ping_id)]];
        case 'ping_response': return ['🚶', tr('{name} απάντησε {answer} στην πρόσκλησή σου για βόλτα.', { ...p, answer: PING_ANSWER[data.status] || '' }),
            num(data.ping_id) && ['ping', num(data.ping_id)]];
        case 'ping_seen': return ['🙌', tr('{name} είδε την απάντησή σου και σε περιμένει για τη βόλτα!', p), num(data.ping_id) && ['ping', num(data.ping_id)]];
        case 'ping_cancelled': return ['🚶', tr('{name} ακύρωσε την πρόσκληση για βόλτα.', p), num(data.ping_id) && ['ping', num(data.ping_id)]];
        case 'event_join_request': return ['🗓️', tr('{name} ζητά να έρθει στη βόλτα «{title}».', p), event && ['eventPeople', event]];
        case 'event_joined': return ['🗓️', many ? tr('{name} έρχονται στη βόλτα «{title}».', p) : tr('{name} έρχεται στη βόλτα «{title}».', p), event && ['event', event]];
        case 'event_approved': return ['🗓️', tr('Σε δέχτηκαν στη βόλτα «{title}».', p), event && ['event', event]];
        case 'event_invite': return ['🗓️', tr('{name} σε προσκαλεί στη βόλτα «{title}».', p), event && ['event', event]];
        case 'event_reminder': return ['⏰', tr('Η βόλτα «{title}» ξεκινά σε λιγότερο από μία ώρα.', p), event && ['event', event]];
        case 'event_updated': return ['🗓️', tr('Άλλαξε η ώρα ή το σημείο συνάντησης για τη βόλτα «{title}».', p), event && ['event', event]];
        case 'event_cancelled': return ['🗓️', tr('Η βόλτα «{title}» ακυρώθηκε.', p), event && ['event', event]];
        case 'event_completed': return ['📷', tr('Πώς ήταν η βόλτα «{title}»; Ανέβασε φωτογραφίες στο άλμπουμ.', p), event && ['event', event]];
        case 'event_thanks': return ['🙏', many ? tr('{name} σε ευχαρίστησαν για τη βόλτα «{title}».', p) : tr('{name} σε ευχαρίστησε για τη βόλτα «{title}».', p), event && ['event', event]];
        case 'event_again': return ['👟', many ? tr('{name} θα ξαναέρχονταν στη βόλτα «{title}». Πότε η επόμενη;', p) : tr('{name} θα ξαναερχόταν στη βόλτα «{title}». Πότε η επόμενη;', p), event && ['event', event]];
        case 'walk_recap': return ['✨', tr('{name} έφτιαξε την ανάμνηση της βόλτας «{title}». Δες τη και πες αν θες να φαίνεται το όνομά σου.', p), event && ['event', event]];
        case 'event_message': return ['💬', tr('{name} έγραψε στη συζήτηση της βόλτας «{title}».', p), event && ['eventChat', event]];
        case 'cowalk_tag': return ['👣', tr('{name} σε πρόσθεσε σε μια κοινή βόλτα.', p), ['home']];
        case 'cowalk_accepted': return ['👣', tr('{name} επιβεβαίωσε ότι περπατήσατε μαζί.', p), num(data.session_id) && ['walk', num(data.session_id)]];
        case 'walk_cheer': return [CHEER[data.cheer_type] || '👏', many ? tr('{name} σου έστειλαν cheers.', p) : tr('{name} σου έστειλε ένα cheer.', p), num(data.session_id) && ['walk', num(data.session_id)]];
        case 'walk_together': return ['🚶‍♀️🚶', tr('Περπατήσατε μαζί με {name}! Δες την κοινή σας στιγμή.', p), num(data.session_id) && ['walk', num(data.session_id)]];
        case 'live_location_shared': return ['📍', tr('{name} σου δείχνει πού περπατά τώρα.', p), ['home']];
        case 'location_shared': return num(data.ping_id)
            ? ['📍', tr('{name} σου δείχνει πού είναι για να βρεθείτε.', p), ['ping', num(data.ping_id)]]
            : ['📍', tr('{name} σου δείχνει πού είναι τώρα.', p), ['friends']];
        case 'route_challenge': return ['🏁', Number(data.seconds) > 0
            ? tr('{name} περπάτησε τη διαδρομή «{title}» σε {time}. Μπορείς πιο γρήγορα;', { ...p, time: clock(Number(data.seconds) * 1000) })
            : tr('{name} σε προκαλεί να περπατήσεις τη διαδρομή «{title}».', p), num(data.route_id) && ['plan', num(data.route_id)]];
        case 'route_walked': return ['🧭', Number(data.seconds) > 0
            ? tr('{name} περπάτησε τη διαδρομή σου «{title}» σε {time}.', { ...p, time: clock(Number(data.seconds) * 1000) })
            : tr('{name} περπάτησε τη διαδρομή σου «{title}».', p), num(data.route_id) && ['plan', num(data.route_id)]];
        case 'tour_completed': return ['🎧', tr('{name} ολοκλήρωσε την ξενάγησή σου «{title}».', p), num(data.tour_id) && ['tour', num(data.tour_id)]];
        case 'guide_approved': return ['🎙️', tr('Συγχαρητήρια! Έγινες πιστοποιημένος ξεναγός στο CITYROVA.', p), ['guideApply']];
        case 'guide_declined': return ['🎙️', tr('Η αίτησή σου για ξεναγός εξετάστηκε. Δες λεπτομέρειες στο προφίλ σου.', p), ['guideApply']];
        case 'challenge_invite': return ['🏁', tr('{name} σε προσκαλεί στην πρόκληση «{title}».', p), num(data.challenge_id) && ['challenge', num(data.challenge_id)]];
        case 'challenge_completed': return ['🏁', tr('Ολοκλήρωσες την πρόκληση «{title}»!', p), num(data.challenge_id) && ['challenge', num(data.challenge_id)]];
        case 'achievement_unlocked': {
            const a = ACHIEVEMENTS[data.achievement];
            return [a ? a[0] : '🏅', a ? tr('Νέο επίτευγμα: {title}!', { title: `<strong>${esc(a[1])}</strong>` }) : tr('Νέο επίτευγμα!'), ['achievements']];
        }
        case 'month_recap': {
            const month = /^\d{4}-(0[1-9]|1[0-2])$/.test(String(data.month || '')) ? String(data.month) : null;
            return ['📅', tr('Ο μήνας σου: {km} km σε {walks} βόλτες. Δες τον και μοιράσου τον!', {
                km: esc(Number(data.km || 0).toLocaleString(intl, { maximumFractionDigits: 1 })), walks: esc(String(Number(data.walks) || 0)),
            }), month && ['month', month]];
        }
        case 'squad_invite': return ['👯', tr('{name} σε καλεί στην παρέα «{title}».', p), num(data.squad_id) && ['squad', num(data.squad_id)]];
        case 'squad_joined': return ['👯', tr('{name} μπήκε στην παρέα «{title}».', p), num(data.squad_id) && ['squad', num(data.squad_id)]];
        case 'squad_week_met': return ['🔥', Number(data.streak) > 1
            ? tr('Η παρέα «{title}» έπιασε τον στόχο της εβδομάδας! {n} εβδομάδες στη σειρά.', { ...p, n: esc(String(Number(data.streak))) })
            : tr('Η παρέα «{title}» έπιασε τον στόχο της εβδομάδας!', p), num(data.squad_id) && ['squad', num(data.squad_id)]];
        case 'squad_nudge': return ['👋', tr('{name}: Πάμε; Η παρέα «{title}» περιμένει μια βόλτα σου αυτή την εβδομάδα.', p), num(data.squad_id) && ['squad', num(data.squad_id)]];
        case 'squad_week_reminder': return ['⏳', tr('Μένουν {gap} km! Η παρέα «{title}» σε περιμένει ακόμα αυτή την εβδομάδα.', { ...p, gap: esc(String(data.gap ?? '')) }), num(data.squad_id) && ['squad', num(data.squad_id)]];
        case 'bingo_full': return ['🎉', tr('Μπίνγκο! Γέμισες την κάρτα της εβδομάδας.', p), ['bingo']];
        case 'turf_taken': {
            const area = `<strong>${esc(data.area_name || '')}</strong>`;
            const more = Number(data.count) > 1 ? ' ' + tr('(και {n} ακόμη)', { n: esc(String(Number(data.count) - 1)) }) : '';
            return ['👑', tr('Κατέκτησες τη γειτονιά {area}!', { area }) + more, ['fog', String(data.city || '')]];
        }
        case 'place_cards': {
            const name = `<strong>${esc(data.name || '')}</strong>`;
            const n = Number(data.count) || 1;
            return ['🃏', n > 1 ? tr('Ξεκλείδωσες {n} νέες κάρτες τόπων, ανάμεσά τους {name}!', { n: esc(String(n)), name }) : tr('Ξεκλείδωσες την κάρτα {name}!', { name }), ['places', String(Number(data.place) || '')]];
        }
        case 'coupon_won': return ['🎁', tr('Κέρδισες δώρο από {title}! Θα το βρεις στα κουπόνια σου.', p), ['coupon', String(num(data.coupon_id) || '')]];
        case 'mission_done': return ['🎯', tr('Αποστολή εξετελέσθη! Πήρες τους πόντους της ημέρας.', p), ['record']];
        case 'city_close': return ['🏆', tr('Η πόλη {title} είναι μόνο {gap} km μπροστά από τη δική σου! Μια βόλτα σήμερα και την πλησιάζετε.', {
            ...p, gap: esc(Number(data.gap || 0).toLocaleString(intl, { maximumFractionDigits: 1 })),
        }), ['cities', String(num(data.city) || '')]];
        case 'turf_lost': return ['🏳️', tr('Κάποιος σου πήρε τη γειτονιά {area}. Μια βόλτα εκεί και την ξαναπαίρνεις!', { area: `<strong>${esc(data.area_name || '')}</strong>` }), ['fog', String(data.city || '')]];
        case 'turf_month': return ['🏰', Number(data.count) > 1
            ? tr('Κράτησες {n} γειτονιές ως το τέλος του μήνα. Πήρες τους πόντους σου!', { n: esc(String(Number(data.count))) })
            : tr('Κράτησες τη γειτονιά {area} ως το τέλος του μήνα. Πήρες τους πόντους σου!', { area: `<strong>${esc(data.area_name || '')}</strong>` }), ['fog', String(data.city || '')]];
        case 'dm_message': return ['💬', tr('Νέο μήνυμα.', p), num(data.conversation_id) && ['thread', num(data.conversation_id)]];
        default: return ['🔔', tr('Νέα ειδοποίηση.', p), null];
    }
}

/** What a notification's screen loads, to learn before opening it whether the thing is still there. */
const PROBE = {
    post: (id) => '/posts/' + id, ping: (id) => '/pings/' + id, walk: (id) => '/walk-sessions/' + id,
    event: (id) => '/walk-events/' + id, eventChat: (id) => '/walk-events/' + id, eventPeople: (id) => '/walk-events/' + id,
    club: (id) => '/clubs/' + id, clubMembers: (id) => '/clubs/' + id, challenge: (id) => '/challenges/' + id, squad: (id) => '/squads/' + id,
    thread: (id) => '/conversations/' + id, user: (id) => '/users/' + id,
};
/** Said instead of a bare "not found" when it is gone or no longer for this person. */
const GONE = {
    post: () => tr('Αυτή η ανάρτηση δεν υπάρχει πια: διαγράφηκε ή δεν μπορείς πια να τη δεις.'),
    ping: () => tr('Αυτή η πρόσκληση για βόλτα δεν υπάρχει πια.'),
    walk: () => tr('Αυτή η βόλτα δεν υπάρχει πια: διαγράφηκε ή δεν μπορείς πια να τη δεις.'),
    event: () => tr('Αυτή η ομαδική βόλτα δεν υπάρχει πια ή δεν μπορείς πια να τη δεις.'),
    club: () => tr('Αυτό το club δεν υπάρχει πια ή δεν μπορείς πια να το δεις.'),
    challenge: () => tr('Αυτή η πρόκληση δεν υπάρχει πια ή δεν μπορείς πια να τη δεις.'),
    squad: () => tr('Αυτή η παρέα δεν υπάρχει πια ή δεν είσαι πια μέλος της.'),
    thread: () => tr('Αυτή η συζήτηση δεν υπάρχει πια.'),
    user: () => tr('Αυτός ο λογαριασμός δεν υπάρχει πια ή δεν είναι διαθέσιμος.'),
};
GONE.eventChat = GONE.event;
GONE.eventPeople = GONE.event;
GONE.clubMembers = GONE.club;

/**
 * Opens a notification's screen. When what it is about is gone (403 or 404), onGone gets a sentence saying so
 * instead; any other failure opens the screen anyway, which shows its own error.
 */
async function open(target, onGone) {
    if (!target) return;
    const [view, arg] = target;
    if (view === 'myFollowers') {
        try {
            show('people', { kind: 'followers', id: await myId(), mine: true });
        } catch (x) {
            onGone(x.message);
        }
        return;
    }
    if (PROBE[view]) {
        try {
            await api(PROBE[view](arg));
        } catch (x) {
            if (x.status === 403 || x.status === 404) { onGone(GONE[view]()); return; }
        }
    }
    show(view, arg);
}

/** A push about something gone: the list opens with the sentence on top. */
let goneNotice = null;
const openFromPush = (target) => open(target, (text) => { goneNotice = text; show('notifications'); });

// ------------------------------------------------------------------ the list and the badge

/** The unread count on the Feed's bell. */
export async function loadNoteBadge() {
    try {
        const n = (await api('/notifications/unread-count?grouped=1')).data.unread;
        const badge = app.querySelector('#note-badge');
        if (badge && isCurrent('home')) {
            badge.textContent = n > 99 ? '99+' : String(n);
            badge.hidden = !n;
            badge.closest('button')?.setAttribute('aria-label', n ? tr('Ειδοποιήσεις, χωρίς ανάγνωση: {count}', { count: n }) : tr('Ειδοποιήσεις'));
        }
    } catch { /* the bell still opens the list */ }
}

export async function viewNotifications() {
    app.innerHTML = `${backButton}
        <h1>${tr('Ειδοποιήσεις')}</h1>
        <p class="notice" id="gone" role="status" hidden></p>
        <div id="push-card"></div>
        <ul class="notes" id="notes"><li class="muted">${tr('Φόρτωση…')}</li></ul>
        <button type="button" class="button button--quiet wide" data-more hidden>${tr('Περισσότερες')}</button>
        <p class="error" id="err" role="alert"></p>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('home'));
    const list = app.querySelector('#notes');
    const more = app.querySelector('[data-more]');
    const err = app.querySelector('#err');
    let cursor = null;
    let first = true;
    pushCard(app.querySelector('#push-card'));
    if (goneNotice) {
        const g = app.querySelector('#gone');
        g.textContent = goneNotice;
        g.hidden = false;
        goneNotice = null;
    }

    const item = (n) => {
        const [icon, text, target] = describe(n.type, n.data || {}, n.actor, n.others, n.count);
        const pic = n.actor ? avatar(n.actor, 'mini-avatar') : `<span class="note__icon" aria-hidden="true">${icon}</span>`;
        const body = `${pic}<span class="note__text"><span>${text}</span><small>${esc(ago(n.created_at))}</small></span>`;
        return { html: `<li class="note ${n.read ? '' : 'note--unread'}">${target
            ? `<button type="button" class="note__open" data-note="${n.id}">${body}</button>` : `<div class="note__open">${body}</div>`}</li>`, target };
    };
    const load = async () => {
        more.disabled = true;
        try {
            const r = await api('/notifications?grouped=1&limit=30' + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
            if (!isCurrent('notifications')) return;
            if (first) list.innerHTML = '';
            const rows = r.data.map(item);
            list.insertAdjacentHTML('beforeend', rows.map((x) => x.html).join(''));
            r.data.forEach((n, i) => {
                const b = list.querySelector(`[data-note="${n.id}"]`);
                b?.addEventListener('click', async () => {
                    if (b.disabled) return;
                    b.disabled = true;
                    await open(rows[i].target, (text) => {
                        // It stays in the list, saying what happened; tapping it again does nothing.
                        b.classList.add('note__open--gone');
                        b.insertAdjacentHTML('afterend', `<p class="note__gone" role="status">${esc(text)}</p>`);
                    });
                    if (!b.classList.contains('note__open--gone')) b.disabled = false;
                });
            });
            if (first && !r.data.length) list.innerHTML = `<li class="notice">${tr('Δεν έχεις ειδοποιήσεις ακόμη. Εδώ θα βλέπεις ποιος σε ακολουθεί, σχόλια, προσκλήσεις και νέα από τις βόλτες σου.')}</li>`;
            // Seen: the dots stay for this visit, the count on the bell goes.
            if (first && r.meta?.unread) api('/notifications/read', { method: 'POST', body: {} }).catch(() => {});
            first = false;
            cursor = r.meta?.next_cursor ?? null;
            more.hidden = !cursor;
        } catch (x) {
            if (isCurrent('notifications')) err.textContent = x.message;
        } finally {
            more.disabled = false;
        }
    };
    more.addEventListener('click', load);
    load();
}

// ------------------------------------------------------------------ push

const TOKEN = 'crv.pushToken';
let Push = null;
let pendingTap = null;
let ready = false;

/** The phone's push token, for signing out (the server then stops pushing to this phone). */
export const pushToken = () => localStorage.getItem(TOKEN);

/**
 * At boot, before anything else: listens for the token and for taps (a tap that started the app is kept until the
 * app is ready). plugin is null in the browser and in builds without Firebase.
 */
export function setUpPush(plugin, { platform, signedIn }) {
    if (!plugin) return;
    Push = plugin;
    Push.addListener('registration', ({ value }) => {
        localStorage.setItem(TOKEN, value);
        if (signedIn()) api('/devices/push-token', { method: 'POST', body: { token: value, platform } }).catch(() => {});
    });
    Push.addListener('registrationError', () => { /* no token: the in-app list still works */ });
    Push.addListener('pushNotificationReceived', (n) => {
        if (isCurrent('home')) loadNoteBadge();
        if (!signedIn()) return;
        // Answers to walk invitations have their own card (answers.js).
        if (['ping_response', 'ping_seen'].includes(n?.data?.type)) checkAnswers();
        else toast(n);
    });
    Push.addListener('pushNotificationActionPerformed', ({ notification }) => openPush(notification?.data || {}, signedIn));
    // Its own channel, private on the lock screen: names and walk titles show only once the phone is unlocked.
    Push.createChannel({
        id: 'social', name: tr('Κοινωνικά'), description: tr('Ακόλουθοι, σχόλια, βόλτες και προσκλήσεις'),
        importance: 4, visibility: 0,
    }).catch(() => {});
}

/** Pushes that say someone is waiting on you: shown in the app too, as a banner that opens them. */
const TOAST_TYPES = new Set(['mention', 'comment_reply', 'walk_invite', 'walk_ping', 'ping_message', 'dm_message', 'event_message', 'location_shared', 'route_challenge']);

/** A push that arrives while the app is open: a banner on top, unless its screen is already showing. */
function toast(n) {
    const data = n?.data || {};
    if (!TOAST_TYPES.has(data.type) || !n.body) return;
    const [icon, , target] = describe(data.type, data, null);
    if (!target || isShowing(target[0], target[1])) return;
    document.querySelector('.toast')?.remove();
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'toast';
    b.setAttribute('role', 'status');
    const i = document.createElement('span');
    i.className = 'toast__icon';
    i.setAttribute('aria-hidden', 'true');
    i.textContent = icon;
    const t = document.createElement('span');
    t.textContent = n.body;
    b.append(i, t);
    const gone = setTimeout(() => b.remove(), 7000);
    b.addEventListener('click', () => {
        clearTimeout(gone);
        b.remove();
        if (num(data.notification_id)) api('/notifications/read', { method: 'POST', body: { ids: [num(data.notification_id)] } }).catch(() => {});
        openFromPush(target);
    });
    document.body.append(b);
}

/**
 * A tapped push: marks its notification read and opens what it is about, or keeps it until the app is ready
 * (signed in, after launch). Its data are the server's strings: type, notification_id, actor_id and the ids.
 */
export function openPush(data, signedIn) {
    if (num(data.notification_id) && signedIn()) {
        api('/notifications/read', { method: 'POST', body: { ids: [num(data.notification_id)] } }).catch(() => {});
    }
    const target = describe(data.type, data, null)[2] || ['notifications'];
    if (ready && signedIn()) openFromPush(target);
    else pendingTap = target;
}

/** Sends this phone's push token again: a changed password makes the server forget every phone of the account. */
export function registerPush() {
    Push?.checkPermissions().then((p) => { if (p?.receive === 'granted') return Push.register(); }).catch(() => {});
}

/** After signing in: registers again when Android already allows notifications. Answers a tap that opened the app. */
export async function startPush() {
    ready = true;
    if (Push) {
        const p = await Push.checkPermissions().catch(() => null);
        if (p?.receive === 'granted') Push.register().catch(() => {});
    }
    const target = pendingTap;
    pendingTap = null;
    if (target) { openFromPush(target); return true; }
    return false;
}

/** The card on the notifications screen: turn push on, or how to when Android says no. Nothing without push. */
async function pushCard(box) {
    if (!Push) return;
    const p = await Push.checkPermissions().catch(() => null);
    if (!p || !isCurrent('notifications')) return;
    if (p.receive === 'denied') {
        box.innerHTML = `<p class="notice">${tr('Οι ειδοποιήσεις στο κινητό είναι κλειστές για το CITYROVA. Άνοιξέ τες από τις ρυθμίσεις του κινητού, στις Εφαρμογές.')}</p>`;
    } else if (p.receive !== 'granted') {
        box.innerHTML = `<div class="notice">
            <p>${tr('Θες να μαθαίνεις αμέσως για προσκλήσεις, σχόλια και βόλτες, ακόμη κι όταν η εφαρμογή είναι κλειστή;')}</p>
            <p class="muted small">${tr('Στην κλειδωμένη οθόνη δεν φαίνεται το περιεχόμενο. Δεν στέλνουμε ποτέ τοποθεσίες.')}</p>
            <button type="button" class="button button--route" data-push style="margin-top:0.6rem">${tr('Άνοιξε τις ειδοποιήσεις')}</button></div>`;
        box.querySelector('[data-push]').addEventListener('click', async () => {
            const r = await Push.requestPermissions().catch(() => null);
            if (r?.receive === 'granted') {
                await Push.register().catch(() => {});
                box.innerHTML = `<p class="notice">${tr('Οι ειδοποιήσεις είναι ανοιχτές.')}</p>`;
            } else {
                pushCard(box);
            }
        });
    }
}
