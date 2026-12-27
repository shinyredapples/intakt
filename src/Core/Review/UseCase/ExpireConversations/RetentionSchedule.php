<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\ExpireConversations;

use Intakt\Core\Platform\Contract\SchedulesAcrossRestarts;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

// Run by `messenger:consume scheduler_retention`, in the watcher's consumer. Every ten minutes, because a conversation holds the reviewed code and should not outlive its days by much.
#[AsSchedule('retention')]
final readonly class RetentionSchedule implements ScheduleProviderInterface
{
    public const string INTERVAL = '10 minutes';

    public function __construct(private SchedulesAcrossRestarts $schedules)
    {
    }

    public function getSchedule(): Schedule
    {
        return $this->schedules->repeating(RecurringMessage::every(self::INTERVAL, new ExpireConversations()));
    }
}
