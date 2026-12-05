<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\ReviewFlow;

use Intakt\Core\Maintainer\Contract\MaintainerServices;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

// Run by `messenger:consume scheduler_maintainer`. Stateful and counted from a fixed first run, because the consumer restarts every hour and a schedule that started afresh on each start would never reach a weekly run; a run missed while no consumer ran comes once, not once per missed week.
#[AsSchedule('maintainer')]
final readonly class MaintainerSchedule implements ScheduleProviderInterface
{
    public const string INTERVAL = '1 week';
    // A Monday morning in UTC, so each review reads the week just ended.
    public const string FIRST_RUN = '2026-11-30 06:00:00 UTC';

    /**
     * @param array<string, mixed> $projects
     */
    public function __construct(
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $projects,
        #[Autowire(service: MaintainerServices::SCHEDULE_STATE)]
        private CacheInterface $state,
    ) {
    }

    public function getSchedule(): Schedule
    {
        $schedule = new Schedule()->stateful($this->state)->processOnlyLastMissedRun(true);

        foreach (array_keys($this->projects) as $project) {
            $schedule->add(RecurringMessage::every(self::INTERVAL, new ReviewFlow((string) $project), self::FIRST_RUN));
        }

        return $schedule;
    }
}
