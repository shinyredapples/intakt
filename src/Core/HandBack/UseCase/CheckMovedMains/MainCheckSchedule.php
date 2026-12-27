<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\CheckMovedMains;

use Intakt\Core\Platform\Contract\SchedulesAcrossRestarts;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

// Every five minutes and not every minute, because each look fetches every project's mirror, while a check takes minutes itself.
#[AsSchedule('main_check')]
final readonly class MainCheckSchedule implements ScheduleProviderInterface
{
    public const string INTERVAL = '5 minutes';

    public function __construct(private SchedulesAcrossRestarts $schedules)
    {
    }

    public function getSchedule(): Schedule
    {
        return $this->schedules->repeating(RecurringMessage::every(self::INTERVAL, new QueueMainChecks()));
    }
}
