<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\ReviewServerAccesses;
use Intakt\Core\Review\Contract\SampleChange;
use Intakt\Core\Review\Contract\VerdictParser;
use Intakt\Core\Review\Infrastructure\LiveProgress;
use Intakt\Core\Review\Infrastructure\ReviewerAgent;
use Intakt\Core\Review\Infrastructure\ReviewerPrompt;
use Intakt\Core\Review\Infrastructure\ReviewerRuns;
use Intakt\Core\Review\Infrastructure\ReviewerStopping;
use Intakt\Core\Review\Infrastructure\ReviewerToolboxFactory;
use Intakt\Core\Review\Infrastructure\StopRequests;
use Intakt\Core\Review\Infrastructure\StreamingFallbacks;
use Intakt\Core\Review\Infrastructure\VerdictStepAgent;
use Intakt\Core\Review\Infrastructure\VerdictStepPrompt;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\AccountLimitedVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\SymfonyAiVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageLedger;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Tests\Core\Ai\Infrastructure\NoPinnedProviderCooldowns;
use Intakt\Tests\Core\Ai\Infrastructure\OwnersOrderRanking;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Core\Review\RecordedRoundUpdates;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\StoredSerializerFactory;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;

// The real vendor stack of the sample project down to scripted providers, so a provider's 429 travels the path a live one takes; shared by the round's and the demo command's tests.
final readonly class ScriptedDemoVendor
{
    private AccountCooldownWindows $cooldowns;

    public function __construct(private RoundFixture $fixture, private ReviewServerAccesses $servers)
    {
        $this->cooldowns = new AccountCooldownWindows(new ReadingsInMemory(new NativeClock()), new ArrayAdapter(), new LockFactory(new InMemoryStore()), new NativeClock(), $fixture->ledger(), new NullLogger(), StoredSerializerFactory::create(), [Provider::Anthropic->value => [Account::DEFAULT], Provider::OpenAi->value => [Account::DEFAULT]]);
    }

    public function of(PlatformInterface $own, ?PlatformInterface $substitute = null, ?Ledger $usage = null): Vendor
    {
        $substitutes = $substitute instanceof PlatformInterface ? [['provider' => Provider::OpenAi->value, 'model' => RoundFixture::SUBSTITUTE_MODEL]] : [];
        $resolver = new ConfiguredTierResolver([SampleChange::PROJECT => ['tiers' => ['standard' => ['provider' => Provider::Anthropic->value, 'model' => RoundFixture::MODEL, 'substitutes' => $substitutes], 'light' => ['provider' => Provider::Anthropic->value, 'model' => RoundFixture::MODEL]]]], []);
        $accounts = fn (Provider $provider, PlatformInterface $platform): PlatformInterface => new AccountFailoverPlatform($provider, [Account::DEFAULT => $platform], $this->cooldowns, new NativeClock(), new NullLogger(), new NoPinnedProviderCooldowns(), new OwnersOrderRanking(), new PicksInMemory());
        $platforms = new ServiceLocator([
            Provider::Anthropic->value => static fn (): PlatformInterface => $accounts(Provider::Anthropic, $own),
            Provider::OpenAi->value => static fn (): PlatformInterface => $accounts(Provider::OpenAi, $substitute ?? $own),
        ]);
        $tiers = new TierPlatform($resolver, $platforms, $this->cooldowns, new NullLogger(), new NativeClock());
        $reviewer = new ReviewerAgent(new ReviewerPrompt(new Fence(), new PromptCut(new Fence()), new VerdictParser()), new ReviewerToolboxFactory()->create(...), new ReviewerRuns(new InMemoryMessageStore(), new StreamingFallbacks(new InMemoryLedger(), new NullLogger()), new LiveProgress(new RecordedRoundUpdates()), new ReviewerStopping(new StopRequests(new InMemoryLedger(), new LedgerPayloads(StoredSerializerFactory::create())))));
        $limit = new VendorAccountLimit(new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore()))), 1);
        $vendor = new SymfonyAiVendor($tiers, $resolver, $reviewer, new VerdictStepAgent(new VerdictStepPrompt(new Fence())), new UsageLedger($usage ?? $this->fixture->ledger(), $this->fixture->clock, new NullLogger(), StoredSerializerFactory::create()), $limit, $this->fixture->clock, $this->servers);

        return new AccountLimitedVendor($vendor, $resolver, $tiers);
    }
}
