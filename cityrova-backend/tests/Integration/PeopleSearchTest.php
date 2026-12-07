<?php

declare(strict_types=1);

/*
 * Phase 10 step 1 against the development database: people search the way people type. Greek names
 * found by their Latin and "Greeklish" spellings, accents and case ignored, words inside usernames,
 * Latin names found from Greek, the order of results, the search words kept current on a rename,
 * blocking, and the words removed with the profile.
 */

use Cityrova\Core\Database;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\PeopleSearch;
use Cityrova\Modules\User\UserService;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

/** A word no other profile has (letters only, so it is never split at a digit). */
function ps_tag(): string
{
    $t = 'zq';
    for ($i = 0; $i < 6; $i++) {
        $t .= chr(random_int(97, 122));
    }
    return $t;
}

/** @return list<int> ids found */
function ps_ids(int $viewer, string $q): array
{
    return array_map('intval', array_column(GraphService::search($viewer, $q, 30), 'id'));
}

T::test('normalising and Latin spellings', function () {
    check_same('νικη', PeopleSearch::normalise('Νίκη'));
    check_same('σταυροσ', PeopleSearch::normalise('ΣΤΑΥΡΟΣ'));
    check_same('jose', PeopleSearch::normalise('José'));
    check_same(['dev', 'νικη', 'σ'], PeopleSearch::words('[DEV] Νίκη Σ.'));
    foreach ([
        'νικη' => ['niki', 'nikh'],
        'γιαννησ' => ['giannis', 'yiannis', 'giannhs'],
        'χρηστοσ' => ['christos', 'xristos', 'hristos'],
        'κωνσταντινοσ' => ['konstantinos', 'kwnstantinos'],
        'μπαμπησ' => ['mpampis', 'babis'],
        'θεοδωροσ' => ['theodoros', '8eodoros'],
        'ελευθερια' => ['eleftheria', 'eleutheria'],
        'κωστασ' => ['kostas', 'costas'],
    ] as $greek => $latin) {
        $spellings = PeopleSearch::latinSpellings($greek);
        foreach ($latin as $l) {
            check(in_array($l, $spellings, true), "{$greek} is also spelt {$l}");
        }
    }
    check(count(PeopleSearch::latinSpellings('ευθυμια')) <= 32, 'spellings are capped');
    check_same('giorgos', PeopleSearch::primaryLatin('γιωργοσ'));
    check_same(['maria'], PeopleSearch::latinSpellings('maria'));
    check_same([['maria_k84'], ['νικοσ', 'nikos']], PeopleSearch::queryWords('Maria_K84 Νίκος'));
});

T::test('Greek names by Latin, Greeklish, unaccented and capital spellings', function () {
    $tag = ps_tag();
    $viewer = make_user('psv', 'public');
    $niki = make_user('psniki', 'public');
    $nikos = make_user('psnikos', 'public');
    UserService::updateProfile($niki, ['display_name' => "Νίκη {$tag}"]);
    UserService::updateProfile($nikos, ['display_name' => "Νίκος {$tag}"]);
    foreach (['niki', 'nikh', 'Νικη', 'ΝΊΚΗ', 'νίκη'] as $q) {
        check_same([$niki], ps_ids($viewer, "{$q} {$tag}"), "'{$q}' finds Νίκη only");
    }
    check_same([$nikos], ps_ids($viewer, "nikos {$tag}"));
    $both = ps_ids($viewer, "nik {$tag}");
    sort($both);
    check_same([$niki, $nikos], $both, 'the start of a word finds both');
    check_same([], ps_ids($viewer, "eleni {$tag}"));
    check_same([], ps_ids($viewer, 'n'), 'one character finds nobody');
});

T::test('Latin names from Greek, words inside usernames, the exact username', function () {
    $tag = ps_tag();
    $viewer = make_user('psv2', 'public');
    $latin = make_user('pslat', 'public');
    $handle = make_user('pshandle', 'public');
    UserService::updateProfile($latin, ['display_name' => "Giannis {$tag}"]);
    UserService::updateProfile($handle, ['display_name' => 'Someone Else', 'username' => "{$tag}_kat84"]);
    check_same([$latin], ps_ids($viewer, "Γιάννης {$tag}"), 'a Greek query finds the Latin spelling');
    check_same([$handle], ps_ids($viewer, "kat {$tag}"), 'a word inside the username');
    check_same([$handle], ps_ids($viewer, "@{$tag}_kat84"), 'the whole username, with @');
    check_same([$handle], ps_ids($viewer, "{$tag}_k"), 'the start of the username');
});

T::test('order: the exact username, then an exact word, then the username', function () {
    $tag = ps_tag();
    $viewer = make_user('psv3', 'public');
    $marianna = make_user('psma', 'public');
    $maria = make_user('psmb', 'public'); // its username sorts after Marianna's
    UserService::updateProfile($marianna, ['display_name' => "Μαριάννα {$tag}"]);
    UserService::updateProfile($maria, ['display_name' => "Μαρία {$tag}"]);
    check_same([$maria, $marianna], ps_ids($viewer, "maria {$tag}"), 'Μαρία, an exact word, comes first');
    check_same([$maria, $marianna], ps_ids($viewer, "Μαρία {$tag}"));
    $mariaUser = (string) Database::fetchValue('SELECT username FROM user_profiles WHERE user_id = :u', ['u' => $marianna]);
    check_same($marianna, ps_ids($viewer, $mariaUser)[0] ?? null, 'the exact username first');
});

T::test('a rename updates the search words; blocks hide; the words go with the profile', function () {
    $tag = ps_tag();
    $viewer = make_user('psv4', 'public');
    $u = make_user('psren', 'public');
    UserService::updateProfile($u, ['display_name' => "Νίκη {$tag}"]);
    check_same([$u], ps_ids($viewer, "niki {$tag}"));
    UserService::updateProfile($u, ['display_name' => "Ελένη {$tag}"]);
    check_same([], ps_ids($viewer, "niki {$tag}"), 'the old name no longer finds them');
    check_same([$u], ps_ids($viewer, "eleni {$tag}"), 'the new one does');
    UserService::updateProfile($u, ['bio' => 'Μου αρέσει το περπάτημα']);
    check_same([$u], ps_ids($viewer, "eleni {$tag}"), 'other profile changes leave the words alone');

    GraphService::block($u, $viewer);
    check_same([], ps_ids($viewer, "eleni {$tag}"), 'someone who blocked you is not found');
    GraphService::unblock($u, $viewer);
    check_same([$u], ps_ids($viewer, "eleni {$tag}"));

    check(Database::fetchValue('SELECT COUNT(*) FROM user_search_terms WHERE user_id = :u', ['u' => $u]) > 0, 'words exist');
    Database::execute('DELETE FROM user_profiles WHERE user_id = :u', ['u' => $u]); // as account deletion does
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM user_search_terms WHERE user_id = :u', ['u' => $u]), 'removed with the profile');
});

T::test('rebuildAll rewrites every profile\'s words', function () {
    $tag = ps_tag();
    $viewer = make_user('psv5', 'public');
    $u = make_user('psreb', 'public');
    Database::execute('UPDATE user_profiles SET display_name = :n WHERE user_id = :id', ['n' => "Θοδωρής {$tag}", 'id' => $u]);
    check_same([], ps_ids($viewer, "thodoris {$tag}"), 'a raw SQL rename is not indexed');
    check(PeopleSearch::rebuildAll() > 0);
    check_same([$u], ps_ids($viewer, "thodoris {$tag}"));
    check_same([$u], ps_ids($viewer, "8odwrhs {$tag}"), 'Greeklish with 8 and w');
});

cleanup_test_users();
