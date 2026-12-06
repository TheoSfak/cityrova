<?php

declare(strict_types=1);

/*
 * Minimal test runner (no Composer needed).
 *   php tests/run.php            # unit + integration (DB) + HTTP tests (HTTP tests need the site at TEST_BASE_URL)
 *   php tests/run.php unit       # unit tests only
 * HTTP tests create and remove their own @cityrova.test accounts; they refuse to run unless APP_ENV=development.
 */

require dirname(__DIR__) . '/src/bootstrap.php';

final class T
{
    public static int $passed = 0;
    public static array $failures = [];

    public static function test(string $name, callable $fn): void
    {
        try {
            $fn();
            self::$passed++;
            echo "  \u{2714} {$name}\n";
        } catch (Throwable $e) {
            self::$failures[] = $name;
            echo "  \u{2718} {$name}\n      " . get_class($e) . ': ' . $e->getMessage() . "\n";
        }
    }
}

function check(bool $condition, string $message = 'assertion failed'): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function check_same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($message ? $message . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function check_throws(callable $fn, string $class, string $message = ''): Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return $e;
        }
        throw new RuntimeException(($message ?: 'wrong exception') . ': got ' . get_class($e) . ' ' . $e->getMessage());
    }
    throw new RuntimeException($message ?: "expected {$class}");
}

// php tests/run.php [all|unit|<TestName>]: the whole suite, unit tests only, or one test file.
$suite = $argv[1] ?? 'all';
$only = in_array($suite, ['all', 'unit'], true) ? [] : glob(__DIR__ . '/*/' . basename($suite) . '.php');
if (!in_array($suite, ['all', 'unit'], true) && !$only) {
    fwrite(STDERR, "No test file named {$suite}\n");
    exit(2);
}
foreach ($only ?: glob(__DIR__ . '/Unit/*.php') as $file) {
    echo basename($file, '.php') . "\n";
    require $file;
}
if ($suite === 'all') {
    foreach (array_merge(glob(__DIR__ . '/Integration/*.php'), glob(__DIR__ . '/Http/*.php')) as $file) {
        echo basename($file, '.php') . "\n";
        require $file;
    }
}

$failed = count(T::$failures);
echo "\n" . T::$passed . ' passed, ' . $failed . " failed\n";
exit($failed > 0 ? 1 : 0);
