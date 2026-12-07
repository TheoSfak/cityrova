<?php

declare(strict_types=1);

namespace Cityrova\Modules\Social;

use Cityrova\Core\Database;

/**
 * People search the way people type (Phase 10 step 1).
 *
 * Each profile has a set of search words in user_search_terms: every word of the display name and
 * of the username (split at "_", "." and digits, plus the whole username), lower-cased, without
 * accents, final sigma as σ. A Greek word also gets the Latin spellings people use for it, both the
 * standard one and the common "Greeklish" ones, so "niki", "nikh" and "Νικη" all find "Νίκη".
 * A query matches when each of its words starts one of the person's words.
 */
final class PeopleSearch
{
    /** Most Latin spellings kept per Greek word; past this, later letters take only their first spelling. */
    private const MAX_VARIANTS = 32;

    /** Words of a query that count; more are ignored. */
    private const MAX_QUERY_WORDS = 4;

    private const TERM_LENGTH = 64;

    /** Accents and the final sigma, folded away before anything else. */
    private const FOLD = [
        'ά' => 'α', 'έ' => 'ε', 'ή' => 'η', 'ί' => 'ι', 'ϊ' => 'ι', 'ΐ' => 'ι', 'ό' => 'ο', 'ύ' => 'υ', 'ϋ' => 'υ',
        'ΰ' => 'υ', 'ώ' => 'ω', 'ς' => 'σ',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ç' => 'c', 'è' => 'e', 'é' => 'e',
        'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ò' => 'o', 'ó' => 'o',
        'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y',
    ];

    /**
     * Latin spellings of Greek letters and letter pairs, the standard one first. Pairs are tried
     * before single letters. The first spelling is also how a Greek query looks for Latin names.
     */
    private const LATIN = [
        'ου' => ['ou', 'u'], 'αυ' => ['av', 'af', 'au'], 'ευ' => ['ev', 'ef', 'eu'], 'αι' => ['ai', 'e'],
        'ει' => ['ei', 'i'], 'οι' => ['oi', 'i'], 'μπ' => ['mp', 'b'], 'ντ' => ['nt', 'd'], 'γκ' => ['gk', 'g'],
        'γγ' => ['ng', 'gg'],
        'α' => ['a'], 'β' => ['v', 'b'], 'γ' => ['g', 'y'], 'δ' => ['d'], 'ε' => ['e'], 'ζ' => ['z'],
        'η' => ['i', 'h'], 'θ' => ['th', '8'], 'ι' => ['i'], 'κ' => ['k', 'c'], 'λ' => ['l'], 'μ' => ['m'],
        'ν' => ['n'], 'ξ' => ['x', 'ks'], 'ο' => ['o'], 'π' => ['p'], 'ρ' => ['r'], 'σ' => ['s'], 'τ' => ['t'],
        'υ' => ['y', 'i', 'u'], 'φ' => ['f', 'ph'], 'χ' => ['ch', 'x', 'h'], 'ψ' => ['ps'], 'ω' => ['o', 'w'],
    ];

    /** Lower case, no accents, final sigma as σ. */
    public static function normalise(string $text): string
    {
        return strtr(mb_strtolower($text, 'UTF-8'), self::FOLD);
    }

    /** @return list<string> the words of a text, normalised */
    public static function words(string $text): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', self::normalise($text)) ?: [];
        return array_values(array_filter($parts, static fn (string $w): bool => $w !== ''));
    }

    public static function hasGreek(string $word): bool
    {
        return (bool) preg_match('/\p{Greek}/u', $word);
    }

    /**
     * The Latin spellings of a normalised word: every combination of each letter's spellings, up to
     * MAX_VARIANTS. A word without Greek letters is its own only spelling.
     * @return list<string>
     */
    public static function latinSpellings(string $word): array
    {
        $out = [''];
        $chars = mb_str_split($word, 1, 'UTF-8');
        for ($i = 0, $n = count($chars); $i < $n; $i++) {
            $pair = $i + 1 < $n ? $chars[$i] . $chars[$i + 1] : null;
            if ($pair !== null && isset(self::LATIN[$pair])) {
                $options = self::LATIN[$pair];
                $i++;
            } else {
                $options = self::LATIN[$chars[$i]] ?? [$chars[$i]];
            }
            if (count($out) * count($options) > self::MAX_VARIANTS) {
                $options = [$options[0]];
            }
            $next = [];
            foreach ($out as $prefix) {
                foreach ($options as $o) {
                    $next[] = $prefix . $o;
                }
            }
            $out = $next;
        }
        return array_values(array_unique($out));
    }

    /** The standard Latin spelling of a normalised word. */
    public static function primaryLatin(string $word): string
    {
        $chars = mb_str_split($word, 1, 'UTF-8');
        $out = '';
        for ($i = 0, $n = count($chars); $i < $n; $i++) {
            $pair = $i + 1 < $n ? $chars[$i] . $chars[$i + 1] : null;
            if ($pair !== null && isset(self::LATIN[$pair])) {
                $out .= self::LATIN[$pair][0];
                $i++;
            } else {
                $out .= self::LATIN[$chars[$i]][0] ?? $chars[$i];
            }
        }
        return $out;
    }

    /**
     * Every search word of a profile.
     * @return list<string>
     */
    public static function terms(string $username, string $displayName): array
    {
        $username = self::normalise($username);
        $words = array_merge(
            self::words($displayName),
            [$username],
            array_filter(preg_split('/[_.\d]+/u', $username) ?: [], static fn (string $w): bool => $w !== ''),
        );
        $terms = [];
        foreach ($words as $w) {
            $terms[] = $w;
            if (self::hasGreek($w)) {
                array_push($terms, ...self::latinSpellings($w));
            }
        }
        $terms = array_map(static fn (string $t): string => mb_substr($t, 0, self::TERM_LENGTH, 'UTF-8'), $terms);
        return array_values(array_unique($terms));
    }

    /** Rewrites one profile's search words from its current name and username. */
    public static function refresh(int $userId): void
    {
        $row = Database::fetch('SELECT username, display_name FROM user_profiles WHERE user_id = :u', ['u' => $userId]);
        Database::execute('DELETE FROM user_search_terms WHERE user_id = :u', ['u' => $userId]);
        if ($row === null) {
            return;
        }
        foreach (self::terms((string) $row['username'], (string) $row['display_name']) as $term) {
            Database::execute('INSERT IGNORE INTO user_search_terms (term, user_id) VALUES (:t, :u)', ['t' => $term, 'u' => $userId]);
        }
    }

    /** Rebuilds every profile's search words (migration 0013, and after a change to the spellings above). */
    public static function rebuildAll(): int
    {
        $ids = array_map('intval', array_column(Database::fetchAll('SELECT user_id FROM user_profiles'), 'user_id'));
        foreach ($ids as $id) {
            self::refresh($id);
        }
        return count($ids);
    }

    /**
     * What each query word may start: the word itself and, for a Greek word, its standard Latin
     * spelling (so "Νίκος" also finds someone who wrote "Nikos").
     * @return list<list<string>>
     */
    public static function queryWords(string $query): array
    {
        // "_" and "." stay inside a query word, so a whole username ("maria_k84") still matches itself.
        $parts = preg_split('/[^\p{L}\p{N}_.]+/u', self::normalise($query)) ?: [];
        $parts = array_values(array_filter(array_map(static fn (string $w): string => trim($w, '_.'), $parts), static fn (string $w): bool => $w !== ''));
        $out = [];
        foreach (array_slice($parts, 0, self::MAX_QUERY_WORDS) as $w) {
            $w = mb_substr($w, 0, self::TERM_LENGTH, 'UTF-8');
            $out[] = self::hasGreek($w) ? array_values(array_unique([$w, self::primaryLatin($w)])) : [$w];
        }
        return $out;
    }

    /**
     * SQL that keeps profiles (aliased p) matching every query word, and its parameters. The first
     * word is looked up through the term index; the others are checked for those profiles only.
     * @param list<list<string>> $words from queryWords(), not empty
     * @return array{0: string, 1: array<string, string>}
     */
    public static function matchSql(array $words): array
    {
        $sql = [];
        $params = [];
        foreach ($words as $i => $options) {
            $likes = [];
            foreach ($options as $j => $o) {
                $key = "st{$i}_{$j}";
                $likes[] = "t{$i}.term LIKE :{$key}";
                $params[$key] = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $o) . '%';
            }
            $any = implode(' OR ', $likes);
            $sql[] = $i === 0
                ? "p.user_id IN (SELECT t{$i}.user_id FROM user_search_terms t{$i} WHERE {$any})"
                : "EXISTS (SELECT 1 FROM user_search_terms t{$i} WHERE t{$i}.user_id = p.user_id AND ({$any}))";
        }
        return [implode(' AND ', $sql), $params];
    }
}
