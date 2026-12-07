<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ReviewServerAccess;
use Intakt\Core\Ai\Contract\ReviewTools;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\LimitedStarts;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\ReviewServerAccesses;
use Intakt\Core\Review\Contract\SampleChange;
use Intakt\Core\Review\Contract\VerdictParser;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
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
use Intakt\Core\Review\UseCase\RunReviewRound\DemoProviderBusy;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLimits;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerMovesToAnotherAccount;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\AccountLimitedVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\SymfonyAiVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageLedger;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Plugin\Vendor\Contract\ProviderFailedTransiently;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Tests\Core\Ai\Infrastructure\FailingWhenRead;
use Intakt\Tests\Core\Ai\Infrastructure\NoPinnedProviderCooldowns;
use Intakt\Tests\Core\Ai\Infrastructure\OwnersOrderRanking;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Core\Review\RecordedRoundUpdates;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;

// Through the real vendor stack down to scripted providers, so the limit mark is proven to survive from the provider's 429 to the demo reviewer's end.
#[Group('persistence')]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(ReviewerLimits::class)]
#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(LimitedStarts::class)]
#[CoversClass(EveryAccountCoolingDown::class)]
#[UsesClass(TierPlatform::class)]
#[UsesClass(AccountLimitedVendor::class)]
#[UsesClass(SymfonyAiVendor::class)]
#[UsesClass(ReviewerLeases::class)]
#[UsesClass(ProviderRateLimited::class)]
#[UsesClass(AccountCooldownWindows::class)]
final class DemoScriptedProviderTest extends KernelTestCase
{
    private RoundFixture $fixture;
    private AccountCooldownWindows $cooldowns;

    public function testADemoReviewerWhoseOnlyProviderAnswers429WhenReadIsFailedAsBusy(): void
    {
        $provider = new FailingWhenRead(new RateLimitExceededException(300));

        $reviewer = $this->reviewedBy($this->vendor($provider));

        self::assertSame(ReviewerState::Failed, $reviewer->state());
        self::assertSame(DemoProviderBusy::REASON, $reviewer->failure());
        self::assertSame(1, $provider->calls);
    }

    public function testADemoReviewerWhoseOnlyProviderRefuses429AsSentIsFailedAsBusy(): void
    {
        $provider = MockPlatformFactory::createPlatform(static fn () => throw new RateLimitExceededException(300));

        $reviewer = $this->reviewedBy($this->vendor($provider));

        self::assertSame(ReviewerState::Failed, $reviewer->state());
        self::assertSame(DemoProviderBusy::REASON, $reviewer->failure());
    }

    public function testADemoReviewerWhoseOnlyProviderAnswers503IsBlockedWithTheTransientFailureNotALimit(): void
    {
        $reviewer = $this->reviewedBy($this->vendor(new FailingWhenRead(new ServerException(503))));

        self::assertSame(ReviewerState::Blocked, $reviewer->state());
        self::assertSame(new ProviderFailedTransiently(new ServerException(503))->getMessage(), $reviewer->failure());
    }

    public function testADemoReviewerWhoseOnlyProviderRefuses503AsSentIsBlockedWithTheCooldown(): void
    {
        $provider = MockPlatformFactory::createPlatform(static fn () => throw new ServerException(503));

        $reviewer = $this->reviewedBy($this->vendor($provider));

        self::assertSame(ReviewerState::Blocked, $reviewer->state());
        self::assertSame(new EveryAccountCoolingDown(Provider::Anthropic, 1)->getMessage(), $reviewer->failure());
    }

    public function testADemoReviewerWhosePrimaryAndSubstituteAnswer429IsFailedAsBusy(): void
    {
        $reviewer = $this->reviewedBy($this->vendor(new FailingWhenRead(new RateLimitExceededException(300)), new FailingWhenRead(new RateLimitExceededException(300))));

        self::assertSame(ReviewerState::Failed, $reviewer->state());
        self::assertSame(DemoProviderBusy::REASON, $reviewer->failure());
    }

    public function testADemoReviewerWhosePrimaryAnswers429AndSubstitute503IsBlockedWithTheOutage(): void
    {
        $reviewer = $this->reviewedBy($this->vendor(new FailingWhenRead(new RateLimitExceededException(300)), new FailingWhenRead(new ServerException(503))));

        self::assertSame(ReviewerState::Blocked, $reviewer->state());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->cooldowns = new AccountCooldownWindows(new ReadingsInMemory(new NativeClock()), new ArrayAdapter(), new LockFactory(new InMemoryStore()), new NativeClock(), $this->fixture->ledger(), new NullLogger(), StoredSerializerFactory::create(), [Provider::Anthropic->value => [Account::DEFAULT], Provider::OpenAi->value => [Account::DEFAULT]]);
    }

    private function vendor(PlatformInterface $own, ?PlatformInterface $substitute = null): Vendor
    {
        $substitutes = $substitute instanceof PlatformInterface ? [['provider' => Provider::OpenAi->value, 'model' => RoundFixture::SUBSTITUTE_MODEL]] : [];
        $resolver = new ConfiguredTierResolver([SampleChange::PROJECT => ['tiers' => ['standard' => ['provider' => Provider::Anthropic->value, 'model' => RoundFixture::MODEL, 'substitutes' => $substitutes]]]], []);
        $accounts = fn (Provider $provider, PlatformInterface $platform): PlatformInterface => new AccountFailoverPlatform($provider, [Account::DEFAULT => $platform], $this->cooldowns, new NativeClock(), new NullLogger(), new NoPinnedProviderCooldowns(), new OwnersOrderRanking(), new PicksInMemory());
        $platforms = new ServiceLocator([
            Provider::Anthropic->value => static fn (): PlatformInterface => $accounts(Provider::Anthropic, $own),
            Provider::OpenAi->value => static fn (): PlatformInterface => $accounts(Provider::OpenAi, $substitute ?? $own),
        ]);
        $tiers = new TierPlatform($resolver, $platforms, $this->cooldowns, new NullLogger(), new NativeClock());
        $reviewer = new ReviewerAgent(new ReviewerPrompt(new Fence(), new PromptCut(new Fence()), new VerdictParser()), new ReviewerToolboxFactory()->create(...), new ReviewerRuns(new InMemoryMessageStore(), new StreamingFallbacks(new InMemoryLedger(), new NullLogger()), new LiveProgress(new RecordedRoundUpdates()), new ReviewerStopping(new StopRequests(new InMemoryLedger(), new LedgerPayloads(StoredSerializerFactory::create())))));
        $servers = self::createStub(ReviewServerAccesses::class);
        $servers->method('forRound')->willReturn(new ReviewServerAccess('intakt-review', 'http://localhost:7780/mcp/review', 'round-credential', new ReviewTools('read_file')));
        $limit = new VendorAccountLimit(new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore()))), 1);
        $vendor = new SymfonyAiVendor($tiers, $resolver, $reviewer, new VerdictStepAgent(new VerdictStepPrompt(new Fence())), new UsageLedger($this->fixture->ledger(), $this->fixture->clock, new NullLogger(), StoredSerializerFactory::create()), $limit, $this->fixture->clock, $servers);

        return new AccountLimitedVendor($vendor, $resolver, $tiers);
    }

    // Delivered again after a move to another provider, because Messenger redelivers it then, while a retry handed back with ReviewerRateLimited must escape the test as the slow wait it is.
    private function reviewedBy(Vendor $vendor): RoundReviewer
    {
        $this->fixture->startOnTheSampleProject(1);
        $message = $this->fixture->bus->messages[0];
        self::assertInstanceOf(ReviewWithReviewer::class, $message);

        for ($delivery = 0; $delivery < 3; ++$delivery) {
            try {
                $this->fixture->deliver($message, $vendor);

                break;
            } catch (ReviewerMovesToAnotherAccount) {
            }
        }

        return $this->fixture->reviewer($message->reviewerId);
    }
}
