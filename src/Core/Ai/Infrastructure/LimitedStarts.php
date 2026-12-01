<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// When each account of a provider can start, and which of them limited this call, at one clock read, so every wait of one decision counts from the same moment; excluded from the container because AccountFailoverPlatform builds one per decision.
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

    // Rounded and at least a second only here, because two ends compared as whole seconds can tie while one is later.
    public function secondsUntil(DateTimeImmutable $start): int
    {
        return max(1, AccountWaits::secondsLeft($start, $this->now));
    }

    public function inAStore(): DateTimeImmutable
    {
        return min($this->starts);
    }

    // While a limited account is startable, a hold that just ended never shortens the wait, because the next call could be sent to the limited one. An unpinned call's limit cools the account, so it keeps the stored wait.
    public function soonest(): DateTimeImmutable
    {
        $soonest = $this->failures->isPinned() ? $this->soonestBeside(array_filter($this->starts, fn (DateTimeImmutable $start): bool => $start > $this->now || !$this->isStartable($this->limits))) : null;

        return $soonest ?? $this->inAStore();
    }

    // Beside the limited accounts only a hold still ahead counts, and none of a rejected key, because the call ends by its limit. Null without a limited account.
    public function secondsNamed(): ?int
    {
        $soonest = $this->soonestBeside(array_filter($this->starts, fn (DateTimeImmutable $start, string $name): bool => $start > $this->now && !$this->failures->wasRejected(new Account($this->provider, $name)), ARRAY_FILTER_USE_BOTH));

        return $soonest instanceof DateTimeImmutable ? $this->secondsUntil($soonest) : null;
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

    // Never by the named wait, because a stored hold can name it while an unsaved limit runs.
    public function coolingDown(int $seconds): EveryAccountCoolingDown
    {
        return [] === $this->unsaved() ? new EveryAccountCoolingDown($this->provider, $seconds) : EveryAccountCoolingDown::inNoStore($this->provider, $seconds);
    }

    // Also one whose stored hold ended while the accounts were ranked, because its limit still runs.
    public function isALimitedOneStartable(RankedAccounts $ranked): bool
    {
        return array_any($ranked->inOrder, fn (Account $account): bool => $this->failures->wasLimited($account)) || $this->isStartable($this->unsaved());
    }

    /**
     * @param array<string, DateTimeImmutable> $limits
     */
    private function isStartable(array $limits): bool
    {
        return array_any(array_keys($limits), fn (string $name): bool => $this->starts[$name] <= $this->now);
    }

    // The one rule for a limit this call met (issues #2861 and #4350): it counts until its own end or the account's later start, because no store may have saved it.
    /**
     * @param array<string, DateTimeImmutable> $others
     */
    private function soonestBeside(array $others): ?DateTimeImmutable
    {
        $limited = array_map(fn (string $name): DateTimeImmutable => max($this->limits[$name], $this->starts[$name]), array_keys($this->limits));

        return [] === $limited ? null : min([...$limited, ...array_values(array_diff_key($others, $this->limits))]);
    }

    // The running limits that outlast what a store holds, of a pinned call only, because another one's cools the account. A ceiling saves no limit.
    /**
     * @return array<string, DateTimeImmutable>
     */
    private function unsaved(): array
    {
        return $this->failures->isPinned() ? array_filter($this->limits, fn (DateTimeImmutable $limit, string $name): bool => $limit > max($this->now, $this->stored[$name] ?? $this->now), ARRAY_FILTER_USE_BOTH) : [];
    }
}
