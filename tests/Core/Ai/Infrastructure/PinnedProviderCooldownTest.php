<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Closure;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\PinnedProvider;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\RouterPolicy;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\PinnedProviderCooldownWindows;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Core\Ai\Infrastructure\TypedRejectionConverter;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\StoredSerializerFactory;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Throwable;

// The accounts never cool down here unless a test says so, so the pinned windows on the mocked clock alone decide.
#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(AccountPlatform::class)]
#[CoversClass(ModelWaits::class)]
#[UsesClass(PinnedProviderCooldownWindows::class)]
#[UsesClass(PinnedProvider::class)]
#[UsesClass(RouterPolicy::class)]
#[UsesClass(AccountCooldownWindows::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
#[UsesClass(SendFailures::class)]
#[UsesClass(TypedRejectionConverter::class)]
#[UsesClass(Account::class)]
#[UsesClass(Provider::class)]
final class PinnedProviderCooldownTest extends TestCase
{
    private const string PINNED = 'moonshotai/Kimi-K3.1-Pro:deepinfra';

    private const string FALLBACK = 'moonshotai/Kimi-K3.1-Pro:together';

    private const string UNPINNED = 'moonshotai/Kimi-K3.1-Pro';

    private MockClock $clock;

    private PinnedProviderCooldownWindows $pins;

    public function testA429FromAPinnedProviderCoolsItsPinForTheRetryAfterAndTheCallGoesToTheNextAccount(): void
    {
        $answer = $this->accounts($this->answering(static fn (): never => throw new RateLimitExceededException(120)), $this->answering('second'))->invoke(self::PINNED, 'Review.');

        self::assertSame('second', $answer->asText());
        self::assertSame(120, $this->pins->secondsUntilFree($this->deepinfra(Account::DEFAULT)));
        self::assertSame(0, $this->pins->secondsUntilFree($this->deepinfra('team')));
    }

    // Issue #2861: the account is not cooled, so another router provider on it is called at once.
    public function testAPinned429EndsTheCallAfterOneRequestAndLeavesTheAccountFreeForAnotherRouterProvider(): void
    {
        $requests = [];
        $router = $this->answering(static function (string|Model $model) use (&$requests): string {
            $name = $model instanceof Model ? $model->getName() : $model;
            $requests[] = $name;

            return self::PINNED === $name ? throw new RateLimitExceededException(60) : 'fallback';
        });
        $accounts = new AccountWindowsOnAClock($this->clock, [Provider::OpenAiCompatible->value => [Account::DEFAULT]]);
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $router], $accounts, $this->clock, new NullLogger(), $this->pins, new OwnersOrderRanking(), new PicksInMemory());

        $limited = $this->failureOf(static fn (): object => $platform->invoke(self::PINNED, 'Review.'));
        $whileCooling = $this->failureOf(static fn (): object => $platform->invoke(self::PINNED, 'Review.'));
        $fallback = $platform->invoke(self::FALLBACK, 'Review.')->asText();

        self::assertInstanceOf(EveryAccountCoolingDown::class, $limited);
        self::assertInstanceOf(EveryAccountCoolingDown::class, $whileCooling);
        self::assertSame([60, 0, 'fallback'], [$limited->secondsUntilAnAccountIsFree, $accounts->secondsUntilFree(new Account(Provider::OpenAiCompatible, Account::DEFAULT)), $fallback]);
        self::assertSame([self::PINNED, self::FALLBACK], $requests);
    }

    // Issue #2861: the router may send a policy's call to any of its providers, so its 429 cools the account, and neither an unpinned alias nor a pinned fallback on it goes back to the provider that refused.
    public function testA429OfARoutingPolicyCoolsTheAccountLikeAnUnpinnedModel(): void
    {
        $requests = [];
        $router = $this->answering(static function (string|Model $model) use (&$requests): never {
            $requests[] = $model instanceof Model ? $model->getName() : $model;

            throw new RateLimitExceededException(60);
        });
        $accounts = new AccountWindowsOnAClock($this->clock, [Provider::OpenAiCompatible->value => [Account::DEFAULT]]);
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $router], $accounts, $this->clock, new NullLogger(), $this->pins, new OwnersOrderRanking(), new PicksInMemory());

        $waits = [];
        foreach ([self::UNPINNED.':Fastest', self::UNPINNED, self::FALLBACK] as $model) {
            $out = $this->failureOf(static fn (): object => $platform->invoke($model, 'Review.'));
            self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
            $waits[] = $out->secondsUntilAnAccountIsFree;
        }

        self::assertSame([[60, 60, 60], [self::UNPINNED.':Fastest']], [$waits, $requests]);
        self::assertSame(0, $this->pins->secondsUntilFree(new PinnedProvider(new Account(Provider::OpenAiCompatible, Account::DEFAULT), 'Fastest')));
    }

    public function testA429WithoutARetryAfterCoolsThePinForTheDefaultMinute(): void
    {
        $this->accounts($this->answering(static fn (): never => throw new RateLimitExceededException()), $this->answering('second'))->invoke(self::PINNED, 'Review.')->asText();

        self::assertSame(60, $this->pins->secondsUntilFree($this->deepinfra(Account::DEFAULT)));
    }

    public function testA429WithAResetOfZeroCoolsThePinForASecondAndTheNextCallSendsNothing(): void
    {
        $requests = 0;
        $router = $this->answering(static function () use (&$requests): never {
            ++$requests;

            throw new RateLimitExceededException(0);
        });
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $router], new NoCooldowns(), $this->clock, new NullLogger(), $this->pins, new OwnersOrderRanking(), new PicksInMemory());

        $limited = $this->failureOf(static fn (): object => $platform->invoke(self::PINNED, 'Review.'));
        $whileCooling = $this->failureOf(static fn (): object => $platform->invoke(self::PINNED, 'Review.'));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $limited);
        self::assertInstanceOf(EveryAccountCoolingDown::class, $whileCooling);
        self::assertSame([1, 1], [$limited->secondsUntilAnAccountIsFree, $requests]);
    }

    public function testA429ReadFromTheAnswerCoolsThePinToo(): void
    {
        $answer = $this->accounts(new FailingWhenRead(new RateLimitExceededException(90)), $this->answering('second'))->invoke(self::PINNED, 'Review.');

        self::assertSame('second', $answer->asText());
        self::assertSame(90, $this->pins->secondsUntilFree($this->deepinfra(Account::DEFAULT)));
    }

    public function testAnAccountWhosePinCoolsIsSkippedWithoutARequestAndUsedAgainOnceThePinHasEnded(): void
    {
        $this->pins->coolDown($this->deepinfra(Account::DEFAULT), 300);
        $requests = 0;
        $default = $this->answering(static function () use (&$requests): string {
            ++$requests;

            return 'first';
        });
        $platform = $this->accounts($default, $this->answering('second'));

        $during = $platform->invoke(self::PINNED, 'Review.')->asText();
        $requestsDuring = $requests;
        $this->clock->sleep(300);
        $after = $platform->invoke(self::PINNED, 'Review.')->asText();

        self::assertSame(['second', 0, 'first', 1], [$during, $requestsDuring, $after, $requests]);
    }

    // Forced order: another worker cools the team account's pin while the default account is tried, after the read that found both free. The team account is read again before it sends, so it gets no request and the call waits for the pin.
    public function testAFallbackAccountWhosePinCoolsDuringTheCallGetsNoRequest(): void
    {
        $requests = 0;
        $default = $this->answering(function (): never {
            $this->pins->coolDown($this->deepinfra('team'), 120);

            throw new RateLimitExceededException(120);
        });
        $team = $this->answering(static function () use (&$requests): string {
            ++$requests;

            return 'team';
        });

        $out = $this->failureOf(fn (): string => $this->accounts($default, $team)->invoke(self::PINNED, 'Review.')->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([120, 0], [$out->secondsUntilAnAccountIsFree, $requests]);
    }

    // Forced order: the default account's pin cools right after the scan read the team account, so after the read that found the default account free. The default account is read again before it sends too, so it gets no request and the team account answers.
    public function testTheFirstFreeAccountWhosePinCoolsDuringTheScanGetsNoRequest(): void
    {
        $requests = 0;
        $default = $this->answering(static function () use (&$requests): string {
            ++$requests;

            return 'default';
        });
        $coolingDuringTheScan = new PinCoolingAfterARead($this->pins, $this->deepinfra('team'), $this->deepinfra(Account::DEFAULT), 120);
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $default, 'team' => $this->answering('team')], new NoCooldowns(), $this->clock, new NullLogger(), $coolingDuringTheScan, new OwnersOrderRanking(), new PicksInMemory());

        $answer = $platform->invoke(self::PINNED, 'Review.')->asText();

        self::assertSame(['team', 0], [$answer, $requests]);
    }

    // Forced order: the default account's 429 cools the team account's pin for a second, so the team account is skipped before it sends, and that pin ends while the last account is tried. The team account is free once the call failed but was never sent to, so the call waits a second instead of failing, and the next call goes to the team account.
    public function testAnAccountThatFreesUpDuringTheCallGivesAWaitOfASecondAndTheNextCallReachesIt(): void
    {
        $accounts = new AccountWindowsOnAClock($this->clock, [Provider::OpenAiCompatible->value => [Account::DEFAULT, 'team', 'last']]);
        $default = $this->answering(function (): never {
            $this->pins->coolDown($this->deepinfra('team'), 1);

            throw new RateLimitExceededException(120);
        });
        $last = $this->answering(function (): never {
            $this->clock->sleep(2);

            throw new RateLimitExceededException(120);
        });
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $default, 'team' => $this->answering('team'), 'last' => $last], $accounts, $this->clock, new NullLogger(), $this->pins, new OwnersOrderRanking(), new PicksInMemory());

        $out = $this->failureOf(static fn (): string => $platform->invoke(self::PINNED, 'Review.')->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame(1, $out->secondsUntilAnAccountIsFree);
        self::assertSame('team', $platform->invoke(self::PINNED, 'Review.')->asText());
    }

    public function testThePinStoreAloneLeavesAnotherRouterProviderOnTheSameAccountFree(): void
    {
        $this->pins->coolDown($this->deepinfra(Account::DEFAULT), 300);

        $answer = $this->accounts($this->answering('first'), $this->answering('second'))->invoke('moonshotai/Kimi-K3.1-Pro:novita', 'Review.');

        self::assertSame('first', $answer->asText());
    }

    public function testWhenEveryPinCoolsTheCallSendsNothingAndWaitsForTheShortestRemainingPin(): void
    {
        $this->pins->coolDown($this->deepinfra(Account::DEFAULT), 120);
        $this->pins->coolDown($this->deepinfra('team'), 30);
        $default = new FailingWhenRead(new RateLimitExceededException(1));
        $team = new FailingWhenRead(new RateLimitExceededException(1));

        $out = $this->failureOf(fn (): object => $this->accounts($default, $team)->invoke(self::PINNED, 'Review.'));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([30, 0, 0], [$out->secondsUntilAnAccountIsFree, $default->calls, $team->calls]);
    }

    // Forced order: the default account's pin ends right after it was read, while the team account's pin is read. A second read of the stores would find the default account free and report a wait of 0 while the call was refused; the one read reports the wait it decided on.
    public function testAPinThatEndsBetweenTheReadsOfTwoAccountsStillGivesAWaitAboveZero(): void
    {
        $this->pins->coolDown($this->deepinfra(Account::DEFAULT), 1);
        $this->pins->coolDown($this->deepinfra('team'), 120);
        $endingWhileRead = new ClockMovingAfterARead($this->pins, $this->clock, $this->deepinfra(Account::DEFAULT), 2);
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $this->answering('first'), 'team' => $this->answering('second')], new NoCooldowns(), $this->clock, new NullLogger(), $endingWhileRead, new OwnersOrderRanking(), new PicksInMemory());

        $out = $this->failureOf(static fn (): object => $platform->invoke(self::PINNED, 'Review.'));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame(1, $out->secondsUntilAnAccountIsFree);
        self::assertFalse($this->pins->isCoolingDown($this->deepinfra(Account::DEFAULT)));
    }

    // Forced order: the account store refuses to save its window, so it reads every account free while the pin cools; the wait still comes from the pin.
    public function testAPinThatCoolsWhileTheAccountWindowWasNotSavedStillGivesAWaitAboveZero(): void
    {
        $pool = new class extends ArrayAdapter {
            #[Override]
            public function save(CacheItemInterface $item): bool
            {
                return str_starts_with($item->getKey(), 'pinned-provider-cooldown-') && parent::save($item);
            }
        };
        $clock = new NativeClock();
        $locks = new LockFactory(new InMemoryStore());
        $provider = Provider::OpenAiCompatible;
        $accounts = new AccountCooldownWindows(new ReadingsInMemory($clock), $pool, $locks, $clock, new InMemoryLedger(), new NullLogger(), StoredSerializerFactory::create(), [$provider->value => [Account::DEFAULT]]);
        $pins = new PinnedProviderCooldownWindows($pool, $clock, $locks, new NullLogger());
        $platform = new AccountFailoverPlatform($provider, [Account::DEFAULT => $this->answering(static fn (): never => throw new RateLimitExceededException(120))], $accounts, $clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());

        $out = $this->failureOf(static fn (): object => $platform->invoke(self::PINNED, 'Review.'));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame(0, $accounts->secondsUntilAnAccountIsFree($provider));
        self::assertGreaterThan(0, $out->secondsUntilAnAccountIsFree);
        self::assertLessThanOrEqual(120, $out->secondsUntilAnAccountIsFree);
    }

    /**
     * @param non-empty-string       $model
     * @param non-empty-list<string> $tails
     */
    #[DataProvider('modelsThatPinNothing')]
    public function testAModelIdOutsideTheRouterShapeCoolsNoPin(string $model, array $tails): void
    {
        $this->accounts(new FailingWhenRead(new RateLimitExceededException(120)), $this->answering('second'))->invoke($model, 'Review.')->asText();

        self::assertSame(array_fill(0, count($tails), 0), array_map(fn (string $tail): int => $this->pins->secondsUntilFree($this->pinned(Account::DEFAULT, $tail)), $tails));
    }

    /**
     * @return iterable<string, array{non-empty-string, non-empty-list<string>}>
     */
    public static function modelsThatPinNothing(): iterable
    {
        yield 'a trailing newline' => ["owner/model:router\n", ['router', "router\n"]];
        yield 'a newline before the colon' => ["owner/model\n:router", ['router']];
        yield 'a nested owner' => ['owner/group/model:router', ['router']];
        yield 'a no-break space in the model' => ["owner/mo\u{00A0}del:router", ['router']];
        yield 'a next-line character in the model' => ["owner/mo\u{0085}del:router", ['router']];
        yield 'a tag without an owner' => ['llama3:8b', ['8b']];
        yield 'a fine-tune id' => ['ft:gpt-4o-mini:org:custom:id', ['id']];
    }

    // Forced order: the pin store's cache fails while saving, so the account cools for the 429's wait instead and the provider is not called again at once.
    public function testAPinStoreThatFailsWhileSavingCoolsTheAccountInsteadAndKeepsThe429(): void
    {
        $pool = new class extends ArrayAdapter {
            #[Override]
            public function save(CacheItemInterface $item): bool
            {
                if (str_starts_with($item->getKey(), 'pinned-provider-cooldown-')) {
                    throw new RuntimeException('The disk is full.');
                }

                return parent::save($item);
            }
        };
        $accounts = new AccountWindowsOnAClock($this->clock, [Provider::OpenAiCompatible->value => [Account::DEFAULT]]);
        $pins = new PinnedProviderCooldownWindows($pool, $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $this->answering(static fn (): never => throw new RateLimitExceededException(120))], $accounts, $this->clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());

        $out = $this->failureOf(static fn (): object => $platform->invoke(self::PINNED, 'Review.'));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([120, 120, 0], [$out->secondsUntilAnAccountIsFree, $accounts->secondsUntilFree(new Account(Provider::OpenAiCompatible, Account::DEFAULT)), $pins->secondsUntilFree($this->deepinfra(Account::DEFAULT))]);
    }

    // Forced order: a 429 with a reset of zero, and the pin store's cache refuses the save, so the account's window is the only one; it lasts the same second a header of zero gives, so the call reports a typed wait instead of the failover's error.
    public function testAZeroResetWhosePinIsNotSavedStillCoolsTheAccountForASecondAndGivesATypedWait(): void
    {
        $pool = new class extends ArrayAdapter {
            #[Override]
            public function save(CacheItemInterface $item): bool
            {
                return false;
            }
        };
        $requests = 0;
        $accounts = new AccountWindowsOnAClock($this->clock, [Provider::OpenAiCompatible->value => [Account::DEFAULT]]);
        $pins = new PinnedProviderCooldownWindows($pool, $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());
        $limited = $this->answering(static function () use (&$requests): never {
            ++$requests;

            throw new RateLimitExceededException(0);
        });
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $limited], $accounts, $this->clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());

        $out = $this->failureOf(static fn (): object => $platform->invoke(self::PINNED, 'Review.'));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([1, 1, 1], [$requests, $out->secondsUntilAnAccountIsFree, $accounts->secondsUntilFree(new Account(Provider::OpenAiCompatible, Account::DEFAULT))]);
    }

    // Forced order: no pin is asked for and the store saves nothing, so a one-second wait would undercut the 120 seconds the provider named; the failover's own error stays.
    public function testAnUnpinnedLimitWhoseWindowIsNotSavedKeepsTheFailoversErrorInsteadOfAOneSecondWait(): void
    {
        $limited = $this->answering(static fn (): never => throw new RateLimitExceededException(120));
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $limited], new NoCooldowns(), $this->clock, new NullLogger(), $this->pins, new OwnersOrderRanking(), new PicksInMemory());

        $out = $this->failureOf(static fn (): object => $platform->invoke('model', 'Review.'));

        self::assertNotInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertInstanceOf(RuntimeException::class, $out);
    }

    // Forced order: the call is pinned and neither store saves a window, so nothing ended and no account freed up; the typed wait is the 120 seconds the provider named, not a second, and a caller that waits it out sends one request per wait.
    public function testAPinnedLimitWhoseWindowsAreNotSavedGivesATypedWaitOfTheResetTheProviderNamed(): void
    {
        $pool = new class extends ArrayAdapter {
            #[Override]
            public function save(CacheItemInterface $item): bool
            {
                return false;
            }
        };
        $requests = 0;
        $pins = new PinnedProviderCooldownWindows($pool, $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());
        $limited = $this->answering(static function () use (&$requests): never {
            ++$requests;

            throw new RateLimitExceededException(120);
        });
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $limited], new NoCooldowns(), $this->clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());

        $out = $this->failureOf(static fn (): object => $platform->invoke(self::PINNED, 'Review.'));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([1, 120, false], [$requests, $out->secondsUntilAnAccountIsFree, $out->isInAStore]);
    }

    // Forced order: two pinned accounts fail with limits of 300 and 45 seconds and no window is saved, so the wait is the shorter one, after which an account can take the retry.
    public function testPinnedLimitsWhoseWindowsAreNotSavedWaitForTheShortestResetNamed(): void
    {
        $pool = new class extends ArrayAdapter {
            #[Override]
            public function save(CacheItemInterface $item): bool
            {
                return false;
            }
        };
        $pins = new PinnedProviderCooldownWindows($pool, $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());
        $first = $this->answering(static fn (): never => throw new RateLimitExceededException(300));
        $second = $this->answering(static fn (): never => throw new RateLimitExceededException(45));
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $first, 'team' => $second], new NoCooldowns(), $this->clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());

        $out = $this->failureOf(static fn (): object => $platform->invoke(self::PINNED, 'Review.'));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame(45, $out->secondsUntilAnAccountIsFree);
    }

    // Forced order: another worker extends the first account's pin to 300 seconds while the second call is in flight, and the second account's 120-second pin is not saved, so the shortest original reset (1) would send the retry to the second account too early.
    public function testAnAccountWhosePinAnotherWorkerExtendedIsNotRetriedBeforeTheOtherAccountsReset(): void
    {
        $pool = new class extends ArrayAdapter {
            public bool $refuses = false;

            #[Override]
            public function save(CacheItemInterface $item): bool
            {
                return !$this->refuses && parent::save($item);
            }
        };
        $pins = new PinnedProviderCooldownWindows($pool, $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());
        $first = $this->answering(static fn (): never => throw new RateLimitExceededException(1));
        $second = $this->answering(function () use ($pins, $pool): never {
            $pins->coolDown($this->deepinfra(Account::DEFAULT), 300);
            $pool->refuses = true;

            throw new RateLimitExceededException(120);
        });
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $first, 'team' => $second], new NoCooldowns(), $this->clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());

        $out = $this->failureOf(static fn (): object => $platform->invoke(self::PINNED, 'Review.'));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame(120, $out->secondsUntilAnAccountIsFree);
    }

    // Forced order: the first account's pin is stored for 5 more seconds when the call begins, so the call never sends to it, and the second account's 3600-second reset is not saved; the wait is the first account's, as it would be had the second window been saved.
    public function testAPinnedCallWaitsForAnUntriedAccountsStoredPinWhenTheLimitedAccountsLongerResetIsNotSaved(): void
    {
        $pool = new class extends ArrayAdapter {
            public bool $refuses = false;

            #[Override]
            public function save(CacheItemInterface $item): bool
            {
                return !$this->refuses && parent::save($item);
            }
        };
        $pins = new PinnedProviderCooldownWindows($pool, $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());
        $pins->coolDown($this->deepinfra(Account::DEFAULT), 5);
        $pool->refuses = true;
        $requests = 0;
        $first = $this->answering(static function () use (&$requests): never {
            ++$requests;

            throw new RateLimitExceededException(1);
        });
        $second = $this->answering(static fn (): never => throw new RateLimitExceededException(3600));
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $first, 'team' => $second], new NoCooldowns(), $this->clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());

        $out = $this->failureOf(static fn (): object => $platform->invoke(self::PINNED, 'Review.'));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([0, 5], [$requests, $out->secondsUntilAnAccountIsFree]);
    }

    // Forced order: the pin's save succeeds and the clock then runs past the whole reset before the call reads, so only the one-second typed minimum is left, not the full reset again.
    public function testAPinWhoseWindowAlreadyRanOutBeforeTheReadWaitsOnlyTheMinimumNotTheWholeResetAgain(): void
    {
        $clock = $this->clock;
        $pool = new class($clock) extends ArrayAdapter {
            public function __construct(private readonly MockClock $clock)
            {
                parent::__construct();
            }

            #[Override]
            public function save(CacheItemInterface $item): bool
            {
                $saved = parent::save($item);
                $this->clock->sleep(120);

                return $saved;
            }
        };
        $pins = new PinnedProviderCooldownWindows($pool, $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());
        $limited = $this->answering(static fn (): never => throw new RateLimitExceededException(120));
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $limited], new NoCooldowns(), $this->clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());

        $out = $this->failureOf(static fn (): object => $platform->invoke(self::PINNED, 'Review.'));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame(1, $out->secondsUntilAnAccountIsFree);
    }

    // Forced order: a pinned 429 without a reset and no window saved, so the wait is the default minute the pin would have cooled for.
    public function testAPinnedLimitWithoutAResetWhoseWindowsAreNotSavedWaitsTheDefaultMinute(): void
    {
        $pool = new class extends ArrayAdapter {
            #[Override]
            public function save(CacheItemInterface $item): bool
            {
                return false;
            }
        };
        $pins = new PinnedProviderCooldownWindows($pool, $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());
        $limited = $this->answering(static fn (): never => throw new RateLimitExceededException());
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $limited], new NoCooldowns(), $this->clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());

        $out = $this->failureOf(static fn (): object => $platform->invoke(self::PINNED, 'Review.'));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame(AccountCooldowns::SECONDS_WITHOUT_RESET, $out->secondsUntilAnAccountIsFree);
    }

    public function testAZeroResetCoolsThePinForASecondLikeARetryAfterHeaderOfZero(): void
    {
        $this->accounts($this->answering(static fn (): never => throw new RateLimitExceededException(0)), $this->answering('second'))->invoke(self::PINNED, 'Review.')->asText();

        self::assertSame(1, $this->pins->secondsUntilFree($this->deepinfra(Account::DEFAULT)));
    }

    // Forced order: the accounts never cool, so only the pin decides, and its one-second window ends right after it was saved, before the call reads the waits again; the call still reports a typed wait instead of the failover's error.
    public function testAPinWhoseWindowEndsBetweenTheSaveAndTheReadAfterSendingStillGivesATypedWait(): void
    {
        $clock = $this->clock;
        $pool = new class($clock) extends ArrayAdapter {
            public function __construct(private readonly MockClock $clock)
            {
                parent::__construct();
            }

            #[Override]
            public function save(CacheItemInterface $item): bool
            {
                $saved = parent::save($item);
                $this->clock->sleep(2);

                return $saved;
            }
        };
        $requests = 0;
        $pins = new PinnedProviderCooldownWindows($pool, $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());
        $limited = $this->answering(static function () use (&$requests): never {
            ++$requests;

            throw new RateLimitExceededException(1);
        });
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $limited], new NoCooldowns(), $this->clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());

        $out = $this->failureOf(static fn (): object => $platform->invoke(self::PINNED, 'Review.'));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([1, 1, 0], [$requests, $out->secondsUntilAnAccountIsFree, $pins->secondsUntilFree($this->deepinfra(Account::DEFAULT))]);
    }

    // Forced order: neither store saves a window, so the provider's 429 would send the reviewer straight back to the limited pin.
    public function testAPinnedLimitReadFromTheAnswerWhoseWindowsAreNotSavedGivesATypedWaitOfTheResetTheProviderNamed(): void
    {
        $platform = $this->whoseSavesAreRefused([Account::DEFAULT => new FailingWhenRead(new RateLimitExceededException(120))]);
        $answer = $platform->invoke(self::PINNED, 'Review.');

        $out = $this->failureOf(static fn (): string => $answer->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame(120, $out->secondsUntilAnAccountIsFree);
    }

    // Forced, at a whole second (the account store rounds its ends up to one): a window runs before the 120 s limit is read, so it is kept, and the first pin lookup takes the second number of seconds, before a second account's window (the third); only a pinned call waits its own longer limit.
    /**
     * @param non-empty-string $model
     * @param list<int>        $window
     * @param list<int|bool>   $wait
     */
    #[TestWith([self::PINNED, [10, 0], [120, false]])]
    #[TestWith([self::PINNED, [180, 0], [180, true]])]
    #[TestWith([self::UNPINNED.':fastest', [10, 0], [10, true]])]
    #[TestWith([self::UNPINNED, [10, 0], [10, true]])]
    #[TestWith([self::PINNED, [110, 112], [8, false]])]
    #[TestWith([self::PINNED, [118, 5], [115, false]])]
    #[TestWith([self::PINNED, [110, 112, 202], [8, false]])]
    #[TestWith([self::PINNED, [110, 119, 202], [1, false]])]
    #[TestWith([self::PINNED, [110, 112, 115], [3, false]])]
    #[TestWith([self::PINNED, [140, 112, 202], [28, true]])]
    public function testAnUnsavedPinnedLimitOutlastsAShorterAccountWindow(string $model, array $window, array $wait): void
    {
        $this->clock = new MockClock(sprintf('@%d', new MockClock()->now()->getTimestamp()));
        $names = isset($window[2]) ? [Account::DEFAULT, 'team'] : [Account::DEFAULT];
        $locks = new LockFactory(new InMemoryStore());
        $accounts = new AccountCooldownWindows(new ReadingsInMemory($this->clock), new ArrayAdapter(), $locks, $this->clock, new InMemoryLedger(), new NullLogger(), StoredSerializerFactory::create(), [Provider::OpenAiCompatible->value => $names]);
        $pins = new ClockMovingAfterARead(new PinnedProviderCooldownWindows(new RefusingPool(), $this->clock, $locks, new NullLogger()), $this->clock, $this->deepinfra(Account::DEFAULT), $window[1]);
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, array_fill_keys($names, new FailingWhenRead(new RateLimitExceededException(120))), $accounts, $this->clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());
        $answer = $platform->invoke($model, 'Review.');
        $accounts->coolDown(new Account(Provider::OpenAiCompatible, Account::DEFAULT), $window[0]);
        $accounts->coolDown(new Account(Provider::OpenAiCompatible, 'team'), $window[2] ?? 0);

        $out = $this->failureOf(static fn (): string => $answer->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame($wait, [$out->secondsUntilAnAccountIsFree, $out->isInAStore]);
    }

    // Forced order: the one-second pin ends right after it was saved, so the 429 would let the reviewer call it again at once.
    public function testAPinWhoseWindowEndsBetweenTheSaveAndTheReadOfTheAnswerStillGivesATypedWait(): void
    {
        $clock = $this->clock;
        $pool = new class($clock) extends ArrayAdapter {
            public function __construct(private readonly MockClock $clock)
            {
                parent::__construct();
            }

            #[Override]
            public function save(CacheItemInterface $item): bool
            {
                $saved = parent::save($item);
                $this->clock->sleep(2);

                return $saved;
            }
        };
        $pins = new PinnedProviderCooldownWindows($pool, $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => new FailingWhenRead(new RateLimitExceededException(1))], new NoCooldowns(), $this->clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());
        $answer = $platform->invoke(self::PINNED, 'Review.');

        $out = $this->failureOf(static fn (): string => $answer->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([1, 0], [$out->secondsUntilAnAccountIsFree, $pins->secondsUntilFree($this->deepinfra(Account::DEFAULT))]);
    }

    public function testAPinnedLimitBesideARejectedKeyWhoseWindowsAreNotSavedGivesATypedWaitOfTheResetTheProviderNamed(): void
    {
        $platform = $this->whoseSavesAreRefused([Account::DEFAULT => $this->rejecting(), 'team' => new FailingWhenRead(new RateLimitExceededException(120))]);
        $answer = $platform->invoke(self::PINNED, 'Review.');

        $out = $this->failureOf(static fn (): string => $answer->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([120, false], [$out->secondsUntilAnAccountIsFree, $out->isInAStore]);
    }

    // The key is rejected as the answer is read, because a restart after it would send to the limited account again.
    public function testARejectedKeyReadFromTheAnswerBesideAPinnedLimitNoStoreSavedWaitsForTheResetTheProviderNamed(): void
    {
        $limited = $this->answering(static fn () => throw new RateLimitExceededException(120));
        $platform = $this->whoseSavesAreRefused([Account::DEFAULT => $limited, 'team' => new FailingWhenRead(new AuthenticationException('Rejected.'))]);
        $answer = $platform->invoke(self::PINNED, 'Review.');

        $out = $this->failureOf(static fn (): string => $answer->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([120, false], [$out->secondsUntilAnAccountIsFree, $out->isInAStore]);
    }

    #[TestWith([new AuthenticationException('Rejected.')])]
    #[TestWith([new ServerException(503)])]
    public function testALimitBesideAnotherFailureKeepsTheFailoversErrorForAnUnpinnedCall(Throwable $failure): void
    {
        $limited = new RateLimitExceededException(120);
        $platform = $this->whoseSavesAreRefused([Account::DEFAULT => $this->answering(static fn () => throw $failure), 'team' => new FailingWhenRead($limited)]);
        $answer = $platform->invoke(self::UNPINNED, 'Review.');

        self::assertSame($limited, $this->failureOf(static fn (): string => $answer->asText()));
    }

    // Forced order: the second account's pin runs out while the first is limited and not saved, so a one-second wait would reach the limited one.
    public function testAnAccountFreedDuringTheCallNeverMakesTheNextSelectionSendToALimitedAccountNoStoreHolds(): void
    {
        $pool = new RefusingPool();
        $pool->refuses = false;
        $pins = new PinnedProviderCooldownWindows($pool, $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());
        $pins->coolDown($this->deepinfra('team'), 1);
        $pool->refuses = true;
        $requests = 0;
        $limited = $this->answering(function () use (&$requests): never {
            ++$requests;
            $this->clock->sleep(2);

            throw new RateLimitExceededException(120);
        });
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $limited, 'team' => $this->answering('Looks fine.')], new NoCooldowns(), $this->clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());

        $call = static fn (): string => $platform->invoke(self::PINNED, 'Review.')->asText();
        $out = $this->failureOf($call);
        // Only for a wait a store holds, because the vendor then starts the call again at once.
        if ($out instanceof EveryAccountCoolingDown && $out->isInAStore) {
            $this->failureOf($call);
        }

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([1, 120, false], [$requests, $out->secondsUntilAnAccountIsFree, $out->isInAStore]);
    }

    // Forced order: the account store throws on any write, because a pinned 429 must not write it (issue #2861).
    public function testAPinned429LeavesTheAccountStoreAloneAndTheCallerGetsThePinsWait(): void
    {
        $accounts = self::createStub(AccountCooldowns::class);
        $accounts->method('coolDownLimited')->willThrowException(new RuntimeException('The disk is full.'));
        $limited = new RateLimitExceededException(120);
        $logger = new BufferingLogger();
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => new FailingWhenRead($limited)], $accounts, $this->clock, $logger, $this->pins, new OwnersOrderRanking(), new PicksInMemory());
        $answer = $platform->invoke(self::PINNED, 'Review.');

        $out = $this->failureOf(static fn (): string => $answer->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([120, 120], [$out->secondsUntilAnAccountIsFree, $this->pins->secondsUntilFree($this->deepinfra(Account::DEFAULT))]);
        self::assertNotContains('The cooldown of account {account} could not be saved.', array_column($logger->cleanLogs(), 1));
    }

    // Forced order: the pin's stamping save throws after its first save held the pin, so the account store, which throws on any write, must stay untouched.
    public function testAPinned429WhosePinSaveInstantFailsLeavesTheAccountStoreAlone(): void
    {
        $pool = new class extends ArrayAdapter {
            private int $saves = 0;

            #[Override]
            public function save(CacheItemInterface $item): bool
            {
                if (2 === ++$this->saves) {
                    throw new RuntimeException('Cache stamping failed.');
                }

                return parent::save($item);
            }
        };
        $pins = new PinnedProviderCooldownWindows($pool, $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());
        $accounts = self::createStub(AccountCooldowns::class);
        $accounts->method('coolDownLimited')->willThrowException(new RuntimeException('The disk is full.'));
        $logger = new BufferingLogger();
        $platform = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => new FailingWhenRead(new RateLimitExceededException(120))], $accounts, $this->clock, $logger, $pins, new OwnersOrderRanking(), new PicksInMemory());
        $answer = $platform->invoke(self::PINNED, 'Review.');

        $out = $this->failureOf(static fn (): string => $answer->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([120, true], [$out->secondsUntilAnAccountIsFree, $pins->isCoolingDown($this->deepinfra(Account::DEFAULT))]);
        self::assertNotContains('The cooldown of account {account} could not be saved.', array_column($logger->cleanLogs(), 1));
    }

    // Forced order: the account cache refuses the save without throwing; an unpinned model, because a pinned 429 never writes that window.
    public function testAnAccountWindowTheCacheRefusesIsLoggedAndRecordsNoCooldown(): void
    {
        $pool = new class extends ArrayAdapter {
            #[Override]
            public function save(CacheItemInterface $item): bool
            {
                return false;
            }
        };
        $clock = new NativeClock();
        $provider = Provider::OpenAiCompatible;
        $ledger = new InMemoryLedger();
        $logger = new BufferingLogger();
        $accounts = new AccountCooldownWindows(new ReadingsInMemory($clock), $pool, new LockFactory(new InMemoryStore()), $clock, $ledger, $logger, StoredSerializerFactory::create(), [$provider->value => [Account::DEFAULT]]);
        $limited = new RateLimitExceededException(120);
        $platform = new AccountFailoverPlatform($provider, [Account::DEFAULT => new FailingWhenRead($limited)], $accounts, $this->clock, $logger, $this->pins, new OwnersOrderRanking(), new PicksInMemory());
        $answer = $platform->invoke(self::UNPINNED, 'Review.');

        $out = $this->failureOf(static fn (): string => $answer->asText());

        self::assertSame($limited, $out);
        self::assertSame(0, $this->pins->secondsUntilFree($this->deepinfra(Account::DEFAULT)));
        self::assertSame(0, $accounts->secondsUntilFree(new Account($provider, Account::DEFAULT)));
        self::assertNotContains(LedgerEventKind::AccountCooledDown, $ledger->kinds());
        self::assertContains('The cooldown of account {account} could not be saved.', array_column($logger->cleanLogs(), 1));
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-19T12:00:00.400000+00:00');
        $this->pins = new PinnedProviderCooldownWindows(new ArrayAdapter(), $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());
    }

    private function answering(string|Closure $answer): PlatformInterface
    {
        return MockPlatformFactory::createPlatform($answer);
    }

    private function rejecting(): PlatformInterface
    {
        return $this->answering(static fn () => throw new AuthenticationException('Rejected.'));
    }

    /**
     * @param non-empty-array<string, PlatformInterface> $platforms
     */
    private function whoseSavesAreRefused(array $platforms): AccountFailoverPlatform
    {
        $pins = new PinnedProviderCooldownWindows(new RefusingPool(), $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());

        return new AccountFailoverPlatform(Provider::OpenAiCompatible, $platforms, new NoCooldowns(), $this->clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());
    }

    private function accounts(PlatformInterface $default, PlatformInterface $team): AccountFailoverPlatform
    {
        return new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $default, 'team' => $team], new NoCooldowns(), $this->clock, new NullLogger(), $this->pins, new OwnersOrderRanking(), new PicksInMemory());
    }

    private function deepinfra(string $account): PinnedProvider
    {
        return $this->pinned($account, 'deepinfra');
    }

    private function pinned(string $account, string $routerProvider): PinnedProvider
    {
        return new PinnedProvider(new Account(Provider::OpenAiCompatible, $account), $routerProvider);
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
