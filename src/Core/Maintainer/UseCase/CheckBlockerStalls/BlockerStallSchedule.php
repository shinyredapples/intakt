<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\CheckBlockerStalls;

use Intakt\Core\Platform\Contract\SchedulesAcrossRestarts;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

// Every minute, because nothing happens on a stalled blocker, so no event could start the check.
#[AsSchedule('blocker_stalls')]
final readonly class BlockerStallSchedule implements ScheduleProviderInterface
{
    public const string INTERVAL = '1 minute';

    public function __construct(private SchedulesAcrossRestarts $schedules)
    {
    }

    public function getSchedule(): Schedule
    {
        return $this->schedules->repeating(RecurringMessage::every(self::INTERVAL, new CheckBlockerStalls()));
    }
}
