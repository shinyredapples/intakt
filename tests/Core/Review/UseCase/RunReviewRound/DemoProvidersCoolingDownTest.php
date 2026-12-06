<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryProviderOut;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ProviderOutage;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Review\Contract\DemoProviderBusy;
use Intakt\Core\Review\Contract\SampleChange;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLimits;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\TypedProviderFailure;
use Intakt\Plugin\Vendor\Contract\NoProviderLeft;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Tests\Core\Ai\Infrastructure\FailingWhenRead;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Exception\RecoverableExceptionInterface;

#[Group('persistence')]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(NoProviderLeft::class)]
#[CoversClass(ReviewerLimits::class)]
#[CoversClass(TierPlatform::class)]
#[CoversClass(EveryAccountCoolingDown::class)]
#[CoversClass(TypedProviderFailure::class)]
#[CoversClass(ProviderRateLimited::class)]
#[UsesClass(ConfiguredTierResolver::class)]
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

    public function testADemoReviewerWhoseOnlyProviderCoolsDownAfterAFailureIsNotCalledRateLimited(): void
    {
        $failure = $this->failureOfADemoReviewerOnASingleProviderCoolingDown(afterFailures: true);

        self::assertNotSame(DemoProviderBusy::class, $failure);
    }

    public function testADemoReviewerWhoseOnlyProviderCoolsDownAfterALimitIsRecordedAsProviderBusy(): void
    {
        $failure = $this->failureOfADemoReviewerOnASingleProviderCoolingDown(afterFailures: false);

        self::assertSame(DemoProviderBusy::class, $failure);
    }

    // Through the tier platform of a tier without substitutes, because that tier waits for its one provider instead of ending blocked, so the cause can only travel with the wait.
    private function failureOfADemoReviewerOnASingleProviderCoolingDown(bool $afterFailures): ?string
    {
        $resolver = new ConfiguredTierResolver([SampleChange::PROJECT => ['tiers' => ['standard' => ['provider' => Provider::Anthropic->value, 'model' => 'big']]]], []);
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilAnAccountIsFree')->willReturn(60);
        $cooldowns->method('isCoolingDownOnlyAfterFailures')->willReturn($afterFailures);
        $out = null;
        try {
            new TierPlatform($resolver, new ServiceLocator([]), $cooldowns, new NullLogger())->answering(SampleChange::PROJECT, Tier::from('standard'));
        } catch (EveryAccountCoolingDown $cooling) {
            $out = $cooling;
        }
        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);

        $fixture = new RoundFixture(self::getContainer());
        $fixture->startOfProject(SampleChange::PROJECT, 1);
        $message = $fixture->bus->messages[0];
        try {
            $fixture->deliver($message, new VerdictPerRole(failure: TypedProviderFailure::of($out)));
        } catch (RecoverableExceptionInterface) {
        }

        return $fixture->reviewer($message->reviewerId)->failure();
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
