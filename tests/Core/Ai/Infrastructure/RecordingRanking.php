<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Override;

// Keeps the owner's order, leaves no account out and remembers the picks it was asked to record.
final class RecordingRanking implements AccountRanking
{
    public private(set) ?RankedAccounts $recorded = null;

    #[Override]
    public function rank(array $accounts): RankedAccounts
    {
        return new RankedAccounts($accounts, []);
    }

    #[Override]
    public function record(RankedAccounts $ranked): void
    {
        $this->recorded = $ranked;
    }

    #[Override]
    public function recordHandOff(AccountHandOff $handOff): void
    {
    }
}
