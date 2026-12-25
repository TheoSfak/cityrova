// The Discover tab: three photo doors (walks, people, clubs) under one search. Behind the first two, a screen with
// everything of that kind: group walks, tours and curated routes; walkers near you, invitations and suggestions.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { app, api, esc, show, goBack, isCurrent, isReturning, onLeave, ICON, curatedNearby, curatedList, bindCurated, cityButton, openMap } from './app.js';
import { bindPeopleSearch, peopleSuggestions } from './people.js';
import { eventCard, bindEventCards } from './groupwalks.js';
import { loadTours } from './tours.js';
import { buddiesCard } from './buddies.js';

const door = (go, arg, photo, title, line) => `<button type="button" class="door" data-door="${go}" data-arg="${arg}">
    <img src="img/${photo}.webp" alt=""><span class="door__text"><strong>${title}</strong><span>${line}</span></span></button>`;

/** The people search of Discover and of its People screen: searched as typed, each result can be followed there. */
const searchBox = () => `<label class="find">${ICON.search}<span class="visually-hidden">${tr('Βρες ανθρώπους')}</span>
        <input type="search" id="people-q" placeholder="${tr('Όνομα ή @username')}" autocomplete="off" autocapitalize="none" spellcheck="false"></label>
    <ul class="people people--list people--results" id="people" aria-live="polite"></ul>`;
const bindSearch = () => onLeave(bindPeopleSearch(app.querySelector('#people-q'), app.querySelector('#people'), isReturning()));

export function viewDiscover() {
    app.innerHTML = `
        <header class="bar"><h1>${tr('Ανακάλυψη')}</h1>${cityButton()}</header>
        ${searchBox()}
        <nav class="doors" aria-label="${tr('Ανακάλυψη')}">
            ${door('explore', 'walks', 'sea-wide', tr('Βόλτες'), tr('Ομαδικές, ξεναγήσεις, διαδρομές'))}
            ${door('explore', 'people', 'coffee', tr('Άνθρωποι'), tr('Βρες ποιος περπατά κοντά σου'))}
            ${door('clubs', '', 'dogs', 'Clubs', tr('Σταθερή παρέα για κάθε εβδομάδα'))}
        </nav>`;
    app.querySelectorAll('[data-door]').forEach((b) => b.addEventListener('click', () => show(b.dataset.door, b.dataset.arg || undefined)));
    cityButton(() => show('discover'));
    bindSearch();
}

/** Behind a door: 'walks' or 'people'. */
export function viewExplore(kind) {
    const people = kind === 'people';
    app.innerHTML = `
        <header class="cover">
            <img src="img/${people ? 'coffee' : 'sea-wide'}.webp" alt="">
            <button type="button" class="round cover__back" data-back aria-label="${tr('Πίσω')}">${ICON.back}</button>
            <h1>${people ? tr('Άνθρωποι') : tr('Βόλτες')}</h1>
        </header>
        ${people ? peopleHtml() : walksHtml()}`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('discover'));
    app.querySelectorAll('[data-go]').forEach((b) => b.addEventListener('click', () => show(b.dataset.go)));
    if (people) bindPeople(); else bindWalks();
}

const peopleHtml = () => `
    ${searchBox()}
    <div class="duo">
        <button type="button" class="duo__item duo__item--sea" data-go="walkers">${ICON.walk}<strong>${tr('Βρες περιπατητές')}</strong><span>${tr('Στην πόλη σου, με τον ρυθμό σου')}</span></button>
        <button type="button" class="duo__item duo__item--lemon" data-go="pingNew">${ICON.chat}<strong>${tr('Πάμε βόλτα;')}</strong><span>${tr('Ρώτα τους Walking Buddies σου')}</span></button>
    </div>
    <div id="buddies-card" class="buddies-slot"></div>
    <section id="suggest-box" hidden>
        <h2 class="section-title">${tr('Ίσως γνωρίζεις')}</h2>
        <ul class="people people--list people--results" id="suggest"></ul>
    </section>`;

function bindPeople() {
    bindSearch();
    buddiesCard(app.querySelector('#buddies-card'));
    peopleSuggestions(app.querySelector('#suggest'), app.querySelector('#suggest-box'));
}

const walksHtml = () => `
    <div class="duo">
        <button type="button" class="duo__item duo__item--pink" data-new-walk>${ICON.plus}<strong>${tr('Νέα ομαδική βόλτα')}</strong><span>${tr('Βάλε ώρα και σημείο')}</span></button>
        <button type="button" class="duo__item duo__item--sea" data-go="plans">${ICON.pen}<strong>${tr('Οι διαδρομές μου')}</strong><span>${tr('Σχεδίασε μια δική σου')}</span></button>
    </div>
    <div class="section-head"><h2 class="section-title">${tr('Ομαδικές βόλτες')}</h2>
        <button type="button" class="linkish" data-go="events">${tr('Όλες')} ›</button></div>
    <div id="events"><p class="muted">${tr('Φόρτωση…')}</p></div>
    <section id="tours-box" hidden><div class="section-head"><h2 class="section-title">${tr('Ξεναγήσεις')}</h2>
        <button type="button" class="linkish" data-go="tours">${tr('Όλες')} ›</button></div>
        <div id="tours"></div></section>
    <div class="section-head"><h2 class="section-title">${tr('Επιλεγμένες διαδρομές')}</h2>
        <button type="button" class="linkish" data-curated>${tr('Στον χάρτη')} ›</button></div>
    <div id="curated"><p class="muted">${tr('Φόρτωση…')}</p></div>`;

function bindWalks() {
    app.querySelector('[data-new-walk]').addEventListener('click', () => show('eventEdit', {}));
    app.querySelector('[data-curated]').addEventListener('click', () => openMap('curated'));
    loadTours(app.querySelector('#tours'), app.querySelector('#tours-box'));
    const fill = (id, html) => {
        if (!isCurrent('explore')) return null;
        const box = app.querySelector(id);
        if (box) box.innerHTML = html;
        return box;
    };
    api('/walk-events?scope=upcoming&limit=5').then((r) => {
        const box = fill('#events', r.data.length ? `<ul class="cards">${r.data.map(eventCard).join('')}</ul>`
            : `<p class="muted">${tr('Δεν υπάρχει ομαδική βόλτα στο πρόγραμμα που να μπορείς να δεις.')}</p>`);
        if (box) bindEventCards(box);
    }).catch((e) => fill('#events', `<p class="error">${esc(e.message)}</p>`));
    curatedNearby().then((all) => {
        const list = all.slice(0, 3);
        const box = fill('#curated', list.length ? curatedList(list)
            : `<p class="muted">${tr('Δεν υπάρχουν ακόμη επιλεγμένες διαδρομές σε αυτή την πόλη.')}</p>`);
        if (box) bindCurated(box, list);
    }).catch((e) => fill('#curated', `<p class="error">${esc(e.message)}</p>`));
}
