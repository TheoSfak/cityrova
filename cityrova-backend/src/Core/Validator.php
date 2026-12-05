<?php

declare(strict_types=1);

namespace Cityrova\Core;

use Cityrova\Core\Http\ValidationException;

/**
 * Declarative input validation.
 * Rules: required, nullable, string, int, bool, email, min:n, max:n, in:a,b, regex:/x/,
 *        date, accepted, same:field. Pass rules as "a|b" or as a list (needed for regex with "|").
 */
final class Validator
{
    /**
     * @param array<string,string|list<string>> $rules
     * @return array<string,mixed> only the validated keys, cast to their types
     */
    public static function validate(array $data, array $rules): array
    {
        $errors = [];
        $clean = [];
        foreach ($rules as $field => $ruleSet) {
            $list = is_array($ruleSet) ? $ruleSet : explode('|', $ruleSet);
            $present = array_key_exists($field, $data) && $data[$field] !== null && $data[$field] !== '';
            $value = $data[$field] ?? null;
            if (is_string($value)) {
                $value = trim($value);
                $present = $present && $value !== '';
            }

            if (!$present) {
                if (in_array('required', $list, true) || in_array('accepted', $list, true)) {
                    $errors[$field] = __('validation.required');
                } elseif (in_array('nullable', $list, true) && array_key_exists($field, $data)) {
                    $clean[$field] = null;
                }
                continue;
            }

            foreach ($list as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $error = self::check($name, $arg, $value, $data);
                if ($error !== null) {
                    $errors[$field] = $error;
                    break;
                }
                $value = self::cast($name, $value);
            }
            if (!isset($errors[$field])) {
                $clean[$field] = $value;
            }
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        return $clean;
    }

    private static function check(string $name, ?string $arg, mixed $value, array $data): ?string
    {
        return match ($name) {
            'required', 'nullable' => null,
            'string' => is_string($value) ? null : __('validation.string'),
            'int' => (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value))) ? null : __('validation.int'),
            'bool' => in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false'], true) ? null : __('validation.bool'),
            'email' => (is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) && mb_strlen($value) <= 255) ? null : __('validation.email'),
            'min' => self::length($value) >= (int) $arg ? null : __('validation.min', ['min' => $arg]),
            'max' => self::length($value) <= (int) $arg ? null : __('validation.max', ['max' => $arg]),
            'in' => in_array((string) $value, explode(',', (string) $arg), true) ? null : __('validation.in'),
            'regex' => (is_string($value) && preg_match((string) $arg, $value)) ? null : __('validation.format'),
            'date' => (is_string($value) && self::isDate($value)) ? null : __('validation.date'),
            'accepted' => in_array($value, [true, 1, '1', 'true', 'yes', 'on'], true) ? null : __('validation.accepted'),
            'same' => ($value === ($data[(string) $arg] ?? null)) ? null : __('validation.same'),
            default => throw new \LogicException('Unknown validation rule: ' . $name),
        };
    }

    private static function cast(string $name, mixed $value): mixed
    {
        return match ($name) {
            'int' => (int) $value,
            'bool', 'accepted' => in_array($value, [true, 1, '1', 'true', 'yes', 'on'], true),
            'email' => mb_strtolower((string) $value),
            default => $value,
        };
    }

    private static function length(mixed $value): int
    {
        if (is_int($value) || is_float($value)) {
            return (int) $value;
        }
        return is_string($value) ? mb_strlen($value) : 0;
    }

    private static function isDate(string $value): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $d !== false && $d->format('Y-m-d') === $value;
    }
}
