<?php

declare(strict_types=1);

namespace Cityrova\Modules\City;

use Cityrova\Core\Database;
use Cityrova\Core\Lang;

/**
 * Countries and cities (0016, 0017). A person picks a country, then a city in it. Each city has its own
 * time zone: a person's "day" (points caps, challenge days) and a group walk's time follow their city.
 * `name` is the Greek name, `name_en` the English one; label() picks by the request's language.
 */
final class CityService
{
    /** Home market: the zone for a person without a city, and for operator-side schedules. */
    public const DEFAULT_TZ = 'Europe/Athens';

    /** Every active city, by country then name, Greek names (admin lists). Prefer inCountry() for people. */
    public static function active(): array
    {
        return Database::fetchAll(
            'SELECT ci.id, ci.slug, ci.name, ci.name_en, ci.country_code, ci.timezone, co.name AS country_name
             FROM cities ci JOIN countries co ON co.code = ci.country_code
             WHERE ci.is_active = 1 ORDER BY co.name, ci.name'
        );
    }

    /** Active cities of one country, largest first. */
    public static function inCountry(string $code): array
    {
        return Database::fetchAll(
            'SELECT id, slug, name, name_en, country_code, timezone, center_lat, center_lng FROM cities
             WHERE is_active = 1 AND country_code = :c ORDER BY population IS NULL, population DESC, name',
            ['c' => strtoupper($code)]
        );
    }

    /** Active countries that have at least one active city, with how many. */
    public static function countries(): array
    {
        return Database::fetchAll(
            'SELECT co.code, co.name, co.name_en, COUNT(ci.id) AS cities
             FROM countries co JOIN cities ci ON ci.country_code = co.code AND ci.is_active = 1
             WHERE co.is_active = 1 GROUP BY co.code, co.name, co.name_en ORDER BY co.name_en'
        );
    }

    public static function country(string $code): ?array
    {
        return Database::fetch('SELECT * FROM countries WHERE code = :c AND is_active = 1', ['c' => strtoupper($code)]);
    }

    public static function find(int $id): ?array
    {
        return Database::fetch('SELECT * FROM cities WHERE id = :id', ['id' => $id]);
    }

    public static function findActiveBySlug(string $slug): ?array
    {
        return Database::fetch('SELECT * FROM cities WHERE slug = :s AND is_active = 1', ['s' => $slug]);
    }

    public static function isActive(int $id): bool
    {
        return (bool) Database::fetchValue('SELECT 1 FROM cities WHERE id = :id AND is_active = 1', ['id' => $id]);
    }

    /** A city's or country's name in the request's language (Greek name, else English). */
    public static function label(array $row): string
    {
        $el = (string) ($row['name'] ?? '');
        $en = (string) ($row['name_en'] ?? '');
        return Lang::locale() === 'en' ? ($en !== '' ? $en : $el) : ($el !== '' ? $el : $en);
    }

    /** A time zone by name, falling back to the home market's for an empty or unknown one. */
    public static function zone(?string $name): \DateTimeZone
    {
        try {
            return new \DateTimeZone(is_string($name) && $name !== '' ? $name : self::DEFAULT_TZ);
        } catch (\Exception) {
            return new \DateTimeZone(self::DEFAULT_TZ);
        }
    }

    public static function zoneOfCity(?int $cityId): \DateTimeZone
    {
        $name = $cityId !== null ? Database::fetchValue('SELECT timezone FROM cities WHERE id = :id', ['id' => $cityId]) : null;
        return self::zone(is_string($name) ? $name : null);
    }

    /** The time zone of a person's profile city: their "today" for points and challenge days. Not cached: the worker is long-running. */
    public static function zoneOfUser(int $userId): \DateTimeZone
    {
        $name = Database::fetchValue(
            'SELECT c.timezone FROM user_profiles p JOIN cities c ON c.id = p.city_id WHERE p.user_id = :u',
            ['u' => $userId]
        );
        return self::zone(is_string($name) ? $name : null);
    }

    public static function toApi(array $city): array
    {
        return [
            'id' => (int) $city['id'],
            'slug' => $city['slug'],
            'name' => $city['name'],
            'name_en' => $city['name_en'],
            'country_code' => $city['country_code'],
            'timezone' => $city['timezone'],
        ];
    }

    public static function countryToApi(array $country): array
    {
        return [
            'code' => $country['code'],
            'name' => $country['name'],
            'name_en' => $country['name_en'],
            'cities' => (int) ($country['cities'] ?? 0),
        ];
    }
}
