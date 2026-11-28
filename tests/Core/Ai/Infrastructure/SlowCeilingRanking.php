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
use Symfony\Component\Clock\MockClock;

// Takes a number of seconds to rank accounts and leaves each one at its weekly ceiling, so a platform that counts a cooldown from the clock after the ranking ends it later than the read that found it.
final class SlowCeilingRanking implements AccountRanking
{
    public private(set) ?RankedAccounts $recorded = null;

    public function __construct(
        private readonly MockClock $clock,
        private readonly int $seconds,
        private readonly DateTimeImmutable $resetsAt,
    ) {
    }

    #[Override]
    public function rank(array $accounts): RankedAccounts
    {
        if ([] === $accounts) {
            return new RankedAccounts([], []);
        }

        $this->clock->sleep($this->seconds);

        return new RankedAccounts([], array_map(fn (Account $account): LeftOutAccount => new LeftOutAccount($account, LeftOutCause::AtWeeklyCeiling, $this->resetsAt), $accounts));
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
