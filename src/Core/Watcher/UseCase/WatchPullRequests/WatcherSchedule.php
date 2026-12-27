<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Platform\Contract\SchedulesAcrossRestarts;
use Intakt\Core\Watcher\Contract\WatchTick;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

// Run by `messenger:consume scheduler_watcher`, because the tick is the only trigger until webhooks (plan task T32) and stays the fallback after.
#[AsSchedule('watcher')]
final readonly class WatcherSchedule implements ScheduleProviderInterface
{
    public const string INTERVAL = WatchTick::INTERVAL;

    public function __construct(private WatchedProjects $projects, private SchedulesAcrossRestarts $schedules)
    {
    }

    public function getSchedule(): Schedule
    {
        return $this->schedules->repeating(...array_map(
            static fn (string $project): RecurringMessage => RecurringMessage::every(self::INTERVAL, new WatchPullRequests($project)),
            $this->projects->names(),
        ));
    }
}
