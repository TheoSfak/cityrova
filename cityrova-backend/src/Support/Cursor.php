<?php

declare(strict_types=1);

namespace Cityrova\Support;

/** Opaque cursor for keyset pagination ("items with id < cursor"). */
final class Cursor
{
    public static function encode(int $id): string
    {
        return rtrim(strtr(base64_encode('c:' . $id), '+/', '-_'), '=');
    }

    /** Returns the id encoded in the cursor, or PHP_INT_MAX for "from the newest". */
    public static function decode(mixed $cursor): int
    {
        if (!is_string($cursor) || $cursor === '' || strlen($cursor) > 40) {
            return PHP_INT_MAX;
        }
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($raw === false || !preg_match('/^c:(\d{1,19})$/', $raw, $m)) {
            return PHP_INT_MAX;
        }
        return (int) $m[1];
    }

    public static function limit(mixed $value, int $default = 20, int $max = 50): int
    {
        $n = is_numeric($value) ? (int) $value : $default;
        return max(1, min($max, $n));
    }

    /**
     * Trims a result fetched with LIMIT n+1 and returns [items, next_cursor|null].
     * @return array{0:list<array>,1:?string}
     */
    public static function page(array $rows, int $limit, string $idKey = 'id'): array
    {
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $next = $hasMore && $rows ? self::encode((int) end($rows)[$idKey]) : null;
        return [$rows, $next];
    }
}
