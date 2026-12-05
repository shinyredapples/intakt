<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\EveryProviderOut;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ProviderOutage;
use Intakt\Core\Review\Contract\DemoProviderBusy;
use Intakt\Core\Review\Contract\SampleChange;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLimits;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Plugin\Vendor\Contract\NoProviderLeft;
use Intakt\Tests\Core\Ai\Infrastructure\FailingWhenRead;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\ServerException;

#[Group('persistence')]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(NoProviderLeft::class)]
#[CoversClass(ReviewerLimits::class)]
#[UsesClass(EveryProviderOut::class)]
#[UsesClass(ProviderOutage::class)]
final class DemoProvidersCoolingDownTest extends KernelTestCase
{
    public function testADemoReviewerWhoseProviderAndSubstituteAreBothLimitedIsRecordedAsProviderBusy(): void
    {
        $script = new ScriptedRound(new RoundFixture(self::getContainer()), self::getContainer());
        $script->fixture->startOfProject(SampleChange::PROJECT, 1);
        $limited = new FailingWhenRead(new RateLimitExceededException(300));

        $script->consume($script->vendorOf(SampleChange::PROJECT, $limited, $limited));

        $reviewer = $script->fixture->reviewer($script->fixture->bus->messages[0]->reviewerId);
        self::assertSame(DemoProviderBusy::class, $reviewer->failure(), $reviewer->state()->value);
    }

    public function testADemoReviewerWhoseProviderAndSubstituteBothFailTransientlyIsNotCalledRateLimited(): void
    {
        $script = new ScriptedRound(new RoundFixture(self::getContainer()), self::getContainer());
        $script->fixture->startOfProject(SampleChange::PROJECT, 1);
        $failing = new FailingWhenRead(new ServerException(503));

        $script->consume($script->vendorOf(SampleChange::PROJECT, $failing, $failing));

        $reviewer = $script->fixture->reviewer($script->fixture->bus->messages[0]->reviewerId);
        self::assertSame(ReviewerState::Blocked, $reviewer->state());
        self::assertNotSame(DemoProviderBusy::class, $reviewer->failure());
    }

    public function testADemoReviewerWhoseLimitedProviderHasOnlyADisabledSubstituteIsRecordedAsProviderBusy(): void
    {
        $out = new EveryProviderOut([ProviderOutage::coolingDown(Provider::Anthropic, 300), ProviderOutage::disabled(Provider::OpenAi)]);

        self::assertSame(DemoProviderBusy::class, $this->failureOfADemoReviewerAfter($out));
    }

    public function testADemoReviewerWhoseLimitedProviderHasASubstituteWithRejectedKeysIsRecordedAsProviderBusy(): void
    {
        $out = new EveryProviderOut([ProviderOutage::coolingDown(Provider::Anthropic, 300), ProviderOutage::keysRejected(Provider::OpenAi)]);

        self::assertSame(DemoProviderBusy::class, $this->failureOfADemoReviewerAfter($out));
    }

    public function testADemoReviewerWhoseLimitedProviderHasAFailingSubstituteStaysBlockedWithTheOutage(): void
    {
        $out = new EveryProviderOut([ProviderOutage::coolingDown(Provider::Anthropic, 300), ProviderOutage::coolingDownAfterFailures(Provider::OpenAi, 60)]);

        self::assertSame($out->getMessage(), $this->failureOfADemoReviewerAfter($out));
    }

    public function testADemoReviewerWhoseProvidersAreOnlyDisabledStaysBlockedWithTheOutage(): void
    {
        $out = new EveryProviderOut([ProviderOutage::disabled(Provider::Anthropic), ProviderOutage::disabled(Provider::OpenAi)]);

        self::assertSame($out->getMessage(), $this->failureOfADemoReviewerAfter($out));
    }

    public function testAReviewerOfAnotherProjectWhoseProvidersAreAllLimitedStaysBlockedWithTheOutage(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $fixture->startOfProject('beta', 1);
        $message = $fixture->bus->messages[0];
        $out = new EveryProviderOut([ProviderOutage::coolingDown(Provider::Anthropic, 300), ProviderOutage::coolingDown(Provider::OpenAi, 300)]);

        $fixture->deliver($message, new VerdictPerRole(failure: new NoProviderLeft($out->getMessage(), $out)));

        self::assertSame(ReviewerState::Blocked, $fixture->reviewer($message->reviewerId)->state());
    }

    private function failureOfADemoReviewerAfter(EveryProviderOut $out): ?string
    {
        $fixture = new RoundFixture(self::getContainer());
        $fixture->startOfProject(SampleChange::PROJECT, 1);
        $message = $fixture->bus->messages[0];

        $fixture->deliver($message, new VerdictPerRole(failure: new NoProviderLeft($out->getMessage(), $out)));

        return $fixture->reviewer($message->reviewerId)->failure();
    }
}
