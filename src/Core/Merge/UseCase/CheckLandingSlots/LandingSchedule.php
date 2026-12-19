<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\CheckLandingSlots;

use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

// Run by `messenger:consume scheduler_landing`, beside the watcher's consumer, so a held slot whose holder stalled or died is freed within a minute even when no head is handed or released meanwhile.
#[AsSchedule('landing')]
final readonly class LandingSchedule implements ScheduleProviderInterface
{
    public const string INTERVAL = '1 minute';

    public function getSchedule(): Schedule
    {
        return new Schedule()->add(RecurringMessage::every(self::INTERVAL, new CheckLandingSlots()));
    }
}
