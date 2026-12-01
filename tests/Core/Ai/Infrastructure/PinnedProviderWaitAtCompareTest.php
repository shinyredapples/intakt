<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use ArrayObject;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\PinnedProvider;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\AccountWaits;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\PinnedProviderCooldownWindows;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Core\Ai\Infrastructure\TypedRejectionConverter;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\LeftOutCause;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Intakt\Tests\Core\Budget\PicksInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Throwable;

// A wait is judged at the moment the call ends, never by a read made earlier in the same call: a hold or a ceiling that ended in between must neither shorten nor hide the wait an unsaved pinned limit still owes.
#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(AccountPlatform::class)]
#[CoversClass(ModelWaits::class)]
#[UsesClass(AccountWaits::class)]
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
    public function testAnUntriedAccountsHoldThatEndsDuringTheScanDoesNotShortenTheUnsavedPinnedLimit(): void
    {
        $clock = new MockClock('2026-11-19T12:00:00+00:00');
        $provider = Provider::OpenAiCompatible;
        $team = new Account($provider, 'team');
        $until = $clock->now()->getTimestamp() + 30;
        $accounts = self::createStub(AccountCooldowns::class);
        $accounts->method('secondsUntilFree')->willReturnCallback(
            static fn (Account $account): int => 'team' === $account->name ? max(0, $until - $clock->now()->getTimestamp()) : 0,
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
        $accounts->method('secondsUntilFree')->willReturnCallback(static fn (): int => true === $cooling[0] ? 110 : 0);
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
        $accounts->method('secondsUntilFree')->willReturnCallback(static fn (Account $account): int => match (true) {
            'team' === $account->name => 1,
            true === $cooling[0] => 118,
            default => 0,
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

    private function failureOf(callable $call): Throwable
    {
        try {
            $call();
        } catch (Throwable $failure) {
            return $failure;
        }

        self::fail('The call was expected to fail.');
    }
}
