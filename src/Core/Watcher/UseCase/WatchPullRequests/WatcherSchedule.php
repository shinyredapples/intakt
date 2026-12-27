<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Platform\Contract\SchedulesAcrossRestarts;
use Intakt\Core\Watcher\Contract\WatchTick;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\CallbackMessageProvider;

// Run by `messenger:consume scheduler_watcher`, because the tick is the only trigger until webhooks (plan task T32) and stays the fallback after.
#[AsSchedule('watcher')]
final readonly class WatcherSchedule implements ScheduleProviderInterface
{
    public const string INTERVAL = WatchTick::INTERVAL;

    public function __construct(private WatchedProjects $projects, private ProjectTurns $turns, private SchedulesAcrossRestarts $schedules)
    {
    }

    // As many messages as projects, because every project is due once a minute; which project a message looks at is decided when it is sent.
    public function getSchedule(): Schedule
    {
        return $this->schedules->repeating(...array_map(
            fn (int $turn): RecurringMessage => RecurringMessage::every(self::INTERVAL, new CallbackMessageProvider($this->turns->next(...), 'turn '.$turn, WatchPullRequests::class)),
            array_keys($this->projects->names()),
        ));
    }
}
