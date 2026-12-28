<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Platform\Contract\SchedulesAcrossRestarts;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

// Asked by the clock and not by the landing or a cooldown's end, because room can return with no event of its own; every minute, because a look that finds none reads only the install's own records.
#[AsSchedule('catch_up')]
final readonly class CatchUpSchedule implements ScheduleProviderInterface
{
    public const string INTERVAL = '1 minute';

    public function __construct(private SchedulesAcrossRestarts $schedules)
    {
    }

    public function getSchedule(): Schedule
    {
        return $this->schedules->repeating(RecurringMessage::every(self::INTERVAL, new QueueCatchUp()));
    }
}
