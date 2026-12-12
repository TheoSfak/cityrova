<?php

declare(strict_types=1);

namespace Cityrova\Core;

/**
 * Work that runs after the answer has reached the client, in the same request, on servers that can close the
 * connection first (PHP-FPM's fastcgi_finish_request, LiteSpeed's litespeed_finish_request: Hostinger runs
 * LiteSpeed). Elsewhere, and in the CLI, a task is simply dropped, so only use this for a head start on a job
 * that is queued anyway: the worker still picks it up if this never runs.
 */
final class AfterResponse
{
    /** @var list<callable():void> */
    private static array $tasks = [];

    public static function add(callable $task): void
    {
        if (PHP_SAPI === 'cli' || !self::canFinish()) {
            return;
        }
        self::$tasks[] = $task;
    }

    /** Called by the front controller once the response is sent. */
    public static function run(): void
    {
        if (!self::$tasks) {
            return;
        }
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
        @set_time_limit(120);
        $tasks = self::$tasks;
        self::$tasks = [];
        foreach ($tasks as $task) {
            try {
                $task();
            } catch (\Throwable $e) {
                Logger::error('After-response task failed', ['error' => $e->getMessage()]);
            }
        }
    }

    private static function canFinish(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }
}
