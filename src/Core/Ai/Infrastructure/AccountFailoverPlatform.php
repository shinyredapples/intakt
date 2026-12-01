<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryEndpointUnreachable;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\KeyRejected;
use Intakt\Core\Ai\Contract\PinnedProvider;
use Intakt\Core\Ai\Contract\PinnedProviderCooldowns;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountPicks;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\HandOffCause;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\RankedAccounts;
use LogicException;
use Override;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Bridge\Failover\FailoverPlatform;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Throwable;

// The accounts of one provider, listed in the owner's order and ranked by measured room at every call; excluded from the container because config/packages/ai.php defines one per provider with its accounts and the ranking.
#[Exclude]
final readonly class AccountFailoverPlatform implements PlatformInterface
{
    private ModelWaits $modelWaits;
    private CoolingAccounts $cooling;

    /**
     * @param non-empty-array<string, PlatformInterface> $platforms
     */
    public function __construct(
        private Provider $provider,
        private array $platforms,
        private AccountCooldowns $cooldowns,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private PinnedProviderCooldowns $pinnedCooldowns,
        private AccountRanking $ranking,
        private AccountPicks $picks,
    ) {
        $this->modelWaits = new ModelWaits($provider, array_keys($platforms), $cooldowns, $pinnedCooldowns, $clock);
        $this->cooling = new CoolingAccounts($provider, $ranking);
    }

    #[Override]
    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $routerProvider = $this->modelWaits->routerProviderOf($model);
        $failures = new SendFailures($routerProvider);
        $read = $this->modelWaits->withEnds($routerProvider);
        $waits = $read->waits;
        $decision = $this->cooling->rankedWith($this->startable($waits), $waits);
        // Recorded as the ranking at the start of the call, not as the account that answers, because the check of each account's wait right before it sends, the failover after a refused send and a limit read from the answer can still move the call; a move after a limit on the picked account is recorded as a hand-off once the answer is read.
        $this->recordPick($decision, $read);
        $free = $this->freeAccounts(AgentSession::holderFirst($options, $decision->inOrder), $failures, $routerProvider);
        if ([] === $free) {
            throw $this->outOfAccounts($decision, $read, $failures);
        }

        $this->recordSwitch($free);

        $answer = $this->sentTo($free, new AccountCall($model, $input, $options, $failures, $routerProvider));
        $picked = new Account($this->provider, array_key_first($free));
        $answer->onConvert(function (ResultInterface $result) use ($picked, $answer, $failures): ResultInterface {
            $this->recordHandOff($picked, $answer, $failures);

            return $result;
        });

        return $answer;
    }

    // 0 while an account can take the model, else the wait invoke() would report, by the same reads of the cooldowns, the pins and the ranking, so tier selection never picks a model whose every account waits for its pin (issue #2860) or is left out by measured room. Records nothing, because a vendor also reads it after a started call failed, when no start is refused.
    public function secondsUntilFree(string|Model $model): int
    {
        $read = $this->modelWaits->withEnds($this->modelWaits->routerProviderOf($model));
        $ranked = $this->startable($read->waits);

        return [] === $ranked->inOrder ? $this->secondsUntilStartable($this->cooling->rankedWith($ranked, $read->waits), $read) : 0;
    }

    // The same read before a start: one it refuses never reaches invoke(), so it is recorded here; a free one is recorded by invoke().
    public function secondsUntilStart(string|Model $model): int
    {
        $read = $this->modelWaits->withEnds($this->modelWaits->routerProviderOf($model));
        $waits = $read->waits;
        $ranked = $this->startable($waits);
        if ([] !== $ranked->inOrder) {
            return 0;
        }

        $decision = $this->cooling->rankedWith($ranked, $waits);
        $this->recordPick($decision, $read);

        return $this->secondsUntilStartable($decision, $read);
    }

    #[Override]
    public function getModelCatalog(): ModelCatalogInterface
    {
        return array_first($this->platforms)->getModelCatalog();
    }

    // Only the accounts with no cooldown are ranked, because the ranking reads measured room and holds but not this provider's cooldowns.
    /**
     * @param array<string, int> $waits
     */
    private function startable(array $waits): RankedAccounts
    {
        return $this->ranking->rank(array_map(fn (string $name): Account => new Account($this->provider, $name), array_keys($waits, 0, true)));
    }

    // Never for a provider whose every key is rejected, because it takes no call and the ledger lists only accounts a call could have used; the check runs here and not earlier because another call can reject the last key after the waits were read. Each cooldown end counts from the lookup that read it, never from now or a later read, because a slow ranking or lookup would push a cooldown past a ceiling that really ends later.
    private function recordPick(RankedAccounts $decision, AccountWaits $read): void
    {
        if ($this->isEveryKeyRejected(new SendFailures())) {
            return;
        }

        $this->ranking->record($this->cooling->pickOf($decision, $read));
    }

    /**
     * @param list<Account> $ranked
     *
     * @return array<string, AccountPlatform>
     */
    private function freeAccounts(array $ranked, SendFailures $failures, ?string $routerProvider): array
    {
        $free = [];

        foreach ($ranked as $account) {
            // Every free account is read again right before it sends, the first one too, because the read that found it free was made before the scan read the accounts after it and before an earlier account was tried.
            $free[$account->name] = new AccountPlatform($account, $this->platforms[$account->name], $this->cooldowns, $this->clock, $this->logger, $failures, $this->pinnedCooldowns, $this->pinnedOf($account, $routerProvider), $this->modelWaits);
        }

        return $free;
    }

    private function pinnedOf(Account $account, ?string $routerProvider): ?PinnedProvider
    {
        return null === $routerProvider ? null : new PinnedProvider($account, $routerProvider);
    }

    // When every account of the provider rejected its key, in this call or in an earlier one it still cools down from, there is nothing to wait for, so a rejection is thrown; never the provider's own, because its message can echo a key and the judging's failure listener logs what it gets.
    private function outOfAccounts(RankedAccounts $decision, AccountWaits $read, SendFailures $failures): Throwable
    {
        if ($this->isEveryKeyRejected($failures)) {
            return new EveryKeyRejected($this->provider);
        }

        // By the ends at one clock read, because each wait is as old as its lookup and two waits rounded up to the second can tie while one ends later; rounded and at least a second only in the reported number.
        $now = $this->clock->now();
        $own = [];
        foreach ($read->ends as $name => $end) {
            $own[$name] = max($end, $failures->pinnedEnd(new Account($this->provider, $name)) ?? $end);
        }

        $inAStore = $this->soonestStart($decision->leftOut, $read->ends, $now);
        $soonest = $this->soonestStart($decision->leftOut, $own, $now);
        $seconds = max(1, AccountWaits::secondsLeft($soonest, $now));

        return $soonest > $inAStore ? EveryAccountCoolingDown::inNoStore($this->provider, $seconds) : new EveryAccountCoolingDown($this->provider, $seconds);
    }

    // The soonest moment any account can start: per account the later of its end and its left-out end, then the earliest across the accounts, never before $now (an end that has passed is no wait) and at most the longest window, which also stands for a left-out end the ranking cannot name.
    /**
     * @param list<LeftOutAccount>             $leftOut
     * @param array<string, DateTimeImmutable> $ends
     */
    private function soonestStart(array $leftOut, array $ends, DateTimeImmutable $now): DateTimeImmutable
    {
        $longest = $now->modify(sprintf('+%d seconds', AccountCooldowns::LONGEST_SECONDS));
        $leftOutEnds = $this->leftOutEnds($leftOut, $longest);
        $soonest = $longest;
        foreach ($ends as $name => $end) {
            $soonest = min($soonest, max($end, $leftOutEnds[$name] ?? $end));
        }

        return max($now, $soonest);
    }

    /**
     * @param list<LeftOutAccount> $leftOut
     *
     * @return array<string, DateTimeImmutable>
     */
    private function leftOutEnds(array $leftOut, DateTimeImmutable $longest): array
    {
        $ends = [];
        foreach ($leftOut as $left) {
            $ends[$left->account->name] = $left->resetsAt ?? $longest;
        }

        return $ends;
    }

    // Tier selection's wait: the soonest start by the ends of one read, rounded up and at least a second, so a refused call never waits 0 s. The left-out ends come from the decision CoolingAccounts::rankedWith() built, never a second ranking, so the wait matches the recorded pick.
    private function secondsUntilStartable(RankedAccounts $decision, AccountWaits $read): int
    {
        $now = $this->clock->now();

        return max(1, AccountWaits::secondsLeft($this->soonestStart($decision->leftOut, $read->ends, $now), $now));
    }

    /**
     * @param non-empty-array<string, AccountPlatform> $free
     */
    private function recordSwitch(array $free): void
    {
        $first = array_key_first($this->platforms);
        $next = array_key_first($free);
        if ($first === $next) {
            return;
        }

        $this->logger->info('Account {first} of {provider} is cooling down or ranks lower by measured room, so the call goes to account {next}.', ['provider' => $this->provider->value, 'first' => $first, 'next' => $next]);
    }

    /**
     * @param non-empty-array<string, AccountPlatform> $free
     */
    private function sentTo(array $free, AccountCall $call): DeferredResult
    {
        try {
            $answer = $this->failover($free)->invoke($call->model, $call->input, $call->options);
        } catch (RuntimeException $everyAccountFailed) {
            throw $this->typed($everyAccountFailed, $call->failures, $call->routerProvider);
        }

        return $this->typedWhenRead($answer, $free, $call);
    }

    // Only a call that left its picked account for a limit it was answered with is recorded, because the limit is the cause this hand-off covers (T81); a pick skipped by the wait read again right before it sent records none, because the shared cooldowns cannot tell another worker's limit from its rejected key or temporary failure. A call answered by its picked account did not move.
    private function recordHandOff(Account $picked, DeferredResult $answer, SendFailures $failures): void
    {
        $took = $this->accountThatAnswered($answer);
        if ($took->key() === $picked->key() || !$failures->wasLimited($picked)) {
            return;
        }

        $this->picks->recordHandOff(new AccountHandOff($picked, HandOffCause::Limit, $took, $this->clock->now()));
    }

    // Judged across calls through the shared cooldowns, because two accounts whose rejections land a moment apart would otherwise each be free in turn and the call would wait forever (one worker's rejection beside another's).
    private function isEveryKeyRejected(SendFailures $failures): bool
    {
        return array_all(array_keys($this->platforms), function (string $name) use ($failures): bool {
            $account = new Account($this->provider, $name);

            return $failures->wasRejected($account) || $this->cooldowns->isRejected($account);
        });
    }

    // Built per call over the free accounts only, because FailoverPlatform keys its limiter by platform class, which every account of a provider shares, and calls a failed platform again on the next call (upstream/ai-failover-platform-retries-a-failed-platform).
    /**
     * @param non-empty-array<string, AccountPlatform> $free
     */
    private function failover(array $free): FailoverPlatform
    {
        $neverLimits = new RateLimiterFactory(['id' => 'account-failover', 'policy' => 'no_limit'], new InMemoryStorage());

        // A silent logger, because FailoverPlatform logs the provider's message, which can echo a key; AccountPlatform logs each failure by class instead.
        return new FailoverPlatform(array_values($free), $neverLimits, $this->clock, new NullLogger());
    }

    // FailoverPlatform's own error names no cause, so a provider whose accounts all cooled down during the call says so like one that was out before it. The unreachable case is a guard for a platform that fails while sending (the HTTP client reports a failed name lookup only when the answer is read): judged over the accounts this call was sent to, because one whose cooldown ended during the call was never tried, and typed so the vendor retries the reviewer like an unreachable endpoint.
    private function typed(RuntimeException $everyAccountFailed, SendFailures $failures, ?string $routerProvider): Throwable
    {
        // A 429 read from the answer ends here too once no untried account is left (continued()), because it carries no Retry-After (issue #2861).
        if ($failures->isEveryTriedUnreachable()) {
            return new EveryEndpointUnreachable($this->provider);
        }

        $read = $this->modelWaits->withEnds($routerProvider);
        $waits = $read->waits;
        $ranked = $this->startable($waits);
        if ([] === $ranked->inOrder) {
            return $this->outOfAccounts($this->cooling->rankedWith($ranked, $waits), $read, $failures);
        }

        if (!$failures->endedByLimits()) {
            return $everyAccountFailed;
        }

        // A wait of a second instead of the failover's error, because the vendor counts that error as a failure while an account that freed up during the call and was never sent to can take the retry (issue #2860); only an account the ranking still lets start counts, so one at its measured ceiling never asks for a retry it cannot take.
        $freed = $this->freedUntried($ranked, $failures);
        if ($freed && !$this->isALimitedOneStartable($ranked, $failures)) {
            return new EveryAccountCoolingDown($this->provider, 1);
        }

        // A limited account is startable without a window (its pin ended, or a store saved none, issue #3975): the shortest time the limits named, because a flat second would let the caller send every second. An unpinned call keeps the failover's error unless an untried account freed up, because that error counts as a failure. The shortest although another account may be limited longer, because no store tells the next call which: that costs one 429, and continued() answers it.
        $named = null === $routerProvider && !$freed ? null : $this->shortestWaitNamed($read, $failures, $ranked->leftOut);

        return null === $named ? $everyAccountFailed : EveryAccountCoolingDown::inNoStore($this->provider, $named);
    }

    private function freedUntried(RankedAccounts $ranked, SendFailures $failures): bool
    {
        return array_any($ranked->inOrder, static fn (Account $account): bool => !$failures->wasTried($account));
    }

    private function isALimitedOneStartable(RankedAccounts $ranked, SendFailures $failures): bool
    {
        return array_any($ranked->inOrder, static fn (Account $account): bool => $failures->wasLimited($account));
    }

    // Per limited account the latest of its limit's end, the end now stored for it and its left-out end, because another worker can have extended a window that this call's own limit names shorter, and an account at a ceiling cannot take the retry before the ceiling resets. An account the call never sent to counts with its stored hold still ahead, as in outOfAccounts(), so a hold that ended during the scan never shortens the wait. All at one clock read; rounded and at least a second only in the returned number. Null when no account of the call recorded a limit.
    /**
     * @param list<LeftOutAccount> $leftOut
     */
    private function shortestWaitNamed(AccountWaits $read, SendFailures $failures, array $leftOut): ?int
    {
        $now = $this->clock->now();
        $leftOutEnds = $this->leftOutEnds($leftOut, $now->modify(sprintf('+%d seconds', AccountCooldowns::LONGEST_SECONDS)));
        $ends = [];
        $limited = false;
        foreach (array_keys($this->platforms) as $name) {
            $account = new Account($this->provider, $name);
            $stored = $read->ends[$name] ?? $now;
            $held = max($stored, $leftOutEnds[$name] ?? $stored);
            $limit = $failures->limitedEnd($account);
            if ($limit instanceof DateTimeImmutable) {
                $limited = true;
                $ends[] = max($limit, $held);
            } elseif (!$failures->wasTried($account) && $stored > $now) {
                $ends[] = $held;
            }
        }

        return $limited && [] !== $ends ? max(1, AccountWaits::secondsLeft(min($ends), $now)) : null;
    }

    // A key rejected when the answer is read follows the same rule as one rejected as the call is sent, because an account cooling down from a limit beside it is free again after its wait. A limit read from the answer sends the call on to the next ranked account the call was not sent to, and the account that answered is named once it is read, because the copied metadata still names the limited one.
    /**
     * @param non-empty-array<string, AccountPlatform> $free
     */
    private function typedWhenRead(DeferredResult $answer, array $free, AccountCall $call): DeferredResult
    {
        $converter = new TypedRejectionConverter(
            $answer,
            fn (): Throwable => $this->rejectedWhenRead($answer, $call->failures, $call->routerProvider),
            fn (RateLimitExceededException $limit): DeferredResult => $this->continued($limit, $free, $call),
        );
        $typed = new DeferredResult($converter, new AnsweringRawResult($converter), $call->options);
        $typed->getMetadata()->set($answer->getMetadata()->all());
        $typed->onConvert(static function (ResultInterface $result) use ($typed, $converter): ResultInterface {
            $account = $converter->answering()->getMetadata()->get(Account::METADATA);
            $typed->getMetadata()->add(Account::METADATA, $account);
            $result->getMetadata()->add(Account::METADATA, $account);

            return $result;
        });

        return $typed;
    }

    // With a free account left the rejection is thrown as KeyRejected, never as the provider's own, because its message can echo a key and the judging's failure listener logs what it gets; FailoverPlatform already hides the provider's own when the key is rejected as the call is sent.
    private function rejectedWhenRead(DeferredResult $answer, SendFailures $failures, ?string $routerProvider): Throwable
    {
        $read = $this->modelWaits->withEnds($routerProvider);
        $waits = $read->waits;
        $ranked = $this->startable($waits);
        if ([] === $ranked->inOrder) {
            return $this->outOfAccounts($this->cooling->rankedWith($ranked, $waits), $read, $failures);
        }

        // As in typed(), because KeyRejected starts the call again at once, on the limited account.
        $named = null !== $routerProvider && $this->isALimitedOneStartable($ranked, $failures) ? $this->shortestWaitNamed($read, $failures, $ranked->leftOut) : null;

        return null === $named ? new KeyRejected($this->accountThatAnswered($answer)) : EveryAccountCoolingDown::inNoStore($this->provider, $named);
    }

    // Never to another provider, because a review restarts on another vendor only through the stand-in rules (T81); with no account left the limit ends the call through typed(), so the existing wait, stand-in and catch-up rules apply unchanged.
    /**
     * @param non-empty-array<string, AccountPlatform> $free
     */
    private function continued(RateLimitExceededException $limit, array $free, AccountCall $call): DeferredResult
    {
        $left = array_filter($free, fn (string $name): bool => !$call->failures->wasTried(new Account($this->provider, $name)), ARRAY_FILTER_USE_KEY);
        if ([] === $left) {
            throw $this->typed($limit, $call->failures, $call->routerProvider);
        }

        return $this->sentTo($left, $call);
    }

    // Matched against the provider's accounts rather than parsed, so the shape of an account key stays Account's own.
    private function accountThatAnswered(DeferredResult $answer): Account
    {
        $key = $answer->getMetadata()->get(Account::METADATA);
        foreach (array_keys($this->platforms) as $name) {
            $account = new Account($this->provider, $name);
            if ($account->key() === $key) {
                return $account;
            }
        }

        throw new LogicException(sprintf('The answer names no account of provider "%s".', $this->provider->value));
    }
}
