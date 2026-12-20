<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\CheckLandingSlots;

use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

// scheduler_landing recovers stalled slots even when no heads arrive.
#[AsSchedule('landing')]
final readonly class LandingSchedule implements ScheduleProviderInterface
{
    public const string INTERVAL = '1 minute';

    public function getSchedule(): Schedule
    {
        return new Schedule()->add(RecurringMessage::every(self::INTERVAL, new CheckLandingSlots()));
    }
}
