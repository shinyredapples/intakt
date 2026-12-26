<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\CheckMovedMains;

use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

// Every five minutes and not every minute, because each look fetches every project's mirror, while a check takes minutes itself.
#[AsSchedule('main_check')]
final readonly class MainCheckSchedule implements ScheduleProviderInterface
{
    public const string INTERVAL = '5 minutes';

    public function getSchedule(): Schedule
    {
        return new Schedule()->add(RecurringMessage::every(self::INTERVAL, new QueueMainChecks()));
    }
}
