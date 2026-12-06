<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Override;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

// Run by `messenger:consume scheduler_resume`, a few seconds apart because the poll is the only clock a resume has: no step waits for a back-off time.
#[AsSchedule('resume')]
final readonly class ResumeInterruptedStepsSchedule implements ScheduleProviderInterface
{
    public const string INTERVAL = '5 seconds';

    #[Override]
    public function getSchedule(): Schedule
    {
        return new Schedule()->add(RecurringMessage::every(self::INTERVAL, new ResumeInterruptedSteps()));
    }
}
