<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\ReviewServerAccesses;
use Intakt\Core\Review\Infrastructure\LiveProgress;
use Intakt\Core\Review\Infrastructure\ReviewerAgent;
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
use Intakt\Tests\Core\Ai\Infrastructure\FailingWhenRead;
use Intakt\Tests\Core\Ai\Infrastructure\NoPinnedProviderCooldowns;
use Intakt\Tests\Core\Ai\Infrastructure\OwnersOrderRanking;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Core\Git\UseCase\PushBranch\MergeScenario;
use Intakt\Tests\Core\Review\Contract\ScriptedReviewer;
use Intakt\Tests\Core\Review\Infrastructure\RemembersNothing;
use Intakt\Tests\Core\Review\RecordedRoundUpdates;
use Intakt\Tests\Support\StoredSerializerFactory;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;
use Throwable;

// The real vendor stack down to two scripted accounts of one vendor, because which account a retry goes to is decided in that stack and nowhere else.
final readonly class ReviewerOnTwoAccounts
{
    public TierPlatform $tiers;

    public Vendor $vendor;

    public function __construct(RoundFixture $fixture, ContainerInterface $container, ReviewServerAccesses $servers, string|Throwable $default, string|Throwable $team)
    {
        $locks = new LockFactory(new InMemoryStore());
        $ledger = $fixture->ledger();
        $clock = $fixture->clock;
        $logger = new NullLogger();
        $serializer = StoredSerializerFactory::create();
        $dispatcher = ScriptedReviewer::in($container)->dispatcher;
        $platforms = array_map(static fn (string|Throwable $answer): PlatformInterface => $answer instanceof Throwable ? new FailingWhenRead($answer) : MockPlatformFactory::createPlatform($answer, eventDispatcher: $dispatcher), [Account::DEFAULT => $default, 'team' => $team]);
        $cooldowns = new AccountCooldownWindows(new ReadingsInMemory($clock), new ArrayAdapter(), $locks, $clock, $ledger, $logger, $serializer, [Provider::Anthropic->value => array_keys($platforms)]);
        $accounts = new AccountFailoverPlatform(Provider::Anthropic, $platforms, $cooldowns, $clock, $logger, new NoPinnedProviderCooldowns(), new OwnersOrderRanking(), new PicksInMemory());
        $resolver = new ConfiguredTierResolver([MergeScenario::PROJECT => ['tiers' => ['standard' => ['provider' => 'anthropic', 'model' => RoundFixture::MODEL]]]], []);
        $runs = new ReviewerRuns(new InMemoryMessageStore(), new StreamingFallbacks($ledger, $logger), new LiveProgress(new RecordedRoundUpdates()), new ReviewerStopping(new StopRequests($ledger, $fixture->ledgerPayloads())));

        $this->tiers = new TierPlatform($resolver, new ServiceLocator([Provider::Anthropic->value => static fn (): PlatformInterface => $accounts]), $cooldowns, $logger, $clock);
        $this->vendor = new AccountLimitedVendor(new SymfonyAiVendor(
            $this->tiers,
            $resolver,
            new ReviewerAgent(RemembersNothing::prompt(), new ReviewerToolboxFactory()->create(...), $runs),
            new VerdictStepAgent(new VerdictStepPrompt(new Fence())),
            new UsageLedger($ledger, $clock, $logger, $serializer),
            new VendorAccountLimit(new SemaphoreFactory(new LockStore($locks)), 3),
            $clock,
            $servers,
        ), $resolver, $this->tiers);
    }
}
