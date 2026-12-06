<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use ArrayObject;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\EveryProviderOut;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ProviderOutage;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierProviderDisabled;
use Intakt\Core\Ai\Contract\TierRequest;
use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Budget\Contract\MeasuredUse;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\StoredSerializerFactory;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(TierPlatform::class)]
#[CoversClass(EveryProviderOut::class)]
#[CoversClass(ProviderOutage::class)]
#[UsesClass(AccountCooldownWindows::class)]
#[UsesClass(ConfiguredTierResolver::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
#[UsesClass(EveryKeyRejected::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(Provider::class)]
#[UsesClass(Tier::class)]
#[UsesClass(TierProviderDisabled::class)]
#[UsesClass(TierRequest::class)]
#[UsesClass(TierResolutionFailure::class)]
final class TierPlatformTest extends TestCase
{
    public function testEachProjectSendsTheSameTierToItsOwnProviderAndModel(): void
    {
        $platform = $this->tierPlatform();

        $alpha = $platform->invoke($platform->answering('alpha', Tier::Strong), TierRequest::of('review'))->asText();
        $beta = $platform->invoke($platform->answering('beta', Tier::Strong), TierRequest::of('review'))->asText();

        self::assertSame('anthropic answered as big', $alpha);
        self::assertSame('openai answered as other', $beta);
    }

    public function testATierOnADisabledProviderIsRefusedBeforeAnyCall(): void
    {
        $this->expectException(TierProviderDisabled::class);

        $this->tierPlatform(disabled: ['openai' => 'Provider "openai" is disabled: set OPENAI_API_KEY to enable it.'])->answering('beta', Tier::Strong);
    }

    public function testATierWhoseProviderHasAFreeAccountIsAnsweredByItsOwnModelEvenWithSubstitutes(): void
    {
        self::assertEquals(new ResolvedModel(Provider::Anthropic, 'big'), $this->tierPlatform()->answering('gamma', Tier::Strong));
    }

    public function testATierWhoseProviderIsOutGoesToItsFirstSubstituteAndTheSwitchIsLogged(): void
    {
        $logger = new BufferingLogger();

        $answering = $this->tierPlatform($this->out(Provider::Anthropic), $logger)->answering('gamma', Tier::Strong);

        self::assertEquals(new ResolvedModel(Provider::OpenAi, 'sub-openai'), $answering);
        self::assertSame([['info', 'Provider {own} is out, so the review goes to the substitute {substitute}.', ['own' => 'anthropic', 'substitute' => 'openai']]], $logger->cleanLogs());
    }

    public function testASubstituteWhoseEveryAccountIsOutIsSkippedForTheNextOne(): void
    {
        $answering = $this->tierPlatform($this->out(Provider::Anthropic, Provider::OpenAi))->answering('gamma', Tier::Strong);

        self::assertSame(Provider::OpenAiCompatible, $answering->provider);
    }

    public function testATierWithoutSubstitutesWhoseProviderIsOutWaitsForItAndIsNeverSubstituted(): void
    {
        try {
            $this->tierPlatform($this->out(Provider::Anthropic))->answering('alpha', Tier::Strong);
            self::fail('A provider whose every account is out was chosen.');
        } catch (EveryAccountCoolingDown $out) {
            self::assertSame(60, $out->secondsUntilAnAccountIsFree);
            self::assertStringContainsString('"anthropic"', $out->getMessage());
        }
    }

    public function testATierWhoseEveryProviderIsOutNamesEachProviderAndItsWait(): void
    {
        try {
            $this->tierPlatform($this->out(Provider::Anthropic, Provider::OpenAi, Provider::OpenAiCompatible))->answering('gamma', Tier::Strong);
            self::fail('A tier whose every provider is out was answered.');
        } catch (EveryProviderOut $out) {
            self::assertSame('Every provider of the tier is out: anthropic for 60 s, openai for 60 s, openai_compatible for 60 s.', $out->getMessage());
        }
    }

    public function testATierWhoseProviderIsOutAndWhoseEverySubstituteIsDisabledEndsAsAnOutageInsteadOfWaiting(): void
    {
        $platform = $this->tierPlatform($this->out(Provider::Anthropic), disabled: ['openai' => 'disabled', 'openai_compatible' => 'disabled']);

        try {
            $platform->answering('gamma', Tier::Strong);
            self::fail('A tier whose every usable provider is out was answered.');
        } catch (EveryProviderOut $out) {
            self::assertSame('Every provider of the tier is out: anthropic for 60 s.', $out->getMessage());
        }
    }

    // The reviewer's probe: no account of the primary is configured, so it is disabled, and a free substitute stands in.
    public function testATierWhosePrimaryIsDisabledIsAnsweredByAFreeSubstituteAndTheSwitchIsLogged(): void
    {
        $logger = new BufferingLogger();

        $answering = $this->tierPlatform(
            logger: $logger,
            disabled: ['anthropic' => 'Provider is disabled: no enabled accounts.'],
        )->answering('gamma', Tier::Strong);

        self::assertEquals(new ResolvedModel(Provider::OpenAi, 'sub-openai'), $answering);
        self::assertSame([['info', 'Provider {own} is out, so the review goes to the substitute {substitute}.', ['own' => 'anthropic', 'substitute' => 'openai']]], $logger->cleanLogs());
    }

    public function testATierWhosePrimaryIsDisabledAndWhoseSubstitutesAreOutEndsAsAnOutageNamingThePrimaryAsDisabled(): void
    {
        $platform = $this->tierPlatform($this->out(Provider::OpenAi, Provider::OpenAiCompatible), disabled: ['anthropic' => 'disabled']);

        try {
            $platform->answering('gamma', Tier::Strong);
            self::fail('A tier whose every provider is out was answered.');
        } catch (EveryProviderOut $out) {
            self::assertSame('Every provider of the tier is out: anthropic disabled, openai for 60 s, openai_compatible for 60 s.', $out->getMessage());
        }
    }

    public function testATierWithoutSubstitutesWhoseEveryKeyWasRejectedIsTheRejectionAndNotAWait(): void
    {
        $this->expectException(EveryKeyRejected::class);

        $this->tierPlatform($this->rejected(Provider::Anthropic))->answering('alpha', Tier::Strong);
    }

    public function testASubstituteWhoseEveryKeyWasRejectedIsSkippedForTheNextOne(): void
    {
        $answering = $this->tierPlatform($this->rejected(Provider::Anthropic, Provider::OpenAi))->answering('gamma', Tier::Strong);

        self::assertSame(Provider::OpenAiCompatible, $answering->provider);
    }

    public function testATierWhoseEveryProviderIsOutNamesTheRejectedKeysInsteadOfAWait(): void
    {
        try {
            $this->tierPlatform($this->rejected(Provider::Anthropic, Provider::OpenAi, Provider::OpenAiCompatible))->answering('gamma', Tier::Strong);
            self::fail('A tier whose every provider rejected its keys was answered.');
        } catch (EveryProviderOut $out) {
            self::assertSame('Every provider of the tier is out: anthropic keys rejected, openai keys rejected, openai_compatible keys rejected.', $out->getMessage());
        }
    }

    public function testTheReasonKeepsTheWaitReadWhileChoosingEvenWhenTheCooldownEndsAfterwards(): void
    {
        /** @var ArrayObject<string, int> $reads */
        $reads = new ArrayObject();
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilAnAccountIsFree')->willReturnCallback(static function (Provider $provider) use ($reads): int {
            $reads[$provider->value] = ($reads[$provider->value] ?? 0) + 1;

            return 1 === $reads[$provider->value] ? 60 : 0;
        });

        try {
            $this->tierPlatform($cooldowns)->answering('gamma', Tier::Strong);
            self::fail('A tier whose every provider is out was answered.');
        } catch (EveryProviderOut $out) {
            self::assertSame('Every provider of the tier is out: anthropic for 60 s, openai for 60 s, openai_compatible for 60 s.', $out->getMessage());
        }
    }

    public function testATierWithoutSubstitutesWhoseProviderWasLimitedWaitsAsALimit(): void
    {
        $windows = $this->windowsOn(new ArrayAdapter());
        $windows->coolDown(new Account(Provider::Anthropic, Account::DEFAULT), 300);

        try {
            $this->tierPlatform($windows)->answering('alpha', Tier::Strong);
            self::fail('A provider whose every account is limited was chosen.');
        } catch (EveryAccountCoolingDown $out) {
            self::assertFalse($out->isAfterFailures);
        }
    }

    // The window is cleared on the second look at the rejection, which comes after the wait was read and before the cause is, so the wait and the cause see different moments (review finding F2).
    public function testATierWithoutSubstitutesWhoseFailuresCooldownEndsBetweenTheWaitAndTheCauseIsNotALimit(): void
    {
        $windows = $this->windowsOn($this->poolEndingTheWindowBeforeTheCauseIsRead());
        $windows->coolDownAfterAFailure(new Account(Provider::Anthropic, Account::DEFAULT));

        try {
            $this->tierPlatform($windows)->answering('alpha', Tier::Strong);
            self::fail('A provider whose account cooled down was chosen on a stale wait.');
        } catch (EveryAccountCoolingDown $out) {
            self::assertTrue($out->isAfterFailures);
        }
    }

    public function testATierWhoseProviderWasLimitedBesideDisabledSubstitutesEndsAsARateLimitedOutage(): void
    {
        $windows = $this->windowsOn(new ArrayAdapter());
        $windows->coolDown(new Account(Provider::Anthropic, Account::DEFAULT), 300);

        self::assertTrue($this->outageOfTheOnlyUsableProvider($windows)->isRateLimited());
    }

    public function testATierWhoseFailuresCooldownEndsBetweenTheWaitAndTheCauseIsAnOutageThatIsNotRateLimited(): void
    {
        $windows = $this->windowsOn($this->poolEndingTheWindowBeforeTheCauseIsRead());
        $windows->coolDownAfterAFailure(new Account(Provider::Anthropic, Account::DEFAULT));

        self::assertFalse($this->outageOfTheOnlyUsableProvider($windows)->isRateLimited());
    }

    public function testACallGoesToTheProviderOfTheModelItIsGiven(): void
    {
        $answer = $this->tierPlatform()->invoke(new ResolvedModel(Provider::OpenAi, 'sub-openai'), TierRequest::of('review'))->asText();

        self::assertSame('openai answered as sub-openai', $answer);
    }

    public function testTheTiersOutputLimitReachesTheVendorCallOfThatTier(): void
    {
        /** @var ArrayObject<string, array<string, mixed>> $sent */
        $sent = new ArrayObject();
        $platform = $this->limitedPlatform($sent);

        $platform->invoke($platform->answering('limited', Tier::Strong), TierRequest::of('review'))->asText();
        $platform->invoke($platform->answering('limited', Tier::Standard), TierRequest::of('review'))->asText();
        $platform->invoke($platform->answering('limited', Tier::Light), TierRequest::of('review'))->asText();

        self::assertSame(16000, $sent['big'][PlatformOptions::MAX_OUTPUT_TOKENS] ?? null);
        self::assertSame(8000, $sent['middle'][PlatformOptions::MAX_OUTPUT_TOKENS] ?? null);
        self::assertSame(4000, $sent['small'][PlatformOptions::MAX_OUTPUT_TOKENS] ?? null);
    }

    public function testALimitTheCallerSetsIsKept(): void
    {
        /** @var ArrayObject<string, array<string, mixed>> $sent */
        $sent = new ArrayObject();
        $platform = $this->limitedPlatform($sent);

        $platform->invoke($platform->answering('limited', Tier::Strong), TierRequest::of('review')->withDefaults(...[PlatformOptions::MAX_OUTPUT_TOKENS => 99]))->asText();

        self::assertSame(99, $sent['big'][PlatformOptions::MAX_OUTPUT_TOKENS] ?? null);
    }

    public function testATierWithoutALimitSendsNone(): void
    {
        /** @var ArrayObject<string, array<string, mixed>> $sent */
        $sent = new ArrayObject();

        $platform = $this->limitedPlatform($sent);
        $platform->invoke($platform->answering('unlimited', Tier::Strong), TierRequest::of('review'))->asText();

        self::assertSame([], $sent['big'] ?? null);
    }

    public function testACliProviderGetsNoLimitOption(): void
    {
        /** @var ArrayObject<string, array<string, mixed>> $sent */
        $sent = new ArrayObject();
        $platform = $this->limitedPlatform($sent);

        $platform->invoke(new ResolvedModel(Provider::ClaudeCode, 'cli', 16000), TierRequest::of('review'))->asText();

        self::assertSame([], $sent['cli'] ?? null);
    }

    /**
     * @param ArrayObject<string, array<string, mixed>> $sent
     */
    private function limitedPlatform(ArrayObject $sent): TierPlatform
    {
        $resolver = new ConfiguredTierResolver([
            'limited' => ['tiers' => [
                'strong' => ['provider' => 'anthropic', 'model' => 'big', 'max_output' => 16000],
                'standard' => ['provider' => 'anthropic', 'model' => 'middle', 'max_output' => 8000],
                'light' => ['provider' => 'anthropic', 'model' => 'small', 'max_output' => 4000],
            ]],
            'unlimited' => ['tiers' => ['strong' => ['provider' => 'anthropic', 'model' => 'big']]],
        ], []);
        $inner = MockPlatformFactory::createPlatform('ok', name: 'anthropic');
        $recording = self::createStub(PlatformInterface::class);
        $recording->method('invoke')->willReturnCallback(static function (Model|string $model, array|string|object $input, array $options) use ($sent, $inner): DeferredResult {
            $name = $model instanceof Model ? $model->getName() : $model;
            if ('' === $name) {
                throw new LogicException('The model name is empty.');
            }

            if (is_string($model)) {
                $model = $name;
            }

            $options = array_filter($options, is_string(...), ARRAY_FILTER_USE_KEY);
            $sent[$name] = $options;

            return $inner->invoke($model, $input, $options);
        });
        $platforms = new ServiceLocator([
            Provider::Anthropic->value => fn (): PlatformInterface => $recording,
            Provider::ClaudeCode->value => fn (): PlatformInterface => $recording,
        ]);

        return new TierPlatform($resolver, $platforms, new NoCooldowns(), new NullLogger());
    }

    private function out(Provider ...$providers): AccountCooldowns
    {
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilAnAccountIsFree')->willReturnCallback(static fn (Provider $provider): int => in_array($provider, $providers, true) ? 60 : 0);

        return $cooldowns;
    }

    // Cooling down as well, because a rejected account cools down until its marker ends.
    private function rejected(Provider ...$providers): AccountCooldowns
    {
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilAnAccountIsFree')->willReturnCallback(static fn (Provider $provider): int => in_array($provider, $providers, true) ? 60 : 0);
        $cooldowns->method('isEveryAccountRejected')->willReturnCallback(static fn (Provider $provider): bool => in_array($provider, $providers, true));

        return $cooldowns;
    }

    private function windowsOn(CacheItemPoolInterface $pool): AccountCooldownWindows
    {
        return new AccountCooldownWindows(self::createStub(MeasuredUse::class), $pool, new LockFactory(new InMemoryStore()), new NativeClock(), new InMemoryLedger(), new NullLogger(), StoredSerializerFactory::create(), [Provider::Anthropic->value => [Account::DEFAULT]]);
    }

    // Cleared on the second rejection read, because the first is the selection's own before the wait and the second comes from the cause read just before it looks at the window.
    private function poolEndingTheWindowBeforeTheCauseIsRead(): CacheItemPoolInterface
    {
        $cache = new ArrayAdapter();
        $rejectionReads = 0;
        $pool = self::createStub(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturnCallback(static function (string $key) use ($cache, &$rejectionReads): CacheItemInterface {
            if (str_contains($key, '-rejected-') && 2 === ++$rejectionReads) {
                $cache->clear();
            }

            return $cache->getItem($key);
        });
        $pool->method('save')->willReturnCallback($cache->save(...));

        return $pool;
    }

    private function outageOfTheOnlyUsableProvider(AccountCooldowns $cooldowns): ProviderOutage
    {
        try {
            $this->tierPlatform($cooldowns, disabled: ['openai' => 'disabled', 'openai_compatible' => 'disabled'])->answering('gamma', Tier::Strong);
            self::fail('A tier whose only usable provider cooled down was answered.');
        } catch (EveryProviderOut $out) {
            $cooling = array_values(array_filter($out->outages, static fn (ProviderOutage $outage): bool => Provider::Anthropic === $outage->provider));
            self::assertCount(1, $cooling);

            return $cooling[0];
        }
    }

    /**
     * @param array<string, string> $disabled
     */
    private function tierPlatform(AccountCooldowns $cooldowns = new NoCooldowns(), ?BufferingLogger $logger = null, array $disabled = []): TierPlatform
    {
        $resolver = new ConfiguredTierResolver([
            'alpha' => ['tiers' => ['strong' => ['provider' => 'anthropic', 'model' => 'big']]],
            'beta' => ['tiers' => ['strong' => ['provider' => 'openai', 'model' => 'other']]],
            'gamma' => ['tiers' => ['strong' => ['provider' => 'anthropic', 'model' => 'big', 'substitutes' => [
                ['provider' => 'openai', 'model' => 'sub-openai'],
                ['provider' => 'openai_compatible', 'model' => 'sub-compatible'],
            ]]]],
        ], $disabled);

        $platforms = new ServiceLocator([
            Provider::Anthropic->value => fn (): PlatformInterface => $this->platform(Provider::Anthropic),
            Provider::OpenAi->value => fn (): PlatformInterface => $this->platform(Provider::OpenAi),
        ]);

        return new TierPlatform($resolver, $platforms, $cooldowns, $logger ?? new NullLogger());
    }

    private function platform(Provider $provider): PlatformInterface
    {
        $answer = static fn (Model $model): string => sprintf('%s answered as %s', $provider->value, $model->getName());

        return MockPlatformFactory::createPlatform($answer, name: $provider->value);
    }
}
