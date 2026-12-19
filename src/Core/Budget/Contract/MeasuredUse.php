<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use NoDiscard;

interface MeasuredUse
{
    #[NoDiscard]
    public function record(WindowReading $reading): ReadingOutcome;

    // The latest reading taken at or before $at when given, aged at $at, so one decision reads every window at one instant and sees only what existed then; without it, at the store's own clock.
    public function of(Account $account, UsageWindow $window, ?DateTimeImmutable $at = null): ?WindowUse;
}
