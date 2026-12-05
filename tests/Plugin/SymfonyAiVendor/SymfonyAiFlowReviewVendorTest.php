<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\SymfonyAiVendor;

use Closure;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Maintainer\Contract\FlowFinding;
use Intakt\Core\Maintainer\Contract\FlowReviewAnswer;
use Intakt\Core\Maintainer\Contract\FlowReviewRequest;
use Intakt\Core\Maintainer\Infrastructure\FlowReviewAgent;
use Intakt\Core\Maintainer\Infrastructure\FlowReviewPrompt;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\UntrustedSource;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageStarted;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\SymfonyAiFlowReviewVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\TierRoutedPlatform;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageLedger;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageReservation;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Tests\Core\Ai\Infrastructure\NoCooldowns;
use Intakt\Tests\Core\Review\Contract\ScriptedReviewer;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;

#[CoversClass(SymfonyAiFlowReviewVendor::class)]
#[UsesClass(FlowReviewAgent::class)]
#[UsesClass(FlowReviewPrompt::class)]
#[UsesClass(FlowReviewAnswer::class)]
#[UsesClass(FlowReviewRequest::class)]
#[UsesClass(FlowFinding::class)]
#[UsesClass(Fence::class)]
#[UsesClass(UntrustedSource::class)]
#[UsesClass(Tier::class)]
#[UsesClass(Provider::class)]
#[UsesClass(ConfiguredTierResolver::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(TierPlatform::class)]
#[UsesClass(TierRoutedPlatform::class)]
#[UsesClass(UsageLedger::class)]
#[UsesClass(UsageStarted::class)]
#[UsesClass(UsageReservation::class)]
#[UsesClass(ProviderRateLimited::class)]
#[UsesClass(VendorAccountLimit::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerEventKind::class)]
#[UsesClass(AppendResult::class)]
final class SymfonyAiFlowReviewVendorTest extends KernelTestCase
{
    public function testTheSessionsTokensAreChargedToTheProjectOnTheStandardTier(): void
    {
        $ledger = new InMemoryLedger();

        $answer = $this->vendor(static fn (): string => '{"findings":[]}', $ledger)->review($this->request());

        self::assertEquals(new FlowReviewAnswer([]), $answer);
        self::assertSame(['started', 'settled'], array_column($ledger->payloads(), 'phase'));
        self::assertSame(['alpha', 'standard'], [$ledger->payloads()[0]['project'], $ledger->payloads()[0]['tier']]);
    }

    public function testAnInvalidAnswerIsNoAnswerButItsCallIsStillSettled(): void
    {
        $ledger = new InMemoryLedger();

        $answer = $this->vendor(static fn (): string => '{"findings": tru', $ledger)->review($this->request());

        self::assertNull($answer);
        self::assertSame(['started', 'settled'], array_column($ledger->payloads(), 'phase'));
    }

    public function testAFailedSessionCallIsATypedProviderErrorAndLeftUnsettled(): void
    {
        $ledger = new InMemoryLedger();
        $limited = static fn (): never => throw new RateLimitExceededException(30);

        try {
            $this->vendor($limited, $ledger)->review($this->request());
            self::fail('A failed session call must stay an error, never an answer.');
        } catch (ProviderRateLimited $rateLimited) {
            self::assertSame(30, $rateLimited->retryAfterSeconds);
        }

        self::assertSame(['started', 'unsettled'], array_column($ledger->payloads(), 'phase'));
    }

    private function vendor(Closure $answer, InMemoryLedger $ledger): SymfonyAiFlowReviewVendor
    {
        $resolver = new ConfiguredTierResolver(['alpha' => ['tiers' => [
            'standard' => ['provider' => 'anthropic', 'model' => 'middle'],
        ]]], []);
        $platform = MockPlatformFactory::createPlatform($answer, eventDispatcher: ScriptedReviewer::in(self::getContainer())->dispatcher);
        $platforms = new ServiceLocator([Provider::Anthropic->value => static fn (): PlatformInterface => $platform]);
        $usage = new UsageLedger($ledger, new MockClock('2026-11-30 06:00:00 UTC'), new NullLogger(), StoredSerializerFactory::create());
        $limit = new VendorAccountLimit(new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore()))), 1);

        return new SymfonyAiFlowReviewVendor(new TierPlatform($resolver, $platforms, new NoCooldowns(), new NullLogger()), new FlowReviewAgent(new FlowReviewPrompt(new Fence())), $usage, $limit);
    }

    private function request(): FlowReviewRequest
    {
        return new FlowReviewRequest('alpha', "Flow report of project alpha:\nHand-overs by what they hold:\n  no task waits on a session or a person");
    }
}
