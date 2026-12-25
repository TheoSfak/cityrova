<?php

declare(strict_types=1);

namespace Cityrova\Modules\User;

use Cityrova\Core\Database;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Heatmap\HeatmapService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Media\MediaUrl;
use Cityrova\Modules\Social\GraphService;

/** Users, profiles and privacy settings. Shared by the API, the website and the admin panel. */
final class UserService
{
    public const USERNAME_REGEX = '/^[a-z0-9](?:[a-z0-9._]{1,28}[a-z0-9])$/';
    /** How often someone may move to another city, in 30 days (the first choice is free). */
    private const CITY_CHANGES = 3;

    public static function findById(int $id): ?array
    {
        return Database::fetch('SELECT * FROM users WHERE id = :id', ['id' => $id]);
    }

    public static function findByEmail(string $email): ?array
    {
        return Database::fetch('SELECT * FROM users WHERE email = :e', ['e' => mb_strtolower(trim($email))]);
    }

    public static function findByGoogleSub(string $sub): ?array
    {
        return Database::fetch('SELECT * FROM users WHERE google_sub = :s', ['s' => $sub]);
    }

    public static function usernameTaken(string $username, ?int $exceptUserId = null): bool
    {
        return (bool) Database::fetchValue(
            'SELECT 1 FROM user_profiles WHERE username = :u AND user_id <> :id',
            ['u' => $username, 'id' => $exceptUserId ?? 0]
        );
    }

    /** Builds a free username from a seed such as a display name or an email local part. */
    public static function generateUsername(string $seed): string
    {
        $base = strtolower(self::transliterate($seed));
        $base = preg_replace('/[^a-z0-9._]+/', '', $base) ?? '';
        $base = trim($base, '._');
        if (strlen($base) < 3) {
            $base = 'walker';
        }
        $base = substr($base, 0, 22);
        $candidate = $base;
        for ($i = 0; $i < 20 && (self::usernameTaken($candidate) || !preg_match(self::USERNAME_REGEX, $candidate)); $i++) {
            $candidate = $base . random_int(10, 99999);
        }
        return $candidate;
    }

    /** Greek → Latin transliteration (ELOT 743 simplified) for username suggestions. */
    public static function transliterate(string $text): string
    {
        $map = [
            'ου' => 'ou', 'ού' => 'ou', 'Ου' => 'Ou', 'αι' => 'ai', 'αί' => 'ai', 'ει' => 'ei', 'εί' => 'ei', 'οι' => 'oi', 'οί' => 'oi', 'μπ' => 'b', 'ντ' => 'nt', 'γκ' => 'gk',
            'α' => 'a', 'ά' => 'a', 'β' => 'v', 'γ' => 'g', 'δ' => 'd', 'ε' => 'e', 'έ' => 'e', 'ζ' => 'z', 'η' => 'i', 'ή' => 'i',
            'θ' => 'th', 'ι' => 'i', 'ί' => 'i', 'ϊ' => 'i', 'ΐ' => 'i', 'κ' => 'k', 'λ' => 'l', 'μ' => 'm', 'ν' => 'n',
            'ξ' => 'x', 'ο' => 'o', 'ό' => 'o', 'π' => 'p', 'ρ' => 'r', 'σ' => 's', 'ς' => 's', 'τ' => 't', 'υ' => 'y',
            'ύ' => 'y', 'ϋ' => 'y', 'ΰ' => 'y', 'φ' => 'f', 'χ' => 'ch', 'ψ' => 'ps', 'ω' => 'o', 'ώ' => 'o',
        ];
        $text = mb_strtolower($text);
        return strtr($text, $map);
    }

    /**
     * Creates user + profile + default privacy settings in one transaction.
     * @return int new user id
     */
    public static function create(array $data): int
    {
        return Database::transaction(static function () use ($data): int {
            $userId = Database::insert(
                'INSERT INTO users (email, password_hash, google_sub, email_verified_at, status, locale, token_version, created_at, updated_at)
                 VALUES (:email, :ph, :gs, :ev, \'active\', :loc, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                [
                    'loc' => \Cityrova\Core\Lang::locale(),
                    'email' => $data['email'] ?? null,
                    'ph' => $data['password_hash'] ?? null,
                    'gs' => $data['google_sub'] ?? null,
                    'ev' => !empty($data['email_verified']) ? now_utc() : null,
                ]
            );
            Database::insert(
                'INSERT INTO user_profiles (user_id, username, display_name, date_of_birth, city_id, profile_visibility, created_at, updated_at)
                 VALUES (:id, :u, :d, :dob, :c, \'private\', UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                [
                    'id' => $userId,
                    'u' => $data['username'],
                    'd' => $data['display_name'],
                    'dob' => $data['date_of_birth'] ?? null,
                    'c' => $data['city_id'] ?? null,
                ]
            );
            Database::insert(
                'INSERT INTO user_privacy_settings (user_id, updated_at) VALUES (:id, UTC_TIMESTAMP())',
                ['id' => $userId]
            );
            \Cityrova\Modules\Social\PeopleSearch::refresh($userId);
            return $userId;
        });
    }

    public static function recordConsents(int $userId, string $source, ?string $ip): void
    {
        $versions = [
            'terms' => (string) config('auth.terms_version'),
            'privacy' => (string) config('auth.privacy_version'),
            'age_18' => '1',
        ];
        foreach ($versions as $type => $version) {
            Database::insert(
                'INSERT INTO privacy_consents (user_id, consent_type, version, source, ip_address, accepted_at)
                 VALUES (:u, :t, :v, :s, :ip, UTC_TIMESTAMP())',
                ['u' => $userId, 't' => $type, 'v' => $version, 's' => $source, 'ip' => $ip]
            );
        }
    }

    public static function isAdult(string $dateOfBirth): bool
    {
        $dob = new \DateTimeImmutable($dateOfBirth, new \DateTimeZone('UTC'));
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $age = $dob->diff($today)->y;
        return $dob <= $today && $age >= (int) config('auth.min_age', 18) && $age <= 120;
    }

    /** Private "me" representation for the authenticated owner only. */
    public static function me(int $userId): ?array
    {
        $row = Database::fetch(
            'SELECT u.id, u.email, u.email_verified_at, u.status, u.locale, u.google_sub, u.password_hash, u.created_at,
                    p.username, p.display_name, p.bio, p.date_of_birth, p.age_visibility, p.city_id,
                    p.avatar_media_id, p.cover_media_id, p.profile_visibility, p.guide_since,
                    p.walk_pace, p.walk_times, p.open_to_walk,
                    s.default_route_visibility, s.default_post_visibility, s.allow_walk_pings,
                    s.allow_live_cheers, s.allow_messages_from, s.contribute_city_heatmap, s.show_achievements,
                    s.leaderboard_opt_in, s.leaderboard_name, s.monthly_recap, s.city_battle_nudges, s.bingo_buddies, s.show_memories
             FROM users u
             JOIN user_profiles p ON p.user_id = u.id
             JOIN user_privacy_settings s ON s.user_id = u.id
             WHERE u.id = :id',
            ['id' => $userId]
        );
        if (!$row) {
            return null;
        }
        $city = $row['city_id'] ? CityService::find((int) $row['city_id']) : null;
        $deletion = Database::fetch(
            'SELECT scheduled_for FROM account_deletion_requests WHERE user_id = :u AND status = \'scheduled\' ORDER BY id DESC LIMIT 1',
            ['u' => $userId]
        );
        return [
            'id' => (int) $row['id'],
            'email' => $row['email'],
            'email_verified' => $row['email_verified_at'] !== null,
            'status' => $row['status'],
            'locale' => $row['locale'],
            'has_password' => $row['password_hash'] !== null,
            'google_linked' => $row['google_sub'] !== null,
            'created_at' => iso8601($row['created_at']),
            'deletion_scheduled_for' => $deletion ? iso8601($deletion['scheduled_for']) : null,
            // What a deletion asked for now would mean, so the app can say it before the person confirms.
            'deletion_grace_days' => AccountDeletionService::graceDays(),
            'deletion_date_if_requested' => AccountDeletionService::dateIfRequestedNow(),
            'profile' => [
                'username' => $row['username'],
                'display_name' => $row['display_name'],
                'guide' => $row['guide_since'] !== null,
                'level' => \Cityrova\Modules\Points\PointsService::levelsForUsers([$userId])[$userId] ?? 1,
                'xp_level' => \Cityrova\Modules\Points\PointsService::levelSummary($userId),
                'bio' => $row['bio'],
                // date_of_birth is returned only to its owner, never on public endpoints.
                'date_of_birth' => $row['date_of_birth'],
                'age_visibility' => $row['age_visibility'],
                'city' => $city ? CityService::toApi($city) : null,
                'avatar_media_id' => $row['avatar_media_id'] !== null ? (int) $row['avatar_media_id'] : null,
                'cover_media_id' => $row['cover_media_id'] !== null ? (int) $row['cover_media_id'] : null,
                'avatar_url' => self::readyMediaUrl($row['avatar_media_id'], 'thumb'),
                'cover_url' => self::readyMediaUrl($row['cover_media_id'], 'full'),
                'profile_visibility' => $row['profile_visibility'],
                // How they like to walk, for Find walkers (all optional).
                'walker' => \Cityrova\Modules\Social\WalkerDiscovery::walkerOf($row),
            ],
            'privacy' => [
                'default_route_visibility' => $row['default_route_visibility'],
                'default_post_visibility' => $row['default_post_visibility'],
                'allow_walk_pings' => (bool) $row['allow_walk_pings'],
                'allow_live_cheers' => (bool) $row['allow_live_cheers'],
                'allow_messages_from' => $row['allow_messages_from'],
                'contribute_city_heatmap' => (bool) $row['contribute_city_heatmap'],
                'show_achievements' => (bool) $row['show_achievements'],
                'leaderboard_opt_in' => (bool) $row['leaderboard_opt_in'],
                'leaderboard_name' => $row['leaderboard_name'],
                'monthly_recap' => (bool) $row['monthly_recap'],
                'city_battle_nudges' => (bool) $row['city_battle_nudges'],
                'bingo_buddies' => (bool) $row['bingo_buddies'],
                'show_memories' => (bool) $row['show_memories'],
            ],
        ];
    }

    private static function readyMediaUrl(mixed $mediaId, string $variant): ?string
    {
        if ($mediaId === null) {
            return null;
        }
        $media = MediaService::find((int) $mediaId);
        return $media && $media['status'] === 'ready' ? MediaUrl::sign((int) $mediaId, $variant) : null;
    }

    public static function updateProfile(int $userId, array $input): void
    {
        $data = Validator::validate($input, [
            'username' => ['string', 'regex:' . self::USERNAME_REGEX],
            'display_name' => 'string|min:2|max:60',
            'bio' => 'nullable|string|max:300',
            'city_id' => 'nullable|int',
            'age_visibility' => 'in:hidden,age_range',
            'profile_visibility' => 'in:public,private',
            'avatar_media_id' => 'nullable|int',
            'cover_media_id' => 'nullable|int',
        ]);
        // Pace, times and "looking for Walking Buddies": checked apart, since times is a list.
        $data += \Cityrova\Modules\Social\WalkerDiscovery::validateProfile($input);
        foreach (['avatar_media_id', 'cover_media_id'] as $field) {
            if (!empty($data[$field])) {
                MediaService::requireOwned($userId, $data[$field], $field);
            }
        }
        if (isset($data['username'])) {
            $data['username'] = strtolower($data['username']);
            if (self::usernameTaken($data['username'], $userId)) {
                throw new ValidationException(['username' => __('validation.username_taken')]);
            }
        }
        if (isset($data['city_id']) && !CityService::isActive($data['city_id'])) {
            throw new ValidationException(['city_id' => __('validation.city')]);
        }
        // "My city" decides whose posts someone sees and who sees theirs, so it is not for hopping around.
        if (array_key_exists('city_id', $data)) {
            $city = Database::fetchValue('SELECT city_id FROM user_profiles WHERE user_id = :u', ['u' => $userId]);
            if ($city !== null && (int) $city !== (int) $data['city_id'] && RateLimiter::hit('city-change:' . $userId, self::CITY_CHANGES, 30 * 86400) > 0) {
                throw new ValidationException(['city_id' => __('profile.city_changes', ['n' => self::CITY_CHANGES])]);
            }
        }
        if (!$data) {
            return;
        }
        $sets = [];
        $params = ['id' => $userId];
        foreach ($data as $column => $value) {
            // Column names come from the fixed validation whitelist above, never from user input.
            $sets[] = "{$column} = :{$column}";
            $params[$column] = $value;
        }
        Database::execute(
            'UPDATE user_profiles SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE user_id = :id',
            $params
        );
        if (isset($data['username']) || isset($data['display_name'])) {
            \Cityrova\Modules\Social\PeopleSearch::refresh($userId);
        }
        if (($data['profile_visibility'] ?? null) === 'public') {
            GraphService::acceptAllPending($userId);
        }
    }

    public static function updatePrivacy(int $userId, array $input): void
    {
        $visibility = 'in:private,buddies,followers,public';
        $data = Validator::validate($input, [
            'default_route_visibility' => $visibility,
            'default_post_visibility' => $visibility,
            'allow_walk_pings' => 'bool',
            'allow_live_cheers' => 'bool',
            'allow_messages_from' => 'in:buddies,following,nobody',
            'contribute_city_heatmap' => 'bool',
            'show_achievements' => 'bool',
            'monthly_recap' => 'bool',
            'city_battle_nudges' => 'bool',
            'bingo_buddies' => 'bool',
            'show_memories' => 'bool',
        ]);
        // The city ranking: a checked pseudonym, and joining only with one.
        $data += \Cityrova\Modules\City\LeaderboardService::validate($userId, $input);
        if (!$data) {
            return;
        }
        $sets = [];
        $params = ['id' => $userId];
        foreach ($data as $column => $value) {
            $sets[] = "{$column} = :{$column}";
            $params[$column] = is_bool($value) ? (int) $value : $value;
        }
        Database::execute(
            'UPDATE user_privacy_settings SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE user_id = :id',
            $params
        );
        // Opting out of the city heatmap: rebuild it now instead of waiting for the daily run.
        if (($data['contribute_city_heatmap'] ?? null) === false) {
            HeatmapService::queueRebuild();
        }
        // Joining or leaving the city ranking also joins or leaves neighbourhood turf.
        if (array_key_exists('leaderboard_opt_in', $data) || array_key_exists('leaderboard_name', $data)) {
            \Cityrova\Modules\Explore\ExploreService::userChanged($userId);
        }
    }

    public static function setStatus(int $userId, string $status): void
    {
        Database::execute(
            'UPDATE users SET status = :s, updated_at = UTC_TIMESTAMP() WHERE id = :id',
            ['s' => $status, 'id' => $userId]
        );
    }
}
