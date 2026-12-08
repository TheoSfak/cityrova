<?php

declare(strict_types=1);

namespace Cityrova\Support;

/**
 * Human-friendly dates for the website, in the request's language. A time is shown in the zone of the
 * city it happens in (pass the city's `timezone`); without one, in the home market's (Europe/Athens).
 */
final class Dates
{
    private const MONTHS = [
        'el' => ['Ιαν', 'Φεβ', 'Μαρ', 'Απρ', 'Μαΐ', 'Ιουν', 'Ιουλ', 'Αυγ', 'Σεπ', 'Οκτ', 'Νοε', 'Δεκ'],
        'en' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
    ];

    private const DAYS = [
        'el' => ['Κυριακή', 'Δευτέρα', 'Τρίτη', 'Τετάρτη', 'Πέμπτη', 'Παρασκευή', 'Σάββατο'],
        'en' => ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'],
    ];

    private static function names(array $table): array
    {
        return $table[\Cityrova\Core\Lang::locale()] ?? $table['el'];
    }

    /** Local time of an ISO instant in a city's zone. */
    public static function local(string $iso, ?string $zone = null): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($iso))->setTimezone(\Cityrova\Modules\City\CityService::zone($zone));
    }

    /** "Κυριακή 10 Μαΐ, 08:00" / "Sunday 10 May, 08:00" (year added when it is not this year). */
    public static function full(string $iso, ?string $zone = null): string
    {
        $local = self::local($iso, $zone);
        $year = $local->format('Y') !== gmdate('Y') ? ' ' . $local->format('Y') : '';
        return self::dayName($iso, $zone) . ' ' . $local->format('j') . ' ' . self::monthName($iso, $zone) . $year . ', ' . $local->format('H:i');
    }

    public static function dayName(string $iso, ?string $zone = null): string
    {
        return self::names(self::DAYS)[(int) self::local($iso, $zone)->format('w')];
    }

    public static function monthName(string $iso, ?string $zone = null): string
    {
        return self::names(self::MONTHS)[(int) self::local($iso, $zone)->format('n') - 1];
    }

    public static function friendly(string $iso, ?int $now = null): string
    {
        $time = strtotime($iso);
        if ($time === false) {
            return '';
        }
        $diff = ($now ?? time()) - $time;
        if ($diff < 60) {
            return __('time.just_now');
        }
        if ($diff < 3600) {
            return __('time.minutes', ['n' => intdiv($diff, 60)]);
        }
        if ($diff < 86400) {
            return __('time.hours', ['n' => intdiv($diff, 3600)]);
        }
        $local = (new \DateTimeImmutable('@' . $time))->setTimezone(\Cityrova\Modules\City\CityService::zone(null));
        $label = $local->format('j') . ' ' . self::names(self::MONTHS)[(int) $local->format('n') - 1];
        return $local->format('Y') === gmdate('Y', $now ?? time()) ? $label : $label . ' ' . $local->format('Y');
    }
}
