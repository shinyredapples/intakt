<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryEndpointUnreachable;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\KeyRejected;
use Intakt\Core\Ai\Contract\PinnedProvider;
use Intakt\Core\Ai\Contract\PinnedProviderCooldowns;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountRanking;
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
    ) {
        $this->modelWaits = new ModelWaits($provider, array_keys($platforms), $cooldowns, $pinnedCooldowns, $clock);
        $this->cooling = new CoolingAccounts($provider, $ranking);
    }

    #[Override]
    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $failures = new SendFailures();
        $routerProvider = $this->modelWaits->routerProviderOf($model);
        $read = $this->modelWaits->withEnds($routerProvider);
        $waits = $read->waits;
        $decision = $this->cooling->rankedWith($this->startable($waits), $waits);
        // Recorded as the ranking at the start of the call, not as the account that answers, because the check of each account's wait right before it sends and the failover after a refused send can still move the call; recordHandOff() records that move.
        $this->recordPick($decision, $read);
        $free = $this->freeAccounts($decision->inOrder, $failures, $routerProvider);
        if ([] === $free) {
            throw $this->outOfAccounts($decision, $waits, $failures);
        }

        $this->recordSwitch($free);

        try {
            $answer = $this->failover($free)->invoke($model, $input, $options);
        } catch (RuntimeException $everyAccountFailed) {
            throw $this->typed($everyAccountFailed, $failures, $routerProvider);
        }

        $handOff = fn (RateLimitExceededException $limited, DeferredResult $read): DeferredResult => $this->handedOff($limited, $read, $model, $input, $options, $failures, $routerProvider);
        $converter = new TypedRejectionConverter($answer, fn (DeferredResult $read): Throwable => $this->rejectedWhenRead($read, $failures, $routerProvider), $handOff);

        return $this->typedWhenRead($converter, $decision, $failures, $options);
    }

    // 0 while an account can take the model, else the wait invoke() would report, by the same reads of the cooldowns, the pins and the ranking, so tier selection never picks a model whose every account waits for its pin (issue #2860) or is left out by measured room. Tier selection reads this only right before a start, and a start it refuses never reaches invoke(), so the refused start is recorded here; a free one is recorded by invoke().
    public function secondsUntilFree(string|Model $model): int
    {
        $read = $this->modelWaits->withEnds($this->modelWaits->routerProviderOf($model));
        $waits = $read->waits;
        $ranked = $this->startable($waits);
        if ([] !== $ranked->inOrder) {
            return 0;
        }

        $decision = $this->cooling->rankedWith($ranked, $waits);
        $this->recordPick($decision, $read);

        return $this->secondsUntilStartable($decision, $waits);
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
        $accounts = [];
        foreach (array_keys($this->platforms) as $name) {
            if (0 === $waits[$name]) {
                $accounts[] = new Account($this->provider, $name);
            }
        }

        return $this->ranking->rank($accounts);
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
    /**
     * @param array<string, int> $waits
     */
    private function outOfAccounts(RankedAccounts $decision, array $waits, SendFailures $failures): Throwable
    {
        if ($this->isEveryKeyRejected($failures)) {
            return new EveryKeyRejected($this->provider);
        }

        return new EveryAccountCoolingDown($this->provider, $this->secondsUntilStartable($decision, $waits));
    }

    // The soonest moment any account can start again. Per account the longer of its cooldown's wait, from the read that found no account free and never a second read, and its left-out end, because an account that is both cooling down and at a ceiling starts only once both have ended; then the shortest across the accounts. At least a second, so a refused call never waits 0 s, and at most the longest window, which also stands for an end the ranking cannot name. The left-out ends come from the decision CoolingAccounts::rankedWith() built, never a second ranking, so the wait matches the recorded pick.
    /**
     * @param array<string, int> $waits
     */
    private function secondsUntilStartable(RankedAccounts $decision, array $waits): int
    {
        $leftOut = $this->leftOutWaits($decision->leftOut);
        $perAccount = [];
        foreach ($waits as $name => $wait) {
            $perAccount[] = max($wait, $leftOut[$name] ?? 0);
        }

        return max(1, min([AccountCooldowns::LONGEST_SECONDS, ...$perAccount]));
    }

    /**
     * @param list<LeftOutAccount> $leftOut
     *
     * @return array<string, int>
     */
    private function leftOutWaits(array $leftOut): array
    {
        $now = $this->clock->now()->getTimestamp();
        $waits = [];
        foreach ($leftOut as $left) {
            $waits[$left->account->name] = $left->resetsAt instanceof DateTimeImmutable ? max(1, $left->resetsAt->getTimestamp() - $now) : AccountCooldowns::LONGEST_SECONDS;
        }

        return $waits;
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

    // Judged across calls through the shared cooldowns, because two accounts whose rejections land a moment apart would otherwise each be free in turn and the call would wait forever (one worker's rejection beside another's).
    private function isEveryKeyRejected(SendFailures $failures): bool
    {
        foreach (array_keys($this->platforms) as $name) {
            $account = new Account($this->provider, $name);
            if (!$failures->wasRejected($account) && !$this->cooldowns->isRejected($account)) {
                return false;
            }
        }

        return true;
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
        if ($failures->isEveryTriedUnreachable()) {
            return new EveryEndpointUnreachable($this->provider);
        }

        $waits = $this->waits($routerProvider);
        $ranked = $this->startable($waits);
        if ([] === $ranked->inOrder) {
            return $this->outOfAccounts($this->cooling->rankedWith($ranked, $waits), $waits, $failures);
        }

        if (!$failures->isEveryTriedLimited()) {
            return $everyAccountFailed;
        }

        // A wait of a second instead of the failover's error, because the vendor counts that error as a failure while an account that freed up during the call and was never sent to can take the retry (issue #2860); only an account the ranking still lets start counts, so one at its measured ceiling never asks for a retry it cannot take.
        if ($this->freedUntried($ranked, $failures)) {
            return new EveryAccountCoolingDown($this->provider, 1);
        }

        // Every free account was sent to and limited, so no window stands: a pin ended between its save and this read, or a store saved none (issue #3975). A pinned call then waits the shortest time its limits named, never a flat second, because a store that keeps refusing saves would otherwise let the caller send again every second against a longer reset. An unpinned call keeps the failover's error.
        $named = null === $routerProvider ? null : $this->shortestWaitNamed($waits, $failures);

        return null === $named ? $everyAccountFailed : new EveryAccountCoolingDown($this->provider, $named);
    }

    // Through ModelWaits, because tier selection must read the same values that decide which accounts are free and how long the call waits.
    /**
     * @return array<string, int>
     */
    private function waits(?string $routerProvider): array
    {
        return $this->modelWaits->perAccount($routerProvider);
    }

    private function freedUntried(RankedAccounts $ranked, SendFailures $failures): bool
    {
        return array_any($ranked->inOrder, static fn (Account $account): bool => !$failures->wasTried($account));
    }

    // Per limited account the longer of what its limit still has to run and the window now stored for it, because another worker can have extended a window that this call's own limit names shorter. An account the call never sent to counts with its stored wait above zero, as in outOfAccounts(), so the wait does not depend on whether a limited account's window was saved. Null when no account of the call recorded a limit.
    /**
     * @param array<string, int> $waits
     */
    private function shortestWaitNamed(array $waits, SendFailures $failures): ?int
    {
        $now = $this->clock->now()->getTimestamp();
        $named = [];
        $stored = [];
        foreach (array_keys($this->platforms) as $name) {
            $account = new Account($this->provider, $name);
            $left = $failures->limitedWait($account, $now);
            if (null !== $left) {
                $named[] = max($left, $waits[$name] ?? 0);
            } elseif (!$failures->wasTried($account) && ($waits[$name] ?? 0) > 0) {
                $stored[] = $waits[$name];
            }
        }

        return [] === $named ? null : min([...$named, ...$stored]);
    }

    // A limit read from an answer before it starts goes to the next ranked account of this provider that the call has not been sent to yet, never one sent to before and never another provider's; with none left the limit is thrown as before, so the vendor's wait, stand-in and catch-up rules apply unchanged.
    /**
     * @param array<string, mixed> $options
     */
    private function handedOff(RateLimitExceededException $limited, DeferredResult $read, string|Model $model, array|string|object $input, array $options, SendFailures $failures, ?string $routerProvider): DeferredResult
    {
        $this->noteLimit($this->accountThatAnswered($read), $limited, $failures);
        $untried = array_values(array_filter($this->startable($this->waits($routerProvider))->inOrder, static fn (Account $account): bool => !$failures->wasTried($account)));
        $free = $this->freeAccounts($untried, $failures, $routerProvider);
        if ([] === $free) {
            throw $limited;
        }

        $this->logger->info('An account of {provider} hit a limit before its answer started, so the call goes to account {next}.', ['provider' => $this->provider->value, 'next' => array_key_first($free)]);

        try {
            return $this->failover($free)->invoke($model, $input, $options);
        } catch (RuntimeException $everyAccountFailed) {
            throw $this->typed($everyAccountFailed, $failures, $routerProvider);
        }
    }

    // AccountPlatform notes a limit its own answer reports; this covers one raised by a later conversion step of the answer, which its hooks never see, so the hand-off still names its cause.
    private function noteLimit(Account $account, RateLimitExceededException $limited, SendFailures $failures): void
    {
        $now = $this->clock->now()->getTimestamp();
        if (null !== $failures->limitedWait($account, $now)) {
            return;
        }

        $failures->limitedUntil($account, $now + min(AccountCooldowns::LONGEST_SECONDS, max(1, $limited->getRetryAfter() ?? AccountCooldowns::SECONDS_WITHOUT_RESET)));
    }

    // One record per call, written only once an answer was read, never for a call no account answered, and only when this call saw the picked account's own limit: an account skipped for a stored wait can be cooling down from an error or a rejection another worker saw, which is no limit hand-off. The account that answered comes from the answer's own metadata.
    private function recordHandOff(DeferredResult $answer, RankedAccounts $decision, SendFailures $failures): void
    {
        $picked = array_first($decision->inOrder);
        $answered = $this->accountThatAnswered($answer);
        if (!$picked instanceof Account || $picked->key() === $answered->key() || null === $failures->limitedWait($picked, $this->clock->now()->getTimestamp())) {
            return;
        }

        $this->ranking->recordHandOff(new AccountHandOff($this->provider, $picked, AccountHandOff::CAUSE_LIMIT, $answered, $this->clock->now()));
    }

    // With a free account left the rejection is thrown as KeyRejected, never as the provider's own, because its message can echo a key and the judging's failure listener logs what it gets; FailoverPlatform already hides the provider's own when the key is rejected as the call is sent.
    private function rejectedWhenRead(DeferredResult $answer, SendFailures $failures, ?string $routerProvider): Throwable
    {
        $waits = $this->waits($routerProvider);
        $ranked = $this->startable($waits);
        if ([] !== $ranked->inOrder) {
            return new KeyRejected($this->accountThatAnswered($answer));
        }

        return $this->outOfAccounts($this->cooling->rankedWith($ranked, $waits), $waits, $failures);
    }

    // A key rejected when the answer is read follows the same rule as one rejected as the call is sent, because an account cooling down from a limit beside it is free again after its wait. A limit read before the answer starts goes to the next ranked account instead (handedOff()).
    // After a hand-off the answer read is another account's, so the account named on the result follows it, also when that answer fails, because the usage ledger books a round on the account its result names.
    /**
     * @param array<string, mixed> $options
     */
    private function typedWhenRead(TypedRejectionConverter $converter, RankedAccounts $decision, SendFailures $failures, array $options): DeferredResult
    {
        $answer = $converter->answer();
        $typed = new DeferredResult($converter, $answer->getRawResult(), $options);
        $typed->getMetadata()->set($answer->getMetadata()->all());
        $named = static fn (): mixed => $converter->answer()->getMetadata()->get(Account::METADATA);
        $typed->onError(static fn (Throwable $failure) => $typed->getMetadata()->add(Account::METADATA, $named()));
        $typed->onConvert(function (ResultInterface $result) use ($typed, $converter, $named, $decision, $failures): ResultInterface {
            $result->getMetadata()->add(Account::METADATA, $named());
            $typed->getMetadata()->add(Account::METADATA, $named());
            $this->recordHandOff($converter->answer(), $decision, $failures);

            return $result;
        });

        return $typed;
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
