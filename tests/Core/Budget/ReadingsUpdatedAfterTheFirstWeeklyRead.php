<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\MeasuredUse;
use Intakt\Core\Budget\Contract\ReadingOutcome;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Override;

// Records the update right after the first read of that account's week, so a decision that reads the week twice sees two different readings.
final class ReadingsUpdatedAfterTheFirstWeeklyRead implements MeasuredUse
{
    public private(set) int $weeklyReads = 0;

    public function __construct(
        private readonly ReadingsInMemory $readings,
        private readonly WindowReading $update,
    ) {
    }

    #[Override]
    public function record(WindowReading $reading): ReadingOutcome
    {
        return $this->readings->record($reading);
    }

    #[Override]
    public function of(Account $account, UsageWindow $window): ?WindowUse
    {
        $use = $this->readings->of($account, $window);
        if (UsageWindow::Weekly === $window && $account->key() === $this->update->account->key() && 0 === $this->weeklyReads++) {
            $this->readings->record($this->update);
        }

        return $use;
    }
}
