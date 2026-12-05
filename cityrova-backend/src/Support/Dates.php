<?php

declare(strict_types=1);

namespace Cityrova\Support;

/** Human-friendly Greek dates for the website (Europe/Athens). */
final class Dates
{
    private const MONTHS = ['Ιαν', 'Φεβ', 'Μαρ', 'Απρ', 'Μαΐ', 'Ιουν', 'Ιουλ', 'Αυγ', 'Σεπ', 'Οκτ', 'Νοε', 'Δεκ'];

    private const DAYS = ['Κυριακή', 'Δευτέρα', 'Τρίτη', 'Τετάρτη', 'Πέμπτη', 'Παρασκευή', 'Σάββατο'];

    /** Athens local time of an ISO instant. */
    public static function local(string $iso): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('Europe/Athens'));
    }

    /** "Κυριακή 10 Μαΐ, 08:00" (year added when it is not this year). */
    public static function full(string $iso): string
    {
        $local = self::local($iso);
        $year = $local->format('Y') !== gmdate('Y') ? ' ' . $local->format('Y') : '';
        return self::dayName($iso) . ' ' . $local->format('j') . ' ' . self::monthName($iso) . $year . ', ' . $local->format('H:i');
    }

    public static function dayName(string $iso): string
    {
        return self::DAYS[(int) self::local($iso)->format('w')];
    }

    public static function monthName(string $iso): string
    {
        return self::MONTHS[(int) self::local($iso)->format('n') - 1];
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
        $local = (new \DateTimeImmutable('@' . $time))->setTimezone(new \DateTimeZone('Europe/Athens'));
        $label = $local->format('j') . ' ' . self::MONTHS[(int) $local->format('n') - 1];
        return $local->format('Y') === gmdate('Y', $now ?? time()) ? $label : $label . ' ' . $local->format('Y');
    }
}
