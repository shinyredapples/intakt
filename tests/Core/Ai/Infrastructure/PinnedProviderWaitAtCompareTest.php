<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use ArrayObject;
use Closure;
use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\PinnedProvider;
use Intakt\Core\Ai\Contract\PinnedProviderCooldowns;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\AccountWaits;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\LimitedStarts;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\PinnedProviderCooldownWindows;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Core\Ai\Infrastructure\TypedRejectionConverter;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\LeftOutCause;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Throwable;

// A wait is judged as the call ends, never by an earlier read, because a hold or a ceiling that ended in between must not hide an unsaved pinned limit.
#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(AccountPlatform::class)]
#[CoversClass(LimitedStarts::class)]
#[CoversClass(ModelWaits::class)]
#[UsesClass(AccountWaits::class)]
#[UsesClass(AccountCooldownWindows::class)]
#[UsesClass(CoolingAccounts::class)]
#[UsesClass(PinnedProviderCooldownWindows::class)]
#[UsesClass(PinnedProvider::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
#[UsesClass(SendFailures::class)]
#[UsesClass(TypedRejectionConverter::class)]
#[UsesClass(Account::class)]
#[UsesClass(Provider::class)]
#[UsesClass(RankedAccounts::class)]
#[UsesClass(LeftOutAccount::class)]
#[UsesClass(LeftOutCause::class)]
final class PinnedProviderWaitAtCompareTest extends TestCase
{
    private const string MODEL = 'owner/model:router';

    private MockClock $clock;
    private RefusingPool $pool;
    private PinnedProviderCooldownWindows $pins;
    private AccountCooldowns $accounts;
    private ?ClockInterface $ticking = null;

    public function testAnUntriedAccountsHoldThatEndsDuringTheScanDoesNotShortenTheUnsavedPinnedLimit(): void
    {
        $clock = $this->clock;
        $until = $clock->now()->modify('+30 seconds');
        $accounts = $this->accounts = self::createStub(AccountCooldowns::class);
        $accounts->method('secondsUntilFree')->willReturnCallback(
            static fn (Account $account): int => 'team' === $account->name ? max(0, $until->getTimestamp() - $clock->now()->getTimestamp()) : 0,
        );
        $accounts->method('freeAt')->willReturnCallback(
            static fn (Account $account): ?DateTimeImmutable => 'team' === $account->name && $clock->now() < $until ? $until : null,
        );
        $platform = $this->platform([Account::DEFAULT => $this->limitedFor(120), 'team' => $this->limitedFor(120)], new ClockMovingAfterARead($this->pins, $clock, $this->pin('team'), 20));

        $this->assertWait(100, false, $this->failureOf($platform->invoke(self::MODEL, 'Review.')));
    }

    #[TestWith(['2026-11-19T12:00:00+00:00', 119.5, false])]
    #[TestWith(['2026-11-19T12:00:00.900000+00:00', 119.2, false])]
    #[TestWith(['2026-11-19T12:00:00+00:00', 121, true])]
    public function testTheLastSecondOfAnUnsavedPinnedLimitAndNoLaterOneOutlastsACeilingThatHasEnded(string $start, float $rankedFor, bool $isInAStore): void
    {
        $clock = $this->startAt($start);
        // Cooling down only once the call ends, because the ranking leaves it out then, for a ceiling that ends while it ranks.
        /** @var ArrayObject<int, bool> $cooling */
        $cooling = new ArrayObject([false]);
        $accounts = $this->accounts = self::createStub(AccountCooldowns::class);
        $accounts->method('freeAt')->willReturnCallback(static fn (): ?DateTimeImmutable => true === $cooling[0] ? $clock->now()->modify('+110 seconds') : null);
        $ranking = $this->ranking(static function (array $ranked) use ($clock, $cooling, $rankedFor): RankedAccounts {
            /** @var list<Account> $ranked */
            if (true !== $cooling[0] || [] === $ranked) {
                return new RankedAccounts($ranked, []);
            }

            $ceiling = new LeftOutAccount($ranked[0], LeftOutCause::AtWeeklyCeiling, $clock->now()->modify('+119100 milliseconds'));
            $clock->sleep($rankedFor);

            return new RankedAccounts([], [$ceiling]);
        });
        $answer = $this->platform([Account::DEFAULT => $this->limitedFor(120)], null, $ranking)->invoke(self::MODEL, 'Review.');
        $cooling[0] = true;

        $this->assertWait(1, $isInAStore, $this->failureOf($answer));
    }

    public function testACeilingOfAnotherAccountIsReadAtTheMomentTheStoredWaitsAreCompared(): void
    {
        $time = $this->clock;
        $clock = $this->ticking = new TickingClock($time);
        $start = $time->now();
        /** @var ArrayObject<int, bool> $cooling */
        $cooling = new ArrayObject([false]);
        $accounts = $this->accounts = self::createStub(AccountCooldowns::class);
        $accounts->method('freeAt')->willReturnCallback(static fn (Account $account): ?DateTimeImmutable => match (true) {
            'team' === $account->name => $time->now()->modify('+1 second'),
            true === $cooling[0] => $time->now()->modify('+118 seconds'),
            default => null,
        });
        $ranking = $this->ranking(static function (array $ranked) use ($clock, $cooling, $start): RankedAccounts {
            /** @var list<Account> $ranked */
            if (true !== $cooling[0] || [] === $ranked) {
                return new RankedAccounts($ranked, []);
            }

            $clock->sleep(117);
            $clock->ticks = true;

            return new RankedAccounts([], [new LeftOutAccount(new Account(Provider::OpenAiCompatible, 'team'), LeftOutCause::AtWeeklyCeiling, $start->modify('+119 seconds'))]);
        });
        $answer = $this->platform([Account::DEFAULT => $this->limitedFor(120), 'team' => $this->limitedFor(120)], null, $ranking)->invoke(self::MODEL, 'Review.');
        $cooling[0] = true;

        $this->assertWait(2, false, $this->failureOf($answer));
    }

    // Its shorter limit never names the wait, because its ceiling holds the retry.
    public function testALimitedAccountAtACeilingDoesNotNameAShorterWait(): void
    {
        $team = $this->limitedFor(120);
        $ceiling = $this->leavingOut(new Account(Provider::OpenAiCompatible, Account::DEFAULT), $this->clock->now()->modify('+300 seconds'));
        $platform = $this->platform([Account::DEFAULT => $this->limitedFor(5), 'team' => $team], null, $this->onceCalled($team, $ceiling));

        $this->assertWait(120, false, $this->failureOf($platform));
    }

    // The ends decide, because the stored pin and the unsaved limit round to one same second.
    public function testAStoredPinThatEndsBeforeTheUnsavedLimitDoesNotTieWithIt(): void
    {
        $platform = $this->platform([Account::DEFAULT => $this->limitedFor(120)], null, $this->rankingFor(119.25));

        $answer = $platform->invoke(self::MODEL, 'Review.');
        $this->hold(Account::DEFAULT, 120);
        $this->clock->sleep(0.5);

        $this->assertWait(1, false, $this->failureOf($answer));
    }

    public function testAPinThatEndsRightAfterItWasReadDoesNotCoverALaterUnsavedLimit(): void
    {
        $platform = $this->platform([Account::DEFAULT => $this->limitedFor(2)], new ClockMovingAfterARead($this->pins, $this->clock, $this->pin(Account::DEFAULT), 1));

        $answer = $platform->invoke(self::MODEL, 'Review.');
        $this->hold(Account::DEFAULT, 1);
        $this->clock->sleep(0.5);

        $this->assertWait(1, false, $this->failureOf($answer));
    }

    // The account with the shorter pin is also at a ceiling, so nothing answers when its pin ends.
    public function testACoolingAccountCannotNameAWaitBeforeItsCeilingResets(): void
    {
        $this->hold(Account::DEFAULT, 5);
        $ceiling = $this->leavingOut(new Account(Provider::OpenAiCompatible, Account::DEFAULT), $this->clock->now()->modify('+300 seconds'));

        $this->assertWait(120, false, $this->failureOf($this->platform([Account::DEFAULT => $this->limitedFor(5), 'team' => $this->limitedFor(120)], null, $ceiling)));
    }

    public function testAnAccountTheCallNeverSentToNamesTheEndOfItsCeiling(): void
    {
        $ceiling = $this->leavingOut(new Account(Provider::OpenAiCompatible, 'team'), $this->clock->now()->modify('+30 seconds'));

        $this->assertWait(30, false, $this->failureOf($this->platform([Account::DEFAULT => $this->limitedFor(120), 'team' => $this->limitedFor(5)], null, $ceiling)));
    }

    // The account's store takes over; at a fraction of a second, because the limiter closes a window at a whole one, and at the longest cooldown.
    #[TestWith([120, 121])]
    #[TestWith([AccountCooldowns::LONGEST_SECONDS, AccountCooldowns::LONGEST_SECONDS])]
    #[TestWith([AccountCooldowns::LONGEST_SECONDS + 1, AccountCooldowns::LONGEST_SECONDS])]
    public function testALimitTheAccountStoreSavedInThePinsPlaceIsHeldInAStore(int $limit, int $wait): void
    {
        $clock = $this->startAt(sprintf('@%d.250000', new NativeClock()->now()->getTimestamp() + 3600));
        $this->accounts = new AccountCooldownWindows(new ReadingsInMemory($clock), new ArrayAdapter(), new LockFactory(new InMemoryStore()), $clock, new InMemoryLedger(), new NullLogger(), StoredSerializerFactory::create(), [Provider::OpenAiCompatible->value => [Account::DEFAULT]]);

        $this->assertWait($wait, true, $this->failureOf($this->platform([Account::DEFAULT => $this->limitedFor($limit)])));
    }

    // The rejected account's cooldown was not saved, so it names no wait.
    public function testACeilingBeyondTheLongestCooldownNamesNoLongerWait(): void
    {
        $team = $this->limitedFor(120);
        $ceiling = $this->leavingOut(new Account(Provider::OpenAiCompatible, 'team'), $this->clock->now()->modify('+3 days'));
        $platform = $this->platform([Account::DEFAULT => $this->failingWith(new AuthenticationException('rejected')), 'team' => $team], null, $this->onceCalled($team, $ceiling));

        $this->assertWait(AccountCooldowns::LONGEST_SECONDS, false, $this->failureOf($platform));
    }

    // Both holds end while the accounts are ranked, or the other one before, because the limited account then reads as free.
    #[TestWith([5, 0])]
    #[TestWith([5, 2])]
    #[TestWith([1, 2])]
    public function testHoldsThatEndDuringTheRankingDoNotHideAnUnsavedLimit(int $untried, int $readAfter): void
    {
        $this->hold('team', $untried);
        $answer = $this->platform([Account::DEFAULT => $this->limitedFor(120), 'team' => $this->limitedFor(1)], null, $this->rankingFor(6))->invoke(self::MODEL, 'Review.');
        $this->clock->sleep($readAfter);
        $this->hold(Account::DEFAULT, 5);

        $this->assertWait(114, false, $this->failureOf($answer));
    }

    public function testAKeyRejectedAsTheAnswerIsReadDoesNotHideAnUnsavedLimitWhoseAccountsHoldEnded(): void
    {
        $answer = $this->platform([Account::DEFAULT => $this->limitedFor(120), 'team' => new FailingWhenRead(new AuthenticationException('rejected'))], null, $this->rankingFor(6))->invoke(self::MODEL, 'Review.');
        $this->hold(Account::DEFAULT, 5);

        $this->assertWait(114, false, $this->failureOf($answer));
    }

    // Issue #4350: the next call would be sent to the limited account again at once.
    #[TestWith([new ServerException(503), true])]
    #[TestWith([new ServerException(503), false])]
    #[TestWith([new TransportException('unreachable'), true])]
    #[TestWith([new TransportException('unreachable'), false])]
    public function testALimitNoStoreSavedIsWaitedOutBesideAnotherFailure(Throwable $failure, bool $isLimitedLast): void
    {
        $accounts = [Account::DEFAULT => $this->failingWith($failure), 'team' => $this->limitedFor(120)];

        $this->assertWait(120, false, $this->failureOf($this->platform($isLimitedLast ? $accounts : array_reverse($accounts))));
    }

    public function testAHeldAccountShortensTheWaitForAnUnsavedLimitBesideAServerError(): void
    {
        $this->hold('last', 60);

        $this->assertWait(60, false, $this->failureOf($this->platform([Account::DEFAULT => $this->failingWith(new ServerException(503)), 'team' => $this->limitedFor(120), 'last' => $this->limitedFor(1)])));
    }

    public function testALimitAStoreSavedBesideAServerErrorKeepsTheFailoversError(): void
    {
        $this->pool->refuses = false;
        $limited = new RateLimitExceededException(120);

        self::assertSame($limited, $this->failureOf($this->platform([Account::DEFAULT => $this->failingWith(new ServerException(503)), 'team' => new FailingWhenRead($limited)])));
    }

    // Issue #2860, forced order: the unpinned call's 60 second limit cools its account only until the plan's reset two seconds on, and that hold and the one of the account it never sent to both end while the hold is saved, so that account takes a retry in a second; the rule's wait for a pinned limit does not apply.
    public function testAnUnpinnedCallWhoseHoldAndAnUntriedOneEndBeforeTheDecisionRetriesInASecond(): void
    {
        $clock = $this->clock;
        /** @var ArrayObject<string, DateTimeImmutable> $ends */
        $ends = new ArrayObject(['team' => $clock->now()->modify('+3 seconds')]);
        $hold = static function (Account $account) use ($clock, $ends): void {
            $ends[$account->name] = $clock->now()->modify('+2 seconds');
            $clock->sleep(4);
        };
        $freeAt = static fn (Account $account): ?DateTimeImmutable => isset($ends[$account->name]) && $ends[$account->name] > $clock->now() ? $ends[$account->name] : null;
        $accounts = $this->accounts = self::createStub(AccountCooldowns::class);
        $accounts->method('coolDown')->willReturnCallback($hold);
        $accounts->method('coolDownUntilPlanResets')->willReturnCallback($hold);
        $accounts->method('freeAt')->willReturnCallback($freeAt);
        $accounts->method('isCoolingDown')->willReturnCallback(static fn (Account $account): bool => $freeAt($account) instanceof DateTimeImmutable);
        $accounts->method('secondsUntilFree')->willReturnCallback(static fn (Account $account): int => AccountWaits::secondsLeft($freeAt($account) ?? $clock->now(), $clock->now()));
        $answer = $this->platform([Account::DEFAULT => $this->limitedFor(60), 'team' => MockPlatformFactory::createPlatform('answer')])->invoke('model', 'Review.');

        $this->assertWait(1, true, $this->failureOf($answer));
        self::assertSame([null, null], [$freeAt(new Account(Provider::OpenAiCompatible, Account::DEFAULT)), $freeAt(new Account(Provider::OpenAiCompatible, 'team'))]);
    }

    #[TestWith([1, 0, 119])]
    #[TestWith([2, 0, 119])]
    #[TestWith([2, 300, 1])]
    public function testAnExpiredHoldOfAnUntriedAccountDoesNotHideAnUnsavedLimit(int $limitedHeld, int $ceiling, int $wait): void
    {
        $limited = $this->limitedFor(120);
        $ranking = $this->onceCalled($limited, $this->leavingOut(new Account(Provider::OpenAiCompatible, Account::DEFAULT), $this->clock->now()->modify(sprintf('+%d seconds', $ceiling))));
        $this->hold('team', 3);
        $pins = new ClockMovingAfterARead($this->pins, $this->clock, $this->pin('team'), 1);
        $answer = $this->platform([Account::DEFAULT => $limited, 'team' => $this->limitedFor(1)], $pins, $ranking)->invoke(self::MODEL, 'Review.');
        $this->clock->sleep(1.5);
        $this->hold(Account::DEFAULT, $limitedHeld);

        $this->assertWait($wait, false, $this->failureOf($answer));
    }

    #[TestWith([30, 0, 30])]
    #[TestWith([null, 0, 120])]
    #[TestWith([1, 2, 1])]
    public function testAShorterStoredHoldDoesNotCoverAnUnsavedLimit(?int $teamHeld, int $readAfter, int $wait): void
    {
        if (null !== $teamHeld) {
            $this->hold('team', $teamHeld);
        }

        $answer = $this->platform([Account::DEFAULT => $this->limitedFor(120), 'team' => new FailingWhenRead(new AuthenticationException('rejected'))])->invoke(self::MODEL, 'Review.');
        $this->clock->sleep($readAfter);
        $this->hold(Account::DEFAULT, 60);

        $this->assertWait($wait, false, $this->failureOf($answer));
    }

    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    public function testALimitBesideARejectedKeyIsInAStoreOnlyWhenOneSavedIt(bool $isSaved, bool $areHeld): void
    {
        $this->pool->refuses = !$isSaved;

        $answer = $this->platform([Account::DEFAULT => $this->failingWith(new AuthenticationException('rejected')), 'team' => $this->limitedFor(120)])->invoke(self::MODEL, 'Review.');
        if ($areHeld) {
            $this->hold(Account::DEFAULT, 60);
            $this->hold('team', 20);
        }

        $this->assertWait(120, $isSaved, $this->failureOf($answer));
    }

    public function testADecisionReadsEachHoldOnceAndRanksEveryAccountOnce(): void
    {
        $clock = $this->clock;
        $accounts = $this->accounts = self::createMock(AccountCooldowns::class);
        $accounts->expects(self::exactly(2))->method('freeAt')->willReturnCallback(static fn (Account $account): ?DateTimeImmutable => 'team' === $account->name ? $clock->now()->modify('+20 seconds') : null);
        $accounts->expects(self::never())->method('secondsUntilFree');
        $pins = self::createMock(PinnedProviderCooldowns::class);
        $pins->expects(self::exactly(2))->method('freeAt')->willReturn($clock->now()->modify('+10 seconds'));
        $pins->expects(self::never())->method('secondsUntilFree');
        $asked = [];
        $ranking = $this->ranking(static function (array $ranked) use (&$asked): RankedAccounts {
            $asked[] = count($ranked);
            /** @var list<Account> $inOrder */
            $inOrder = $ranked;

            return new RankedAccounts($inOrder, []);
        });
        $platform = $this->platform([Account::DEFAULT => $this->limitedFor(120), 'team' => $this->limitedFor(120)], $pins, $ranking);

        self::assertSame([10, [2]], [$platform->secondsUntilStart(self::MODEL), $asked]);
    }

    public function testAHoldThatEndsWhileTheAccountsAreRankedRefusesTheStartForASecond(): void
    {
        $this->hold(Account::DEFAULT, 5);
        $platform = $this->platform([Account::DEFAULT => $this->limitedFor(120)], new ClockMovingAfterARead($this->pins, $this->clock, $this->pin(Account::DEFAULT), 10));

        self::assertSame(1, $platform->secondsUntilStart(self::MODEL));
    }

    // The key is rejected right after the refusal judged it, because only the refusal that is thrown may decide whether a pick is recorded.
    public function testARefusedCallRecordsItsPickByTheRejectionsItWasRefusedBy(): void
    {
        $clock = $this->clock;
        $reads = 0;
        $accounts = $this->accounts = self::createStub(AccountCooldowns::class);
        $accounts->method('freeAt')->willReturn($clock->now()->modify('+60 seconds'));
        $accounts->method('secondsUntilFree')->willReturn(60);
        $accounts->method('isRejected')->willReturnCallback(static function () use (&$reads): bool {
            return 2 <= ++$reads;
        });
        $ranking = new RecordingRanking();
        $platform = $this->platform([Account::DEFAULT => $this->limitedFor(120)], new NoPinnedProviderCooldowns(), $ranking);

        $this->assertWait(60, true, $this->failureOf($platform, 'model'));
        self::assertCount(1, $ranking->recorded->leftOut ?? []);
    }

    protected function setUp(): void
    {
        $this->startAt('2026-11-19T12:00:00+00:00');
        $this->accounts = new NoCooldowns();
    }

    private function limitedFor(int $seconds): FailingWhenRead
    {
        return new FailingWhenRead(new RateLimitExceededException($seconds));
    }

    private function pin(string $account): PinnedProvider
    {
        return new PinnedProvider(new Account(Provider::OpenAiCompatible, $account), 'router');
    }

    /**
     * @param non-empty-array<string, PlatformInterface> $platforms
     */
    private function platform(array $platforms, ?PinnedProviderCooldowns $pins = null, AccountRanking $ranking = new OwnersOrderRanking()): AccountFailoverPlatform
    {
        return new AccountFailoverPlatform(Provider::OpenAiCompatible, $platforms, $this->accounts, $this->ticking ?? $this->clock, new NullLogger(), $pins ?? $this->pins, $ranking, new PicksInMemory());
    }

    /**
     * @param non-empty-string $model
     */
    private function failureOf(AccountFailoverPlatform|DeferredResult $call, string $model = self::MODEL): Throwable
    {
        try {
            $_ = ($call instanceof DeferredResult ? $call : $call->invoke($model, 'Review.'))->asText();
        } catch (Throwable $failure) {
            return $failure;
        }

        self::fail('The call was expected to fail.');
    }

    private function assertWait(int $seconds, bool $isInAStore, Throwable $out): void
    {
        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([$seconds, $isInAStore], [$out->secondsUntilAnAccountIsFree, $out->isInAStore]);
    }

    private function startAt(string $start): MockClock
    {
        $this->clock = new MockClock($start);
        $this->pool = new RefusingPool();
        $this->pins = new PinnedProviderCooldownWindows($this->pool, $this->clock, new LockFactory(new InMemoryStore()));

        return $this->clock;
    }

    private function ranking(Closure $rank): AccountRanking
    {
        $ranking = self::createStub(AccountRanking::class);
        $ranking->method('rank')->willReturnCallback($rank);

        return $ranking;
    }

    private function leavingOut(Account $left, DateTimeImmutable $until): AccountRanking
    {
        return $this->ranking(static function (array $accounts) use ($left, $until): RankedAccounts {
            /** @var list<Account> $accounts */
            $free = array_values(array_filter($accounts, static fn (Account $account): bool => $account->name !== $left->name));

            return new RankedAccounts($free, count($free) === count($accounts) ? [] : [new LeftOutAccount($left, LeftOutCause::AtWeeklyCeiling, $until)]);
        });
    }

    private function onceCalled(FailingWhenRead $called, AccountRanking $then): AccountRanking
    {
        return $this->ranking(static function (array $accounts) use ($called, $then): RankedAccounts {
            /** @var list<Account> $inOrder */
            $inOrder = $accounts;

            return 0 === $called->calls ? new RankedAccounts($inOrder, []) : $then->rank($inOrder);
        });
    }

    // Takes its time from the second ranking on, because only that one is made as the call ends.
    private function rankingFor(float $seconds): AccountRanking
    {
        $clock = $this->clock;
        $ranks = 0;

        return $this->ranking(static function (array $accounts) use ($clock, $seconds, &$ranks): RankedAccounts {
            $clock->sleep(1 < ++$ranks ? $seconds : 0);
            /** @var list<Account> $inOrder */
            $inOrder = $accounts;

            return new RankedAccounts($inOrder, []);
        });
    }

    // Saved as another worker's pin, because the store refuses only this call's own.
    private function hold(string $account, int $seconds): void
    {
        $this->pool->refuses = false;
        $this->pins->coolDown($this->pin($account), $seconds);
        $this->pool->refuses = true;
    }

    private function failingWith(Throwable $failure): PlatformInterface
    {
        return MockPlatformFactory::createPlatform(static fn (): never => throw $failure);
    }
}
