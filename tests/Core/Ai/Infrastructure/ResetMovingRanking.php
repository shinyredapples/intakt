<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\LeftOutCause;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Override;

// Leaves every account out at its weekly ceiling and moves that reset as soon as a pick is recorded, so a platform that ranks a second time after record() reports another reset than the one it recorded.
final class ResetMovingRanking implements AccountRanking
{
    public private(set) ?RankedAccounts $recorded = null;

    public function __construct(
        private DateTimeImmutable $resetsAt,
        private readonly DateTimeImmutable $resetsAfterRecord,
    ) {
    }

    #[Override]
    public function rank(array $accounts): RankedAccounts
    {
        return new RankedAccounts([], array_map(fn (Account $account): LeftOutAccount => new LeftOutAccount($account, LeftOutCause::AtWeeklyCeiling, $this->resetsAt), $accounts));
    }

    #[Override]
    public function record(RankedAccounts $ranked): void
    {
        $this->recorded = $ranked;
        $this->resetsAt = $this->resetsAfterRecord;
    }

    #[Override]
    public function recordHandOff(AccountHandOff $handOff): void
    {
    }
}
