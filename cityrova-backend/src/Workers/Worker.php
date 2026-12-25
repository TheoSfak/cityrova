<?php

declare(strict_types=1);

namespace Cityrova\Workers;

use Cityrova\Core\Database;
use Cityrova\Core\Logger;
use Cityrova\Core\Queue;
use Cityrova\Core\RateLimiter;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Export\ExportService;
use Cityrova\Modules\Heatmap\HeatmapService;
use Cityrova\Modules\Ping\PingService;
use Cityrova\Modules\Walk\WalkSessionService;
use Cityrova\Workers\Jobs\AccountDeleteJob;
use Cityrova\Workers\Jobs\AccountExportJob;
use Cityrova\Workers\Jobs\EventChatPushJob;
use Cityrova\Workers\Jobs\ExploreNamesJob;
use Cityrova\Workers\Jobs\PlacesFetchJob;
use Cityrova\Workers\Jobs\PlacesStoriesJob;
use Cityrova\Workers\Jobs\HeatmapCityJob;
use Cityrova\Workers\Jobs\DirectMessagePushJob;
use Cityrova\Workers\Jobs\OgRenderJob;
use Cityrova\Workers\Jobs\PingChatPushJob;
use Cityrova\Workers\Jobs\Job;
use Cityrova\Workers\Jobs\MediaProcessJob;
use Cityrova\Workers\Jobs\PushNotificationsJob;
use Cityrova\Workers\Jobs\SendMailJob;
use Cityrova\Workers\Jobs\WalkProcessJob;
use Cityrova\Workers\Jobs\WalkRemaskJob;

/** Long-running PHP CLI worker (run under Supervisor/cron). Polls the `jobs` table. */
final class Worker
{
    /** @var array<string, class-string<Job>> */
    private const HANDLERS = [
        'mail.send' => SendMailJob::class,
        'account.delete' => AccountDeleteJob::class,
        'media.process' => MediaProcessJob::class,
        'account.export' => AccountExportJob::class,
        'push.notifications' => PushNotificationsJob::class,
        'event.chat_push' => EventChatPushJob::class,
        'walk.process' => WalkProcessJob::class,
        'walk.remask' => WalkRemaskJob::class,
        'heatmap.city' => HeatmapCityJob::class,
        'explore.names' => ExploreNamesJob::class,
        'places.fetch' => PlacesFetchJob::class,
        'places.stories' => PlacesStoriesJob::class,
        'og.render' => OgRenderJob::class,
        'dm.push' => DirectMessagePushJob::class,
        'ping.chat_push' => PingChatPushJob::class,
    ];

    private bool $stop = false;
    private readonly string $id;

    /** @param list<string> $queues */
    public function __construct(private readonly array $queues, private readonly int $sleepSeconds = 2)
    {
        $this->id = substr(gethostname() ?: 'host', 0, 20) . ':' . getmypid();
    }

    public function run(bool $once = false, int $maxJobs = 0, ?callable $output = null): int
    {
        if (function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stop = true);
            pcntl_signal(SIGINT, fn () => $this->stop = true);
        }
        $processed = 0;
        $lastHousekeeping = 0;
        while (!$this->stop) {
            if (time() - $lastHousekeeping > 300) {
                self::housekeeping();
                $lastHousekeeping = time();
            }
            $didWork = false;
            foreach ($this->queues as $queue) {
                $job = Queue::reserve($queue, $this->id);
                if ($job === null) {
                    continue;
                }
                $didWork = true;
                $processed++;
                self::process($job, $output);
                if ($maxJobs > 0 && $processed >= $maxJobs) {
                    return $processed;
                }
            }
            if ($once && !$didWork) {
                break;
            }
            if (!$didWork) {
                sleep($this->sleepSeconds);
                Database::disconnect(); // avoid stale connections during long idle periods
            }
        }
        return $processed;
    }

    /** Periodic cleanup, also callable from tests and cron. */
    public static function housekeeping(): void
    {
        RateLimiter::purgeExpired();
        PingService::housekeeping();
        EventService::housekeeping();
        WalkSessionService::housekeeping();
        \Cityrova\Modules\Walk\LiveLocationService::housekeeping();
        \Cityrova\Modules\Walk\LocationShareService::housekeeping();
        \Cityrova\Modules\Challenge\ChallengeService::housekeeping();
        \Cityrova\Modules\Squad\SquadService::housekeeping(); // closes last week, with its late walks counted
        \Cityrova\Modules\Squad\SquadService::fridayNudge(); // once a day: squads short of the week's goal
        \Cityrova\Modules\Explore\ExploreService::housekeeping(); // settles last month's neighbourhood turf
        ExportService::purge();
        \Cityrova\Modules\Notification\NotificationService::housekeeping();
        \Cityrova\Modules\Notification\NotificationService::eveningDigest(); // once a day: who reacted
        HeatmapService::schedule();
        \Cityrova\Modules\City\LeaderboardService::recordWinners();
        \Cityrova\Modules\City\CityRankingService::nudge(); // once a day: cities close behind the one above
        \Cityrova\Modules\Rewards\RewardService::housekeeping(); // treasure chests older than 30 days
        \Cityrova\Modules\Walk\MonthService::sendRecaps(); // after the winners, so a new ambassador's month is final
        \Cityrova\Modules\Share\OgImageService::sweep();
    }

    /**
     * Runs one queued job now, in a web request after its answer was sent (AfterResponse), unless a worker
     * already has it. Returns whether it ran here.
     */
    public static function runNow(int $jobId): bool
    {
        $job = Queue::reserveId($jobId, 'web:' . getmypid());
        if ($job === null) {
            return false;
        }
        self::process($job, null);
        return true;
    }

    private static function process(array $job, ?callable $output): void
    {
        $handler = self::HANDLERS[$job['job']] ?? null;
        try {
            if ($handler === null) {
                throw new \RuntimeException('No handler for job ' . $job['job']);
            }
            (new $handler())->handle($job['payload']);
            Queue::complete((int) $job['id']);
            $output && $output("✔ {$job['job']} #{$job['id']}");
        } catch (\Throwable $e) {
            Logger::error('Job failed', ['job' => $job['job'], 'id' => (int) $job['id'], 'error' => $e->getMessage()]);
            Queue::release($job, get_class($e) . ': ' . $e->getMessage());
            $output && $output("✘ {$job['job']} #{$job['id']}: {$e->getMessage()}");
        }
    }
}
