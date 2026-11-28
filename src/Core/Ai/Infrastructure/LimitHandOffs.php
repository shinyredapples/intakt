<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Excluded from the container because AccountFailoverPlatform builds one for its provider.
#[Exclude]
final readonly class LimitHandOffs
{
    public function __construct(
        private Provider $provider,
        private ClockInterface $clock,
        private AccountRanking $ranking,
    ) {
    }

    // Noted here too, because a limit raised by a later conversion step of the answer never reaches AccountPlatform's hooks, and the hand-off must still name its cause.
    public function limited(Account $account, RateLimitExceededException $limit, SendFailures $failures): void
    {
        $now = $this->clock->now()->getTimestamp();
        if (null !== $failures->limitedWait($account, $now)) {
            return;
        }

        $failures->limitedUntil($account, $now + min(AccountCooldowns::LONGEST_SECONDS, max(1, $limit->getRetryAfter() ?? AccountCooldowns::SECONDS_WITHOUT_RESET)));
    }

    // One record per call, written only once an answer was read, and only when this call saw the picked account's own limit, because an account skipped for a stored wait can be cooling down from an error or a rejection another worker saw, which is no limit hand-off.
    public function answered(Account $answered, RankedAccounts $decision, SendFailures $failures): void
    {
        $picked = array_first($decision->inOrder);
        if (!$picked instanceof Account || $picked->key() === $answered->key() || null === $failures->limitedWait($picked, $this->clock->now()->getTimestamp())) {
            return;
        }

        $this->ranking->recordHandOff(new AccountHandOff($this->provider, $picked, AccountHandOff::CAUSE_LIMIT, $answered, $this->clock->now()));
    }
}
