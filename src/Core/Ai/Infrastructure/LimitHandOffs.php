<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Throwable;

// Excluded from the container because AccountFailoverPlatform builds one for its provider.
#[Exclude]
final readonly class LimitHandOffs
{
    public function __construct(
        private Provider $provider,
        private ClockInterface $clock,
        private AccountRanking $ranking,
        private AccountCooldowns $cooldowns,
        private LoggerInterface $logger,
    ) {
    }

    // Noted and cooled down here too, because a limit raised by a later conversion step of the answer never reaches AccountPlatform's hooks: the hand-off must still name its cause, and the next call must not go back to the account before its reset. A limit AccountPlatform recorded is left alone, so no window is saved twice.
    public function limited(Account $account, RateLimitExceededException $limit, SendFailures $failures): void
    {
        if (!$failures->record($account, $limit)) {
            return;
        }

        $reset = $limit->getRetryAfter();
        $retryAfter = null === $reset ? null : max(1, $reset);
        $failures->limitedUntil($account, $this->clock->now()->getTimestamp() + min(AccountCooldowns::LONGEST_SECONDS, $retryAfter ?? AccountCooldowns::SECONDS_WITHOUT_RESET));

        try {
            if (null === $retryAfter && $account->provider->spendsAPlan()) {
                $this->cooldowns->coolDownUntilPlanResets($account);
            } else {
                $this->cooldowns->coolDown($account, $retryAfter);
            }
            // Boundary: any failure of the account store is logged, because the call must still reach the next account.
        } catch (Throwable $notSaved) {
            $this->logger->warning('The cooldown of account {account} could not be saved.', ['account' => $account->key(), 'exception' => $notSaved]);
        }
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
