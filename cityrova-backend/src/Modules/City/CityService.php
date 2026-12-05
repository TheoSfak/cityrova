<?php

declare(strict_types=1);

namespace Cityrova\Modules\City;

use Cityrova\Core\Database;

final class CityService
{
    public static function active(): array
    {
        return Database::fetchAll(
            'SELECT id, slug, name, name_en, country_code, timezone FROM cities WHERE is_active = 1 ORDER BY name'
        );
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
}
