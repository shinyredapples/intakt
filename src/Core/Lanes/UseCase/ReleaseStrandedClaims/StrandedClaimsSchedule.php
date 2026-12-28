<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\ReleaseStrandedClaims;

use Intakt\Core\Platform\Contract\SchedulesAcrossRestarts;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

// Every five minutes and not every minute, because each check reads the forge for every slot held without a build, and a claimed rework holds its slot that way (#4688).
#[AsSchedule('stranded_claims')]
final readonly class StrandedClaimsSchedule implements ScheduleProviderInterface
{
    public const string INTERVAL = '5 minutes';

    public function __construct(private SchedulesAcrossRestarts $schedules)
    {
    }

    public function getSchedule(): Schedule
    {
        return $this->schedules->repeating(RecurringMessage::every(self::INTERVAL, new ReleaseStrandedClaims()));
    }
}
