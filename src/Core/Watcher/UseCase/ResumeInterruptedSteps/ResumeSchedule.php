<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Intakt\Core\Budget\UseCase\NoticeLongDrain\NoticeLongDrain;
use Override;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

// Run by its own `messenger:consume scheduler_resume`, because a watcher tick over many projects can take longer than this interval and would hold the resume back; the drain notice rides along because this schedule runs on an install with no watched project.
#[AsSchedule('resume')]
final readonly class ResumeSchedule implements ScheduleProviderInterface
{
    public const string INTERVAL = '5 seconds';
    public const string DRAIN_INTERVAL = '1 minute';

    #[Override]
    public function getSchedule(): Schedule
    {
        return new Schedule()
            ->add(RecurringMessage::every(self::INTERVAL, new ResumeInterruptedSteps()))
            ->add(RecurringMessage::every(self::DRAIN_INTERVAL, new NoticeLongDrain()));
    }
}
