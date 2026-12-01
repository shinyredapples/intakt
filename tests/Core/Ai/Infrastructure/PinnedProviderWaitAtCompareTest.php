<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use ArrayObject;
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
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Throwable;

// A wait is judged at the moment the call ends, never by a read made earlier in the same call: a hold or a ceiling that ended in between must neither shorten nor hide the wait an unsaved pinned limit still owes.
#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(AccountPlatform::class)]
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
    private MockClock $clock;

    public function testAnUntriedAccountsHoldThatEndsDuringTheScanDoesNotShortenTheUnsavedPinnedLimit(): void
    {
        $clock = new MockClock('2026-11-19T12:00:00+00:00');
        $provider = Provider::OpenAiCompatible;
        $team = new Account($provider, 'team');
        $until = $clock->now()->modify('+30 seconds');
        $accounts = self::createStub(AccountCooldowns::class);
        $accounts->method('secondsUntilFree')->willReturnCallback(
            static fn (Account $account): int => 'team' === $account->name ? max(0, $until->getTimestamp() - $clock->now()->getTimestamp()) : 0,
        );
        $accounts->method('freeAt')->willReturnCallback(
            static fn (Account $account): ?DateTimeImmutable => 'team' === $account->name && $clock->now() < $until ? $until : null,
        );
        $pins = new ClockMovingAfterARead(
            new PinnedProviderCooldownWindows(new RefusingPool(), $clock, new LockFactory(new InMemoryStore())),
            $clock,
            new PinnedProvider($team, 'router'),
            20,
        );
        $limited = new FailingWhenRead(new RateLimitExceededException(120));
        $platform = new AccountFailoverPlatform(
            $provider,
            [Account::DEFAULT => $limited, 'team' => $limited],
            $accounts,
            $clock,
            new NullLogger(),
            $pins,
            new OwnersOrderRanking(),
            new PicksInMemory(),
        );

        $answer = $platform->invoke('owner/model:router', 'Review.');

        $out = $this->failureOf(static fn (): string => $answer->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([100, false], [$out->secondsUntilAnAccountIsFree, $out->isInAStore]);
    }

    #[TestWith(['2026-11-19T12:00:00+00:00', 119.5, false])]
    #[TestWith(['2026-11-19T12:00:00.900000+00:00', 119.2, false])]
    #[TestWith(['2026-11-19T12:00:00+00:00', 121, true])]
    public function testTheLastSecondOfAnUnsavedPinnedLimitAndNoLaterOneOutlastsACeilingThatHasEnded(string $start, float $rankedFor, bool $isInAStore): void
    {
        $clock = new MockClock($start);
        // Free while the call is sent and cooling down once it ends, because only then does the ranking leave it out, for a ceiling that ends while it ranks.
        /** @var ArrayObject<int, bool> $cooling */
        $cooling = new ArrayObject([false]);
        $accounts = self::createStub(AccountCooldowns::class);
        $accounts->method('freeAt')->willReturnCallback(static fn (): ?DateTimeImmutable => true === $cooling[0] ? $clock->now()->modify('+110 seconds') : null);
        $ranking = self::createStub(AccountRanking::class);
        $ranking->method('rank')->willReturnCallback(static function (array $ranked) use ($clock, $cooling, $rankedFor): RankedAccounts {
            /** @var list<Account> $ranked */
            if (true !== $cooling[0] || [] === $ranked) {
                return new RankedAccounts($ranked, []);
            }

            $ceiling = new LeftOutAccount($ranked[0], LeftOutCause::AtWeeklyCeiling, $clock->now()->modify('+119100 milliseconds'));
            $clock->sleep($rankedFor);

            return new RankedAccounts([], [$ceiling]);
        });
        $pins = new PinnedProviderCooldownWindows(new RefusingPool(), $clock, new LockFactory(new InMemoryStore()));
        $platform = new AccountFailoverPlatform(
            Provider::OpenAiCompatible,
            [Account::DEFAULT => new FailingWhenRead(new RateLimitExceededException(120))],
            $accounts,
            $clock,
            new NullLogger(),
            $pins,
            $ranking,
            new PicksInMemory(),
        );

        $answer = $platform->invoke('owner/model:router', 'Review.');
        $cooling[0] = true;

        $out = $this->failureOf(static fn (): string => $answer->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([1, $isInAStore], [$out->secondsUntilAnAccountIsFree, $out->isInAStore]);
    }

    public function testACeilingOfAnotherAccountIsReadAtTheMomentTheStoredWaitsAreCompared(): void
    {
        $time = new MockClock('2026-11-19T12:00:00+00:00');
        $clock = new TickingClock($time);
        $start = $time->now();
        /** @var ArrayObject<int, bool> $cooling */
        $cooling = new ArrayObject([false]);
        $accounts = self::createStub(AccountCooldowns::class);
        $accounts->method('freeAt')->willReturnCallback(static fn (Account $account): ?DateTimeImmutable => match (true) {
            'team' === $account->name => $time->now()->modify('+1 second'),
            true === $cooling[0] => $time->now()->modify('+118 seconds'),
            default => null,
        });
        $ranking = self::createStub(AccountRanking::class);
        $ranking->method('rank')->willReturnCallback(static function (array $ranked) use ($clock, $cooling, $start): RankedAccounts {
            /** @var list<Account> $ranked */
            if (true !== $cooling[0] || [] === $ranked) {
                return new RankedAccounts($ranked, []);
            }

            $clock->sleep(117);
            $clock->ticks = true;

            return new RankedAccounts([], [new LeftOutAccount(new Account(Provider::OpenAiCompatible, 'team'), LeftOutCause::AtWeeklyCeiling, $start->modify('+119 seconds'))]);
        });
        $limited = new FailingWhenRead(new RateLimitExceededException(120));
        $platform = new AccountFailoverPlatform(
            Provider::OpenAiCompatible,
            [Account::DEFAULT => $limited, 'team' => $limited],
            $accounts,
            $clock,
            new NullLogger(),
            new PinnedProviderCooldownWindows(new RefusingPool(), $clock, new LockFactory(new InMemoryStore())),
            $ranking,
            new PicksInMemory(),
        );

        $answer = $platform->invoke('owner/model:router', 'Review.');
        $cooling[0] = true;

        $out = $this->failureOf(static fn (): string => $answer->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([2, false], [$out->secondsUntilAnAccountIsFree, $out->isInAStore]);
    }

    // An account at a ceiling cannot take the retry before the ceiling resets, so its shorter limit never names the wait while the only startable account is still inside its unsaved limit.
    public function testALimitedAccountAtACeilingDoesNotNameAShorterWait(): void
    {
        $clock = new MockClock('2026-11-19T12:00:00+00:00');
        $team = new FailingWhenRead(new RateLimitExceededException(120));
        $ranking = self::createStub(AccountRanking::class);
        $ranking->method('rank')->willReturnCallback(static function (array $accounts) use ($clock, $team): RankedAccounts {
            /** @var list<Account> $accounts */
            if (0 === $team->calls || [] === $accounts) {
                return new RankedAccounts($accounts, []);
            }

            return new RankedAccounts(
                [new Account(Provider::OpenAiCompatible, 'team')],
                [new LeftOutAccount(new Account(Provider::OpenAiCompatible, Account::DEFAULT), LeftOutCause::AtWeeklyCeiling, $clock->now()->modify('+300 seconds'))],
            );
        });
        $platform = new AccountFailoverPlatform(
            Provider::OpenAiCompatible,
            [Account::DEFAULT => new FailingWhenRead(new RateLimitExceededException(5)), 'team' => $team],
            new NoCooldowns(),
            $clock,
            new NullLogger(),
            new PinnedProviderCooldownWindows(new RefusingPool(), $clock, new LockFactory(new InMemoryStore())),
            $ranking,
            new PicksInMemory(),
        );

        $out = $this->failureOf(static fn (): string => $platform->invoke('owner/model:router', 'Review.')->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([120, false], [$out->secondsUntilAnAccountIsFree, $out->isInAStore]);
    }

    // A stored pin that ends half a second before the unsaved limit ties with it at one whole second; the ends decide, so the wait is still held in no store.
    public function testAStoredPinThatEndsBeforeTheUnsavedLimitDoesNotTieWithIt(): void
    {
        $clock = new MockClock('2026-11-19T12:00:00+00:00');
        $pin = new PinnedProvider(new Account(Provider::OpenAiCompatible, Account::DEFAULT), 'router');
        /** @var ArrayObject<int, bool> $ending */
        $ending = new ArrayObject([false]);
        $ranking = self::createStub(AccountRanking::class);
        $ranking->method('rank')->willReturnCallback(static function (array $ranked) use ($clock, $ending): RankedAccounts {
            /** @var list<Account> $ranked */
            if (true === $ending[0] && [] !== $ranked) {
                $clock->sleep(119.25);
            }

            return new RankedAccounts($ranked, []);
        });
        $pool = new RefusingPool();
        $pool->refuses = false;
        $pins = new PinnedProviderCooldownWindows($pool, $clock, new LockFactory(new InMemoryStore()));
        $platform = new AccountFailoverPlatform(
            Provider::OpenAiCompatible,
            [Account::DEFAULT => new FailingWhenRead(new RateLimitExceededException(120))],
            new NoCooldowns(),
            $clock,
            new NullLogger(),
            $pins,
            $ranking,
            new PicksInMemory(),
        );

        $answer = $platform->invoke('owner/model:router', 'Review.');
        $pins->coolDown($pin, 120);
        $pool->refuses = true;
        $clock->sleep(0.5);
        $ending[0] = true;

        $out = $this->failureOf(static fn (): string => $answer->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([1, false], [$out->secondsUntilAnAccountIsFree, $out->isInAStore]);
    }

    // A pin that ends right after it was read adds no wait and holds nothing, so it never covers the later limit that no store saved.
    public function testAPinThatEndsRightAfterItWasReadDoesNotCoverALaterUnsavedLimit(): void
    {
        $clock = $this->clock;
        $pin = new PinnedProvider(new Account(Provider::OpenAiCompatible, Account::DEFAULT), 'router');
        $pool = new RefusingPool();
        $pool->refuses = false;
        $store = new PinnedProviderCooldownWindows($pool, $clock, new LockFactory(new InMemoryStore()));
        $platform = $this->platform([Account::DEFAULT => $this->limitedFor(2)], new ClockMovingAfterARead($store, $clock, $pin, 1), new OwnersOrderRanking());

        $answer = $platform->invoke('owner/model:router', 'Review.');
        $store->coolDown($pin, 1);
        $pool->refuses = true;
        $clock->sleep(0.5);

        $this->assertWait(1, false, $this->failureOf(static fn (): string => $answer->asText()));
    }

    // The account with the shorter pin is also at a ceiling, so nothing answers when its pin ends; the ranking is asked about a cooling account too.
    public function testACoolingAccountCannotNameAWaitBeforeItsCeilingResets(): void
    {
        $clock = $this->clock;
        $default = new Account(Provider::OpenAiCompatible, Account::DEFAULT);
        $pool = new RefusingPool();
        $pool->refuses = false;
        $pins = new PinnedProviderCooldownWindows($pool, $clock, new LockFactory(new InMemoryStore()));
        $pins->coolDown(new PinnedProvider($default, 'router'), 5);
        $pool->refuses = true;
        $platform = $this->platform([Account::DEFAULT => $this->limitedFor(5), 'team' => $this->limitedFor(120)], $pins, $this->leavingOut($default, $clock->now()->modify('+300 seconds')));

        $this->assertWait(120, false, $this->failureOf(static fn (): string => $platform->invoke('owner/model:router', 'Review.')->asText()));
    }

    // Its ceiling ends before the limit of the account that was sent to, so the call waits for it, as when no account is free.
    public function testAnAccountTheCallNeverSentToNamesTheEndOfItsCeiling(): void
    {
        $clock = $this->clock;
        $platform = $this->platform(
            [Account::DEFAULT => $this->limitedFor(120), 'team' => $this->limitedFor(5)],
            new PinnedProviderCooldownWindows(new RefusingPool(), $clock, new LockFactory(new InMemoryStore())),
            $this->leavingOut(new Account(Provider::OpenAiCompatible, 'team'), $clock->now()->modify('+30 seconds')),
        );

        $this->assertWait(30, false, $this->failureOf(static fn (): string => $platform->invoke('owner/model:router', 'Review.')->asText()));
    }

    // The account's own store takes over from the pin store that refuses the save, so a tier with substitutes moves on; at a fraction of a second, because the limiter closes a window at a whole one, and at the longest cooldown, which caps the limit and the window alike.
    #[TestWith([120, 121])]
    #[TestWith([AccountCooldowns::LONGEST_SECONDS, AccountCooldowns::LONGEST_SECONDS])]
    #[TestWith([AccountCooldowns::LONGEST_SECONDS + 1, AccountCooldowns::LONGEST_SECONDS])]
    public function testALimitTheAccountStoreSavedInThePinsPlaceIsHeldInAStore(int $limit, int $wait): void
    {
        $clock = new MockClock(sprintf('@%d.250000', new NativeClock()->now()->getTimestamp() + 3600));
        $accounts = new AccountCooldownWindows(new ReadingsInMemory($clock), new ArrayAdapter(), new LockFactory(new InMemoryStore()), $clock, new InMemoryLedger(), new NullLogger(), StoredSerializerFactory::create(), [Provider::OpenAiCompatible->value => [Account::DEFAULT]]);
        $pins = new PinnedProviderCooldownWindows(new RefusingPool(), $clock, new LockFactory(new InMemoryStore()));
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $this->limitedFor($limit)], $accounts, $clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());

        $this->assertWait($wait, true, $this->failureOf(static fn (): string => $platform->invoke('owner/model:router', 'Review.')->asText()));
    }

    // The rejected account's cooldown was not saved, so it is startable but names no wait, and the ceiling of the limited one resets in three days.
    public function testACeilingBeyondTheLongestCooldownNamesNoLongerWait(): void
    {
        $team = $this->limitedFor(120);
        $ceiling = $this->leavingOut(new Account(Provider::OpenAiCompatible, 'team'), $this->clock->now()->modify('+3 days'));
        $ranking = self::createStub(AccountRanking::class);
        $ranking->method('rank')->willReturnCallback(static function (array $accounts) use ($team, $ceiling): RankedAccounts {
            /** @var list<Account> $inOrder */
            $inOrder = $accounts;

            return 0 === $team->calls ? new RankedAccounts($inOrder, []) : $ceiling->rank($inOrder);
        });
        $rejected = MockPlatformFactory::createPlatform(static fn (): never => throw new AuthenticationException('rejected'));
        $pins = new PinnedProviderCooldownWindows(new RefusingPool(), $this->clock, new LockFactory(new InMemoryStore()));
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $rejected, 'team' => $team], new NoCooldowns(), $this->clock, new NullLogger(), $pins, $ranking, new PicksInMemory());

        $this->assertWait(AccountCooldowns::LONGEST_SECONDS, false, $this->failureOf(static fn (): string => $platform->invoke('owner/model:router', 'Review.')->asText()));
    }

    public function testADecisionReadsEachHoldOnceAndRanksEveryAccountOnce(): void
    {
        $clock = $this->clock;
        $accounts = self::createMock(AccountCooldowns::class);
        $accounts->expects(self::exactly(2))->method('freeAt')->willReturnCallback(static fn (Account $account): ?DateTimeImmutable => 'team' === $account->name ? $clock->now()->modify('+20 seconds') : null);
        $accounts->expects(self::never())->method('secondsUntilFree');
        $pins = self::createMock(PinnedProviderCooldowns::class);
        $pins->expects(self::exactly(2))->method('freeAt')->willReturn($clock->now()->modify('+10 seconds'));
        $pins->expects(self::never())->method('secondsUntilFree');
        $asked = [];
        $ranking = self::createStub(AccountRanking::class);
        $ranking->method('rank')->willReturnCallback(static function (array $ranked) use (&$asked): RankedAccounts {
            $asked[] = count($ranked);
            /** @var list<Account> $inOrder */
            $inOrder = $ranked;

            return new RankedAccounts($inOrder, []);
        });
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $this->limitedFor(120), 'team' => $this->limitedFor(120)], $accounts, $clock, new NullLogger(), $pins, $ranking, new PicksInMemory());

        self::assertSame([10, [2]], [$platform->secondsUntilStart('owner/model:router'), $asked]);
    }

    // Read as held, so the start is refused, and over once the wait is named: a second, never 0.
    public function testAHoldThatEndsWhileTheAccountsAreRankedRefusesTheStartForASecond(): void
    {
        $clock = $this->clock;
        $pin = new PinnedProvider(new Account(Provider::OpenAiCompatible, Account::DEFAULT), 'router');
        $store = new PinnedProviderCooldownWindows(new ArrayAdapter(), $clock, new LockFactory(new InMemoryStore()));
        $store->coolDown($pin, 5);
        $platform = $this->platform([Account::DEFAULT => $this->limitedFor(120)], new ClockMovingAfterARead($store, $clock, $pin, 10), new OwnersOrderRanking());

        self::assertSame(1, $platform->secondsUntilStart('owner/model:router'));
    }

    // The key is rejected right after the refusal judged it, because only the refusal that is thrown may decide whether a pick is recorded.
    public function testARefusedCallRecordsItsPickByTheRejectionsItWasRefusedBy(): void
    {
        $clock = $this->clock;
        $reads = 0;
        $accounts = self::createStub(AccountCooldowns::class);
        $accounts->method('freeAt')->willReturn($clock->now()->modify('+60 seconds'));
        $accounts->method('secondsUntilFree')->willReturn(60);
        $accounts->method('isRejected')->willReturnCallback(static function () use (&$reads): bool {
            return 2 <= ++$reads;
        });
        $ranking = new RecordingRanking();
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $this->limitedFor(120)], $accounts, $clock, new NullLogger(), new NoPinnedProviderCooldowns(), $ranking, new PicksInMemory());

        $this->assertWait(60, true, $this->failureOf(static fn (): string => $platform->invoke('model', 'Review.')->asText()));
        self::assertCount(1, $ranking->recorded->leftOut ?? []);
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-19T12:00:00+00:00');
    }

    private function failureOf(callable $call): Throwable
    {
        try {
            $call();
        } catch (Throwable $failure) {
            return $failure;
        }

        self::fail('The call was expected to fail.');
    }

    private function limitedFor(int $seconds): FailingWhenRead
    {
        return new FailingWhenRead(new RateLimitExceededException($seconds));
    }

    /**
     * @param non-empty-array<string, FailingWhenRead> $platforms
     */
    private function platform(array $platforms, PinnedProviderCooldowns $pins, AccountRanking $ranking): AccountFailoverPlatform
    {
        return new AccountFailoverPlatform(Provider::OpenAiCompatible, $platforms, new NoCooldowns(), $this->clock, new NullLogger(), $pins, $ranking, new PicksInMemory());
    }

    private function assertWait(int $seconds, bool $isInAStore, Throwable $out): void
    {
        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([$seconds, $isInAStore], [$out->secondsUntilAnAccountIsFree, $out->isInAStore]);
    }

    private function leavingOut(Account $left, DateTimeImmutable $until): AccountRanking
    {
        $ranking = self::createStub(AccountRanking::class);
        $ranking->method('rank')->willReturnCallback(static function (array $accounts) use ($left, $until): RankedAccounts {
            /** @var list<Account> $accounts */
            $free = array_values(array_filter($accounts, static fn (Account $account): bool => $account->name !== $left->name));

            return new RankedAccounts($free, count($free) === count($accounts) ? [] : [new LeftOutAccount($left, LeftOutCause::AtWeeklyCeiling, $until)]);
        });

        return $ranking;
    }
}
