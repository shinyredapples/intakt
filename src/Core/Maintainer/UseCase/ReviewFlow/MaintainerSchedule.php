<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\ReviewFlow;

use Intakt\Core\Maintainer\Contract\MaintainerServices;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

// Run by `messenger:consume scheduler_maintainer`. It checks every hour and ReviewFlowDueHandler queues each week once, from the week's mark in the database, so neither a lost schedule state nor a queue that was down at one check loses a week. Stateful, so a consumer restart does not check twice in one hour; a check missed while no consumer ran comes once, not once per missed hour.
#[AsSchedule('maintainer')]
final readonly class MaintainerSchedule implements ScheduleProviderInterface
{
    public const string INTERVAL = '1 hour';
    // A Monday morning in UTC, so each week's first check comes as that week begins and the review reads the week just ended.
    public const string FIRST_RUN = '2026-11-30 06:00:00 UTC';

    /**
     * @param array<string, mixed> $projects
     */
    public function __construct(
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $projects,
        #[Autowire(service: MaintainerServices::SCHEDULE_STATE)]
        private CacheInterface $state,
        private LockFactory $locks,
    ) {
    }

    public function getSchedule(): Schedule
    {
        // Locked from reading the checkpoint until it is saved after the poll's messages were handled, because a second consumer that polls in between would read the old checkpoint and send the same check again.
        $schedule = new Schedule()->stateful($this->state)->lock($this->locks->createLock(MaintainerServices::SCHEDULE_LOCK))->processOnlyLastMissedRun(true);

        foreach (array_keys($this->projects) as $project) {
            $schedule->add(RecurringMessage::every(self::INTERVAL, new ReviewFlowDue($project), self::FIRST_RUN));
        }

        return $schedule;
    }
}
