<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;

/**
 * Keeps monthly partitions of walking_points ahead of time (spec §6.1) by splitting the
 * catch-all p_future partition. Partition names and bounds are computed from dates, never
 * taken from input. Runs from worker housekeeping; cheap when nothing is missing.
 */
final class PointPartitions
{
    public const MONTHS_AHEAD = 2;

    /** @return list<string> partition names added */
    public static function ensure(\DateTimeImmutable $now, int $monthsAhead = self::MONTHS_AHEAD): array
    {
        $existing = array_column(Database::fetchAll(
            "SELECT PARTITION_NAME FROM information_schema.PARTITIONS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'walking_points' AND PARTITION_NAME IS NOT NULL"
        ), 'PARTITION_NAME');
        if (!in_array('p_future', $existing, true)) {
            return [];
        }
        $highest = null;
        foreach ($existing as $name) {
            if (preg_match('/^p(\d{6})$/', $name, $m)) {
                $highest = max($highest ?? $m[1], $m[1]);
            }
        }
        $added = [];
        $month = $now->setTimezone(new \DateTimeZone('UTC'))->modify('first day of this month')->setTime(0, 0);
        for ($i = 0; $i <= $monthsAhead; $i++) {
            $name = 'p' . $month->format('Ym');
            // Only months after the highest monthly partition can be split off p_future.
            if (!in_array($name, $existing, true) && ($highest === null || $month->format('Ym') > $highest)) {
                $bound = $month->modify('first day of next month')->format('Y-m-d');
                Database::pdo()->exec(
                    "ALTER TABLE walking_points REORGANIZE PARTITION p_future INTO (
                        PARTITION {$name} VALUES LESS THAN (TO_DAYS('{$bound}')),
                        PARTITION p_future VALUES LESS THAN MAXVALUE)"
                );
                $existing[] = $name;
                $highest = $month->format('Ym');
                $added[] = $name;
            }
            $month = $month->modify('first day of next month');
        }
        return $added;
    }
}
