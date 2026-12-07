<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryProviderOut;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ProviderOutage;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\DemoProviderBusy;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerEnd;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLimits;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerRateLimited;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Plugin\Vendor\Contract\NoProviderLeft;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Plugin\Vendor\Contract\VendorAccountBusy;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Throwable;

#[Group('persistence')]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(ReviewerLimits::class)]
#[CoversClass(DemoProviderBusy::class)]
#[CoversClass(ReviewerEnd::class)]
#[UsesClass(ReviewerLeases::class)]
#[UsesClass(ReviewerRateLimited::class)]
final class DemoRateLimitTest extends KernelTestCase
{
    private RoundFixture $fixture;

    public function testADemoReviewerWhoseProviderAnswers429IsFailedAsBusyWithoutAMessengerRetry(): void
    {
        $this->fixture->startOnTheSampleProject(1);
        $message = $this->fixture->bus->messages[0];
        $limited = new VerdictPerRole(failure: new ProviderRateLimited(60, EveryAccountCoolingDown::rateLimited(Provider::Anthropic, 60)));

        $this->fixture->deliver($message, $limited);

        $reviewer = $this->fixture->reviewer($message->reviewerId);
        self::assertSame(ReviewerState::Failed, $reviewer->state());
        self::assertSame(1, $limited->calls);
        self::assertSame(DemoProviderBusy::REASON, $reviewer->failure());
    }

    public function testADemoReviewerWhosePrimaryAndSubstituteAnswer429IsFailedAsBusy(): void
    {
        $this->assertFailedAsBusy($this->outageOf(ProviderOutage::rateLimited(Provider::Anthropic, 60), ProviderOutage::rateLimited(Provider::OpenAi, 60)));
    }

    public function testADemoReviewerWhoseProvidersAnswer503TwiceIsBlockedWithTheOutage(): void
    {
        $this->assertBlockedWithOutage($this->outageOf(ProviderOutage::coolingDown(Provider::Anthropic, 60), ProviderOutage::coolingDown(Provider::OpenAi, 60)));
    }

    public function testADemoReviewerWhosePrimaryAnswers429AndSubstitute503IsBlockedWithTheOutage(): void
    {
        $this->assertBlockedWithOutage($this->outageOf(ProviderOutage::rateLimited(Provider::Anthropic, 60), ProviderOutage::coolingDown(Provider::OpenAi, 60)));
    }

    public function testADemoReviewerWhoseLimitedPrimaryHasADisabledSubstituteIsFailedAsBusy(): void
    {
        $this->assertFailedAsBusy($this->outageOf(ProviderOutage::rateLimited(Provider::Anthropic, 60), ProviderOutage::disabled(Provider::OpenAi)));
    }

    public function testADemoReviewerWhoseLimitedPrimaryHasARejectedSubstituteKeyIsFailedAsBusy(): void
    {
        $this->assertFailedAsBusy($this->outageOf(ProviderOutage::rateLimited(Provider::Anthropic, 60), ProviderOutage::keysRejected(Provider::OpenAi)));
    }

    public function testADemoReviewerWhoseAccountsCoolDownAfterTransientFailuresIsBlockedWithTheOutage(): void
    {
        $this->fixture->startOnTheSampleProject(1);
        $message = $this->fixture->bus->messages[0];

        $this->fixture->deliver($message, new VerdictPerRole(failure: new ProviderRateLimited(60, new EveryAccountCoolingDown(Provider::Anthropic, 60))));

        $reviewer = $this->fixture->reviewer($message->reviewerId);
        self::assertSame(ReviewerState::Blocked, $reviewer->state());
        self::assertSame(new EveryAccountCoolingDown(Provider::Anthropic, 60)->getMessage(), $reviewer->failure());
    }

    public function testADemoReviewerLimitedWithoutAnyKnownCauseIsBlockedWithoutNamingALimit(): void
    {
        $this->fixture->startOnTheSampleProject(1);
        $message = $this->fixture->bus->messages[0];

        $this->fixture->deliver($message, new VerdictPerRole(failure: new ProviderRateLimited(60, new RuntimeException('429'))));

        $reviewer = $this->fixture->reviewer($message->reviewerId);
        self::assertSame(ReviewerState::Blocked, $reviewer->state());
        self::assertSame(ReviewerLimits::UNMARKED_OUTAGE, $reviewer->failure());
    }

    public function testADemoReviewerWhoseLocalAccountSemaphoreIsFullIsStillRetried(): void
    {
        $this->fixture->startOnTheSampleProject(1);
        $message = $this->fixture->bus->messages[0];

        try {
            $this->fixture->deliver($message, new VerdictPerRole(failure: VendorAccountBusy::at('anthropic')));
            self::fail('A busy account was ended instead of retried.');
        } catch (ReviewerRateLimited) {
        }

        self::assertSame(ReviewerState::Queued, $this->fixture->reviewer($message->reviewerId)->state());
    }

    public function testARealProjectReviewerWhoseProviderAnswers429IsStillRetried(): void
    {
        $this->fixture->start(1);
        $message = $this->fixture->bus->messages[0];

        try {
            $this->fixture->deliver($message, new VerdictPerRole(failure: new ProviderRateLimited(60, EveryAccountCoolingDown::rateLimited(Provider::Anthropic, 60))));
            self::fail('A real project reviewer was ended instead of retried.');
        } catch (ReviewerRateLimited $retry) {
            self::assertSame(60_000, $retry->getRetryDelay());
        }

        self::assertSame(ReviewerState::Queued, $this->fixture->reviewer($message->reviewerId)->state());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function outageOf(ProviderOutage $first, ProviderOutage ...$others): Throwable
    {
        $out = new EveryProviderOut([$first, ...array_values($others)]);

        return new NoProviderLeft($out->getMessage(), $out);
    }

    private function assertFailedAsBusy(Throwable $failure): void
    {
        $this->fixture->startOnTheSampleProject(1);
        $message = $this->fixture->bus->messages[0];

        $this->fixture->deliver($message, new VerdictPerRole(failure: $failure));

        $reviewer = $this->fixture->reviewer($message->reviewerId);
        self::assertSame(ReviewerState::Failed, $reviewer->state());
        self::assertSame(DemoProviderBusy::REASON, $reviewer->failure());
    }

    private function assertBlockedWithOutage(Throwable $failure): void
    {
        $this->fixture->startOnTheSampleProject(1);
        $message = $this->fixture->bus->messages[0];

        $this->fixture->deliver($message, new VerdictPerRole(failure: $failure));

        self::assertSame(ReviewerState::Blocked, $this->fixture->reviewer($message->reviewerId)->state());
    }
}
