<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryProviderOut;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ProviderOutage;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\PinnedProviderCooldownWindows;
use Intakt\Core\Ai\Infrastructure\PoolRememberingItsSave;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Ai\Infrastructure\TypedRejectionConverter;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Throwable;

// On a mocked clock with every order forced, because a window that ends between two reads must be proven by construction, never by sleeping (issue #4437).
#[CoversClass(TierPlatform::class)]
#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(EveryAccountCoolingDown::class)]
#[CoversClass(ProviderOutage::class)]
#[UsesClass(AccountPlatform::class)]
#[UsesClass(AccountCooldownWindows::class)]
#[UsesClass(PoolRememberingItsSave::class)]
#[UsesClass(ModelWaits::class)]
#[UsesClass(PinnedProviderCooldownWindows::class)]
#[UsesClass(SendFailures::class)]
#[UsesClass(TypedRejectionConverter::class)]
#[UsesClass(ConfiguredTierResolver::class)]
#[UsesClass(EveryProviderOut::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(Account::class)]
#[UsesClass(Provider::class)]
#[UsesClass(Tier::class)]
final class TierPlatformRateLimitTest extends TestCase
{
    private const Provider OWN = Provider::OpenAiCompatible;

    private MockClock $clock;

    private AccountWindowsOnAClock $accounts;

    public function testTwoLimitsOnATierWithoutSubstitutesWaitAsARateLimit(): void
    {
        $out = $this->coolingDownAfter($this->limited(), $this->limited());

        self::assertSame([60, true], [$out->secondsUntilAnAccountIsFree, $out->isRateLimited]);
    }

    public function testTwoOutagesOnATierWithoutSubstitutesWaitAsNoRateLimit(): void
    {
        $out = $this->coolingDownAfter($this->unavailable(), $this->unavailable());

        self::assertSame([60, false], [$out->secondsUntilAnAccountIsFree, $out->isRateLimited]);
    }

    public function testALimitBesideAnOutageOnATierWithoutSubstitutesWaitsAsNoRateLimit(): void
    {
        $out = $this->coolingDownAfter($this->limited(), $this->unavailable());

        self::assertSame([60, false], [$out->secondsUntilAnAccountIsFree, $out->isRateLimited]);
    }

    public function testALimitedProviderAmongSubstitutesCarriesTheRateLimitAndAnOutageDoesNot(): void
    {
        $this->accounts->coolDown(new Account(Provider::Anthropic, Account::DEFAULT), null);
        $router = $this->router([Account::DEFAULT => $this->limited(), 'team' => $this->limited()]);
        $this->failureOf(static fn (): string => $router->invoke('model', 'Review.')->asText());

        $out = $this->failureOf(fn (): ResolvedModel => $this->tiers($router, $this->accounts, [['provider' => Provider::Anthropic->value, 'model' => 'other']])->answering('demo', Tier::Strong));

        self::assertInstanceOf(EveryProviderOut::class, $out);
        self::assertSame('Every provider of the tier is out: openai_compatible for 60 s, anthropic for 60 s.', $out->getMessage());
        self::assertSame([true, false], array_map(static fn (ProviderOutage $outage): bool => $outage->isRateLimited, $out->outages));
    }

    // Forced order: the cache saves the account's window and refuses its limit mark, so a 429 leaves a window whose cause is unknown.
    public function testALimitWhoseMarkTheCacheRefusedWaitsAsNoRateLimit(): void
    {
        $windows = new AccountCooldownWindows(new ReadingsInMemory(new NativeClock()), new RefusingTheLimitMark(), new LockFactory(new InMemoryStore()), new NativeClock(), new InMemoryLedger(), new NullLogger(), StoredSerializerFactory::create(), [Provider::Anthropic->value => [Account::DEFAULT]]);
        $windows->coolDownLimited(new Account(Provider::Anthropic, Account::DEFAULT), 300);

        $out = $this->failureOf(fn (): ResolvedModel => $this->onAnthropic($windows)->answering('demo', Tier::Strong));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertGreaterThan(0, $out->secondsUntilAnAccountIsFree);
        self::assertFalse($out->isRateLimited);
    }

    // The control for the forced order below, so that test fails only because the window ended in between.
    public function testALimitAskedRightAfterTheWaitReadWaitsAsARateLimit(): void
    {
        $out = $this->failureOf(fn (): ResolvedModel => $this->onAnthropic($this->limitedOnAnthropic(0))->answering('demo', Tier::Strong));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertTrue($out->isRateLimited);
    }

    // Forced order: the window ends right after the wait read and before the limit is asked, so the limit question finds the account free.
    public function testALimitWhoseWindowEndsBetweenTheWaitReadAndTheLimitQuestionWaitsAsNoRateLimit(): void
    {
        $out = $this->failureOf(fn (): ResolvedModel => $this->onAnthropic($this->limitedOnAnthropic(60))->answering('demo', Tier::Strong));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([60, false], [$out->secondsUntilAnAccountIsFree, $out->isRateLimited]);
    }

    // Forced order: the outage window of 60 s is read, ends, and a limit of 60 s is saved before the limit is asked, so the limit waits as long as the outage the read saw and only when it was saved tells them apart.
    public function testALimitAsLongAsAnOutageThatEndedAfterTheWaitReadWaitsAsNoRateLimit(): void
    {
        $windows = $this->accounts;
        $clock = $this->clock;
        $account = new Account(Provider::Anthropic, Account::DEFAULT);
        $windows->coolDown($account, 60);
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilAnAccountIsFree')->willReturnCallback(static function (Provider $provider) use ($windows, $clock, $account): int {
            $seconds = $windows->secondsUntilAnAccountIsFree($provider);
            $clock->sleep(60);
            $windows->coolDownLimited($account, 60);

            return $seconds;
        });
        $cooldowns->method('isEveryAccountLimited')->willReturnCallback($windows->isEveryAccountLimited(...));

        $out = $this->failureOf(fn (): ResolvedModel => $this->onAnthropic($cooldowns)->answering('demo', Tier::Strong));

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([60, false, 60], [$out->secondsUntilAnAccountIsFree, $out->isRateLimited, $windows->secondsUntilFree($account)]);
    }

    // Forced order through a substitute, because outageOf() asks the same question after its own wait read.
    public function testAnOutageWhoseWindowEndsBetweenTheWaitReadAndTheLimitQuestionCarriesNoRateLimit(): void
    {
        $cooldowns = $this->limitedOnAnthropic(60);
        $router = $this->router([Account::DEFAULT => MockPlatformFactory::createPlatform('first')]);
        $this->accounts->coolDown(new Account(self::OWN, Account::DEFAULT), null);

        $out = $this->failureOf(fn (): ResolvedModel => $this->tiers($router, $cooldowns, [['provider' => Provider::Anthropic->value, 'model' => 'other']])->answering('demo', Tier::Strong));

        self::assertInstanceOf(EveryProviderOut::class, $out);
        self::assertSame([[60, false], [60, false]], array_map(static fn (ProviderOutage $outage): array => [$outage->secondsUntilFree, $outage->isRateLimited], $out->outages));
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-06T12:00:00+00:00');
        $this->accounts = new AccountWindowsOnAClock($this->clock, [self::OWN->value => [Account::DEFAULT, 'team'], Provider::Anthropic->value => [Account::DEFAULT]]);
    }

    private function limited(): PlatformInterface
    {
        return new FailingWhenRead(new RateLimitExceededException(60));
    }

    // Called twice, because a limit hands the call on to the next account while an outage ends it there.
    private function coolingDownAfter(PlatformInterface $first, PlatformInterface $second): EveryAccountCoolingDown
    {
        $router = $this->router([Account::DEFAULT => $first, 'team' => $second]);
        $this->failureOf(static fn (): string => $router->invoke('model', 'Review.')->asText());
        $this->failureOf(static fn (): string => $router->invoke('model', 'Review.')->asText());

        $out = $this->failureOf(fn (): ResolvedModel => $this->tiers($router, $this->accounts, [])->answering('demo', Tier::Strong));
        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);

        return $out;
    }

    private function unavailable(): PlatformInterface
    {
        return new FailingWhenRead(new ServerException(503));
    }

    /**
     * @param non-empty-array<string, PlatformInterface> $platforms
     */
    private function router(array $platforms): AccountFailoverPlatform
    {
        $pins = new PinnedProviderCooldownWindows(new ArrayAdapter(), $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());

        return new AccountFailoverPlatform(self::OWN, $platforms, $this->accounts, $this->clock, new NullLogger(), $pins, new OwnersOrderRanking(), new PicksInMemory());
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

    /**
     * @param list<array{provider: string, model: non-empty-string}> $substitutes
     */
    private function tiers(AccountFailoverPlatform $router, AccountCooldowns $cooldowns, array $substitutes): TierPlatform
    {
        $strong = ['provider' => self::OWN->value, 'model' => 'model'];
        if ([] !== $substitutes) {
            $strong['substitutes'] = $substitutes;
        }

        $substitute = MockPlatformFactory::createPlatform('substitute');
        $platforms = new ServiceLocator([
            self::OWN->value => static fn (): PlatformInterface => $router,
            Provider::Anthropic->value => static fn (): PlatformInterface => $substitute,
        ]);

        return new TierPlatform(new ConfiguredTierResolver(['demo' => ['tiers' => ['strong' => $strong]]], []), $platforms, $cooldowns, new NullLogger(), $this->clock);
    }

    // A plain platform, so the tier reads the account windows themselves.
    private function onAnthropic(AccountCooldowns $cooldowns): TierPlatform
    {
        $platforms = new ServiceLocator([Provider::Anthropic->value => static fn (): PlatformInterface => MockPlatformFactory::createPlatform('answer')]);

        return new TierPlatform(new ConfiguredTierResolver(['demo' => ['tiers' => ['strong' => ['provider' => Provider::Anthropic->value, 'model' => 'big']]]], []), $platforms, $cooldowns, new NullLogger(), $this->clock);
    }

    // A limited Anthropic account on the mocked clock whose wait read moves the clock on by the given seconds, so the windows end before anything else is read.
    private function limitedOnAnthropic(int $endsAfterTheWaitRead): AccountCooldowns
    {
        $windows = $this->accounts;
        $clock = $this->clock;
        $windows->coolDownLimited(new Account(Provider::Anthropic, Account::DEFAULT), 60);
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilAnAccountIsFree')->willReturnCallback(static function (Provider $provider) use ($windows, $clock, $endsAfterTheWaitRead): int {
            $seconds = $windows->secondsUntilAnAccountIsFree($provider);
            $clock->sleep($endsAfterTheWaitRead);

            return $seconds;
        });
        $cooldowns->method('isEveryAccountLimited')->willReturnCallback($windows->isEveryAccountLimited(...));

        return $cooldowns;
    }
}
