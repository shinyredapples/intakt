<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use Intakt\Core\Ai\Contract\Account;
use NoDiscard;

interface MeasuredUse
{
    #[NoDiscard]
    public function record(WindowReading $reading): ReadingOutcome;

    public function of(Account $account, UsageWindow $window): ?WindowUse;

    // Oldest first and in one statement, so the week's first reading and its latest come from one state of the store, as a rate of use needs both.
    /**
     * @return list<WindowUse>
     */
    public function weeklyReadingsOf(Account $account): array;
}
