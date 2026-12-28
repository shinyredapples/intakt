<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountChoice;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\CodexLoginState;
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
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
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
        // Only for Codex, because another provider's account is listed here only once its variables are set, while a Codex login is a file the owner copies in later.
        private ?CodexLoginState $codexLogins = null,
    ) {
        $this->modelWaits = new ModelWaits($provider, array_keys($platforms), $cooldowns, $pinnedCooldowns);
        $this->cooling = new CoolingAccounts($provider, $ranking);
    }

    #[Override]
    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $choice = $options[AccountChoice::OPTION] ?? null;
        $except = $choice instanceof AccountChoice ? $choice->except : null;
        // The logins are read again, because the last one can go away after the selection and TierPlatform::invoke() then hands on every account.
        $allowed = null === $except ? $this : $this->usableBeside($except);

        // Handed on whole, because the ranking, the waits and the failover of the call must then all leave the refused account out.
        return $allowed->sentToTheFirstFree($model, $input, $options);
    }

    // The same accounts EnvironmentAccountLogins::codex() picks among for a review job, because an account without a login never cools down and would keep a substitute out for as long as the others are spent (issue #6105). Null when no account has a login.
    public function withUsableAccounts(): ?self
    {
        $logins = $this->codexLogins;
        if (!$logins instanceof CodexLoginState) {
            return $this;
        }

        return $this->over(array_filter($this->platforms, $logins->hasLogin(...), ARRAY_FILTER_USE_KEY));
    }

    // Null when it lists no other account, because a platform over none could neither rank nor send.
    public function without(?string $accountKey): ?self
    {
        return $this->over(array_filter($this->platforms, fn (string $name): bool => new Account($this->provider, $name)->key() !== $accountKey, ARRAY_FILTER_USE_KEY));
    }

    // Never an account without a login, because a retry would be spent on one that cannot sign in; it waits until the owner copies a login in.
    /**
     * @throws EveryAccountCoolingDown
     */
    public function usableBeside(string $accountKey): self
    {
        return $this->withUsableAccounts()?->without($accountKey) ?? throw EveryAccountCoolingDown::besideTheRefusedOne($this->provider);
    }

    public function isEveryAccountRejected(): bool
    {
        return $this->isEveryKeyRejected(new SendFailures());
    }

    // 0 while an account can take the model, else the wait invoke() would report, so tier selection never picks a model whose every account waits for its pin (issue #2860) or is left out by measured room. Records nothing, because a vendor also reads it after a started call.
    public function secondsUntilFree(string|Model $model): int
    {
        $read = $this->modelWaits->withEnds($this->modelWaits->routerProviderOf($model));
        $decision = $this->cooling->rankedWith(array_keys($this->platforms), $read);

        return [] === $decision->inOrder ? $this->secondsUntilStartable($decision, $read) : 0;
    }

    // The same read before a start: one it refuses never reaches invoke(), so it is recorded here; a free one is recorded by invoke().
    public function secondsUntilStart(string|Model $model): int
    {
        $read = $this->modelWaits->withEnds($this->modelWaits->routerProviderOf($model));
        $decision = $this->cooling->rankedWith(array_keys($this->platforms), $read);
        if ([] !== $decision->inOrder) {
            return 0;
        }

        $this->recordPick($decision, $read);

        return $this->secondsUntilStartable($decision, $read);
    }

    // Asked after a wait read, so a tier can tell a rate limit from an outage; every account must be limited for the model, and an account that is free, rejected its key or cools for anything else reads as not limited, so an unsure read ends as an outage (issue #4437).
    public function isEveryAccountLimited(string|Model $model, DateTimeImmutable $readAt): bool
    {
        return $this->isEveryAccountLimitedFor($this->modelWaits->routerProviderOf($model), $readAt);
    }

    #[Override]
    public function getModelCatalog(): ModelCatalogInterface
    {
        return array_first($this->platforms)->getModelCatalog();
    }

    /**
     * @param non-empty-string|Model     $model
     * @param array<mixed>|string|object $input
     * @param array<string, mixed>       $options
     */
    private function sentToTheFirstFree(string|Model $model, array|string|object $input, array $options): DeferredResult
    {
        $routerProvider = $this->modelWaits->routerProviderOf($model);
        $failures = new SendFailures($routerProvider);
        $readAt = $this->clock->now();
        $read = $this->modelWaits->withEnds($routerProvider);
        $decision = $this->cooling->rankedWith(array_keys($this->platforms), $read);
        $session = $options[AgentSession::OPTION] ?? null;
        $free = $this->freeAccounts(AgentSession::holderFirst($session instanceof AgentSession ? $session : null, $decision->inOrder), $failures, $routerProvider);
        if ([] === $free) {
            throw $this->recordedRefusal($this->outOfAccounts($this->startsOf($read, $decision->leftOut, $failures), $failures, $readAt), $decision, $read);
        }

        // Recorded as the ranking at the start of the call, not as the account that answers, because the check of each account's wait right before it sends, the failover after a refused send and a limit read from the answer can still move the call; a move after a limit on the picked account is recorded as a hand-off once the answer is read.
        $this->recordPick($decision, $read);
        $this->recordSwitch($free);

        $answer = $this->sentTo($free, new AccountCall($model, $input, $options, $failures, $routerProvider));
        $picked = new Account($this->provider, array_key_first($free));
        $answer->onConvert(function (ResultInterface $result) use ($picked, $answer, $failures): ResultInterface {
            $this->recordHandOff($picked, $answer, $failures);

            return $result;
        });

        return $answer;
    }

    /**
     * @param array<string, PlatformInterface> $platforms
     */
    private function over(array $platforms): ?self
    {
        if ([] === $platforms) {
            return null;
        }

        return clone($this, ['platforms' => $platforms, 'modelWaits' => new ModelWaits($this->provider, array_keys($platforms), $this->cooldowns, $this->pinnedCooldowns)]);
    }

    private function isEveryAccountLimitedFor(?string $routerProvider, DateTimeImmutable $readAt): bool
    {
        return array_all(array_keys($this->platforms), fn (string $name): bool => $this->isLimitedFor(new Account($this->provider, $name), $routerProvider, $readAt));
    }

    // A cooling pin counts as limited for the model it pins, because only a pinned router provider's 429 cools a pin (AccountPlatform::coolDownLimited()); the account is read before the pin, so a pin still cooling after the account was found free outlasted any other window and is the cause left, while a pin read first could end before an outage window that a later read then misses.
    private function isLimitedFor(Account $account, ?string $routerProvider, DateTimeImmutable $readAt): bool
    {
        if ($this->cooldowns->isLimited($account, $readAt)) {
            return true;
        }

        if (null === $routerProvider || $this->cooldowns->isCoolingDown($account)) {
            return false;
        }

        return $this->pinnedCooldowns->isCoolingDownSince(new PinnedProvider($account, $routerProvider), $readAt);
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

    // When each account can start: the later of its end and its left-out end, never before now and at most the longest window, which also stands for a left-out end the ranking cannot name.
    /**
     * @param list<LeftOutAccount> $leftOut
     */
    private function startsOf(AccountWaits $read, array $leftOut, SendFailures $failures): LimitedStarts
    {
        $now = $this->clock->now();
        $longest = $now->modify(sprintf('+%d seconds', AccountCooldowns::LONGEST_SECONDS));
        $leftOutEnds = [];
        foreach ($leftOut as $left) {
            $leftOutEnds[$left->account->name] = $left->resetsAt ?? $longest;
        }

        $starts = [];
        foreach (array_keys($this->platforms) as $name) {
            $starts[$name] = min($longest, max($now, $read->ends[$name] ?? $now, $leftOutEnds[$name] ?? $now));
        }

        return new LimitedStarts($this->provider, $starts, $read->ends, $failures, $now);
    }

    // When every account of the provider rejected its key, in this call or in an earlier one it still cools down from, there is nothing to wait for, so a rejection is thrown; never the provider's own, because its message can echo a key and the judging's failure listener logs what it gets. The limit mark is read as TierPlatform reads it, at the instant before the wait read, so a limit met during the call reaches the catcher marked (issue #4438).
    private function outOfAccounts(LimitedStarts $starts, SendFailures $failures, DateTimeImmutable $readAt): Throwable
    {
        if ($this->isEveryKeyRejected($failures)) {
            return new EveryKeyRejected($this->provider);
        }

        $seconds = $starts->secondsUntil($starts->soonest());

        return $this->isEveryAccountLimitedFor($failures->routerProvider, $readAt) ? $starts->rateLimited($seconds) : $starts->coolingDown($seconds);
    }

    // Judged across calls through the shared cooldowns, because two accounts whose rejections land a moment apart would otherwise each be free in turn and the call would wait forever (one worker's rejection beside another's).
    private function isEveryKeyRejected(SendFailures $failures): bool
    {
        return array_all(array_keys($this->platforms), function (string $name) use ($failures): bool {
            $account = new Account($this->provider, $name);

            return $failures->wasRejected($account) || $this->cooldowns->isRejected($account);
        });
    }

    // By the rejections the refusal itself was judged by, because a second read could record a pick beside a thrown rejection.
    private function recordedRefusal(Throwable $refusal, RankedAccounts $decision, AccountWaits $read): Throwable
    {
        if (!$refusal instanceof EveryKeyRejected) {
            $this->ranking->record($this->cooling->pickOf($decision, $read));
        }

        return $refusal;
    }

    // Never for a provider whose every key is rejected, because the ledger lists only accounts a call could have used; checked here, because another call can reject the last key after the waits were read. Each cooldown end is the one the lookup read, because one counted from now could pass a ceiling that ends later.
    private function recordPick(RankedAccounts $decision, AccountWaits $read): void
    {
        if ($this->isEveryAccountRejected()) {
            return;
        }

        $this->ranking->record($this->cooling->pickOf($decision, $read));
    }

    // Tier selection's wait, with the left-out ends of the one ranking, so it matches the recorded pick.
    private function secondsUntilStartable(RankedAccounts $decision, AccountWaits $read): int
    {
        $starts = $this->startsOf($read, $decision->leftOut, new SendFailures());

        return $starts->secondsUntil($starts->inAStore());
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
        // Names and chains no provider's error, because its message can echo a key; AccountPlatform logs each one instead.
        $answer = $this->firstAnswer($free, $call)
            ?? throw $this->typed(new RuntimeException('All platforms failed.'), $call->failures, $call->routerProvider);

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

    // Null when every account failed while sending. A loop of its own, because Symfony AI's main branch no longer has FailoverPlatform and its replacement, FailoverProvider, hands on the provider's own error (upstream/ai-failover-platform-deferred-rate-limit/REPORT.md).
    /**
     * @param non-empty-array<string, AccountPlatform> $free
     */
    private function firstAnswer(array $free, AccountCall $call): ?DeferredResult
    {
        foreach ($free as $account) {
            $answer = $this->sentToOne($account, $call);
            if ($answer instanceof DeferredResult) {
                return $answer;
            }
        }

        return null;
    }

    private function sentToOne(AccountPlatform $account, AccountCall $call): DeferredResult|false
    {
        try {
            return $account->invoke($call->model, $call->input, $call->options);
            // Boundary: any failure while sending leaves the call to the next account, because AccountPlatform has already logged and recorded what the provider threw.
        } catch (Throwable) {
            return false;
        }
    }

    // The failover's own error names no cause, so a provider whose accounts all cooled down during the call says so like one that was out before it. The unreachable case is a guard for a platform that fails while sending (the HTTP client reports a failed name lookup only when the answer is read): judged over the accounts this call was sent to, because one whose cooldown ended during the call was never tried, and typed so the vendor retries the reviewer like an unreachable endpoint.
    private function typed(RuntimeException $everyAccountFailed, SendFailures $failures, ?string $routerProvider): Throwable
    {
        if ($failures->isEveryTriedUnreachable()) {
            return new EveryEndpointUnreachable($this->provider);
        }

        $readAt = $this->clock->now();
        $read = $this->modelWaits->withEnds($routerProvider);
        $ranked = $this->cooling->rankedWith(array_keys($this->platforms), $read);
        if ([] === $ranked->inOrder) {
            return $this->outOfAccounts($this->startsOf($read, $ranked->leftOut, $failures), $failures, $readAt);
        }

        $starts = $this->startsOf($read, $ranked->leftOut, $failures);
        if (!$starts->endTheCall()) {
            return $everyAccountFailed;
        }

        // A wait of a second instead of the failover's error, because the vendor counts that error as a failure while an account that freed up during the call and was never sent to can take the retry (issue #2860); only an account the ranking still lets start counts, so one at its measured ceiling never asks for a retry it cannot take.
        $freed = $this->freedUntried($ranked, $failures);
        if ($freed && (null === $routerProvider || !$starts->isALimitedOneStartable($ranked))) {
            return $starts->coolingDown(1);
        }

        // A limited account is startable without a window (its pin ended, or a store saved none, issue #3975): the rule's wait, because a flat second would let the caller send every second. An unpinned call keeps the failover's error. The shortest costs one 429, because no store tells the next call which account is limited longer.
        $named = null === $routerProvider ? null : $starts->secondsNamed();

        return null === $named ? $everyAccountFailed : $starts->coolingDown($named);
    }

    private function freedUntried(RankedAccounts $ranked, SendFailures $failures): bool
    {
        return array_any($ranked->inOrder, static fn (Account $account): bool => !$failures->wasTried($account));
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

    // With a free account left the rejection is thrown as KeyRejected, never as the provider's own, because its message can echo a key and the judging's failure listener logs what it gets; sentTo() already hides the provider's own when the key is rejected as the call is sent.
    private function rejectedWhenRead(DeferredResult $answer, SendFailures $failures, ?string $routerProvider): Throwable
    {
        $readAt = $this->clock->now();
        $read = $this->modelWaits->withEnds($routerProvider);
        $ranked = $this->cooling->rankedWith(array_keys($this->platforms), $read);
        if ([] === $ranked->inOrder) {
            return $this->outOfAccounts($this->startsOf($read, $ranked->leftOut, $failures), $failures, $readAt);
        }

        // As in typed(), because KeyRejected starts the call again at once.
        $starts = $this->startsOf($read, $ranked->leftOut, $failures);
        $isUnsavedAlone = $starts->isUnsavedLimitLast() && !$this->freedUntried($ranked, $failures);
        $named = null !== $routerProvider && ($isUnsavedAlone || $starts->isALimitedOneStartable($ranked)) ? $starts->secondsNamed() : null;

        return null === $named ? new KeyRejected($this->accountThatAnswered($answer)) : $starts->coolingDown($named);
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
        $accounts = array_map(fn (string $name): Account => new Account($this->provider, $name), array_keys($this->platforms));

        return array_find($accounts, static fn (Account $account): bool => $account->key() === $key)
            ?? throw new LogicException(sprintf('The answer names no account of provider "%s".', $this->provider->value));
    }
}
