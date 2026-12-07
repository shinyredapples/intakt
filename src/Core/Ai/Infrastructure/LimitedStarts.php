<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// When each account of a provider can start, and which limited this call, at one clock read, because a decision's waits count from one moment; excluded from the container because AccountFailoverPlatform builds one per decision.
#[Exclude]
final readonly class LimitedStarts
{
    /**
     * @var array<string, DateTimeImmutable>
     */
    private array $limits;

    /**
     * @param non-empty-array<string, DateTimeImmutable> $starts
     * @param array<string, DateTimeImmutable>           $stored
     */
    public function __construct(
        private Provider $provider,
        private array $starts,
        private array $stored,
        private SendFailures $failures,
        private DateTimeImmutable $now,
    ) {
        $limits = [];
        foreach (array_keys($starts) as $name) {
            $limit = $failures->limitedEnd(new Account($provider, $name));
            if ($limit instanceof DateTimeImmutable) {
                $limits[$name] = $limit;
            }
        }

        $this->limits = $limits;
    }

    // Rounded only here, because two ends compared as whole seconds can tie while one is later.
    public function secondsUntil(DateTimeImmutable $start): int
    {
        return max(1, AccountWaits::secondsLeft($start, $this->now));
    }

    public function inAStore(): DateTimeImmutable
    {
        return min($this->starts);
    }

    // An unpinned call's limit cools the account, so it keeps the stored wait.
    public function soonest(): DateTimeImmutable
    {
        return [] === $this->unsaved() ? $this->inAStore() : $this->earliest();
    }

    public function secondsNamed(): ?int
    {
        return [] === $this->limits ? null : $this->secondsUntil($this->earliest());
    }

    // A limit no store saved is waited out beside any other failure too, because the next call would be sent to it again at once (issue #4350).
    public function endTheCall(): bool
    {
        return $this->failures->endedByLimits() || $this->isUnsavedLimitLast();
    }

    public function isUnsavedLimitLast(): bool
    {
        return array_any($this->unsaved(), fn (DateTimeImmutable $limit, string $name): bool => $limit > $this->starts[$name]);
    }

    // Never by the named wait, because a stored hold can name it beside an unsaved limit.
    public function coolingDown(int $seconds): EveryAccountCoolingDown
    {
        return [] === $this->unsaved() ? new EveryAccountCoolingDown($this->provider, $seconds) : EveryAccountCoolingDown::inNoStore($this->provider, $seconds);
    }

    // For a provider whose every account carries the limit mark; an unsaved limit stays unmarked, because only a stored window carries a provider's limit mark (issue #4437).
    public function rateLimited(int $seconds): EveryAccountCoolingDown
    {
        return [] === $this->unsaved() ? EveryAccountCoolingDown::rateLimited($this->provider, $seconds) : EveryAccountCoolingDown::inNoStore($this->provider, $seconds);
    }

    // Also one whose stored hold ended while the accounts were ranked, because its limit still runs.
    public function isALimitedOneStartable(RankedAccounts $ranked): bool
    {
        return array_any($ranked->inOrder, fn (Account $account): bool => $this->failures->wasLimited($account)) || $this->isUnsavedLimitStartable();
    }

    // Within the one-second floor, because the retry comes then.
    private function isUnsavedLimitStartable(): bool
    {
        $retry = $this->now->modify('+1 second');

        return array_any($this->unsaved(), fn (DateTimeImmutable $limit, string $name): bool => $limit > $retry && $this->starts[$name] <= $retry);
    }

    // The running limits that outlast what a store holds, of a pinned call only, because another one's cools the account. A ceiling saves no limit.
    /**
     * @return array<string, DateTimeImmutable>
     */
    private function unsaved(): array
    {
        return $this->failures->isPinned() ? array_filter($this->limits, fn (DateTimeImmutable $limit, string $name): bool => $limit > max($this->now, $this->stored[$name] ?? $this->now), ARRAY_FILTER_USE_BOTH) : [];
    }

    // The one rule for a limit this call met (issues #2861 and #4350), because no store may hold it: the earliest end still ahead of an account with no rejected key, or of one already free, which counts only when a retry cannot reach a running unsaved limit.
    private function earliest(): DateTimeImmutable
    {
        $ends = [];
        foreach ($this->starts as $name => $start) {
            $account = new Account($this->provider, $name);
            $end = max($start, $this->limits[$name] ?? $start);
            if (!$this->failures->wasRejected($account) && ($end > $this->now || $this->isFreeForARetry($account))) {
                $ends[] = $end;
            }
        }

        return min([] === $ends ? $this->starts : $ends);
    }

    // Not one that failed otherwise, unless a stored hold of it ended, because the retry would meet that failure each second.
    private function isFreeForARetry(Account $account): bool
    {
        return !$this->isUnsavedLimitStartable() && (isset($this->limits[$account->name]) || ([] !== $this->unsaved() && (isset($this->stored[$account->name]) || !$this->failures->wasTried($account))));
    }
}
