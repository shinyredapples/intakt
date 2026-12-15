<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use NoDiscard;

interface MeasuredUse
{
    public const int WRITER_CLOCK_SKEW_SECONDS = 5;

    #[NoDiscard]
    public function record(WindowReading $reading): ReadingOutcome;

    // The age of the reading is measured at $at when given, so one decision reads every window at one instant; without it, at the store's own clock.
    public function of(Account $account, UsageWindow $window, ?DateTimeImmutable $at = null): ?WindowUse;

    // The newest reading that existed at $at: one taken up to WRITER_CLOCK_SKEW_SECONDS later still counts, because a live writer's clock may run a moment ahead of the decider's, while a reading of a later moment (a replay of an earlier one) does not; an older reading is returned when a later one is left out.
    public function asOf(Account $account, UsageWindow $window, DateTimeImmutable $at): ?WindowUse;
}
