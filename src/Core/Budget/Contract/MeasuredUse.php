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

    // The age of the reading is measured at $at when given, so one decision reads every window at one instant; without it, at the store's own clock.
    public function of(Account $account, UsageWindow $window, ?DateTimeImmutable $at = null): ?WindowUse;

    // The newest reading taken at or before the later of $at and the store's own clock: a replay's clock stands at the replayed moment, so a reading of a later moment does not count there, while a live writer that stored a reading after the decider read the clock has already dropped the older readings, so its reading is the one that counts.
    public function asOf(Account $account, UsageWindow $window, DateTimeImmutable $at): ?WindowUse;
}
