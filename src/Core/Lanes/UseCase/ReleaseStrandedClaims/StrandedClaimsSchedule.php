<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\ReleaseStrandedClaims;

use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

// Every five minutes and not every minute, because each check reads the forge for every slot held without a build, and a claimed rework holds its slot that way (#4688).
#[AsSchedule('stranded_claims')]
final readonly class StrandedClaimsSchedule implements ScheduleProviderInterface
{
    public const string INTERVAL = '5 minutes';

    public function getSchedule(): Schedule
    {
        return new Schedule()->add(RecurringMessage::every(self::INTERVAL, new ReleaseStrandedClaims()));
    }
}
