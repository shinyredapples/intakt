<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\SymfonyAiVendor\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountChoice;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\KeyRejected;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierInvoker;
use Intakt\Core\Ai\Contract\TierProviderDisabled;
use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\AccountLimitedVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\StartedCall;
use Intakt\Plugin\Vendor\Contract\ProviderFailedTransiently;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Plugin\Vendor\Contract\ProviderRejectedTheKey;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorAccountOut;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Intakt\Tests\Core\Ai\Infrastructure\AccountWindowsOnAClock;
use Intakt\Tests\Core\Ai\Infrastructure\NoPinnedProviderCooldowns;
use Intakt\Tests\Core\Ai\Infrastructure\OwnersOrderRanking;
use Intakt\Tests\Core\Budget\PicksInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Uid\UuidV7;
use Throwable;

#[CoversClass(AccountLimitedVendor::class)]
#[CoversClass(VendorAccountOut::class)]
#[CoversClass(StartedCall::class)]
#[UsesClass(ReviewRequest::class)]
#[UsesClass(Checkout::class)]
#[UsesClass(ReviewerConversation::class)]
#[UsesClass(ReviewBrief::class)]
#[UsesClass(ChangeUnderReview::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(VerdictStepCall::class)]
#[UsesClass(VerdictStepRequest::class)]
#[UsesClass(Paths::class)]
#[UsesClass(ProviderRateLimited::class)]
#[UsesClass(ProviderFailedTransiently::class)]
#[UsesClass(ProviderRejectedTheKey::class)]
#[UsesClass(TierProviderDisabled::class)]
#[UsesClass(TierResolutionFailure::class)]
#[UsesClass(Account::class)]
#[UsesClass(KeyRejected::class)]
#[UsesClass(EveryKeyRejected::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
#[UsesClass(AccountChoice::class)]
#[UsesClass(AccountFailoverPlatform::class)]
#[UsesClass(TierPlatform::class)]
final class AccountLimitedVendorTest extends TestCase
{
    public function testAReviewOnAnAccountWithAFreePlaceReturnsTheVendorsVerdict(): void
    {
        $verdict = new VendorReview(Verdict::unreadApproval());
        $vendor = self::createStub(Vendor::class);
        $vendor->method('review')->willReturn($verdict);

        $result = $this->vendor($vendor)->review('intakt', Tier::Standard, $this->request());

        self::assertSame($verdict, $result);
    }

    public function testAJudgementOnAnAccountWithAFreePlaceReturnsTheVendorsJudgement(): void
    {
        $judgement = new VerdictStepCall([]);
        $vendor = self::createStub(Vendor::class);
        $vendor->method('verdictStep')->willReturn($judgement);

        $result = $this->vendor($vendor)->verdictStep('intakt', new VerdictStepRequest('Add a cart.', [], new UuidV7(), new Paths()));

        self::assertSame($judgement, $result);
    }

    public function testWhetherTheProjectMapsAModelToATierIsTheWrappedVendorsAnswerForThatTier(): void
    {
        $vendor = self::createStub(Vendor::class);
        $vendor->method('mapsAModelTo')->willReturnMap([['intakt', Tier::Strong, true], ['intakt', Tier::Light, false]]);

        $limited = $this->vendor($vendor);

        self::assertSame([true, false], [$limited->mapsAModelTo('intakt', Tier::Strong), $limited->mapsAModelTo('intakt', Tier::Light)]);
    }

    public function testARateLimitWhileAnotherAccountOfTheVendorIsFreeMovesTheReviewThereAtOnce(): void
    {
        $limited = new ProviderRateLimited(300, new RuntimeException('429'));

        $out = $this->failureOf($this->vendor($this->failing($limited), $this->waiting(0)));

        self::assertInstanceOf(VendorAccountOut::class, $out);
        self::assertSame($limited, $out->getPrevious());
    }

    public function testARateLimitedJudgementWhileAnotherAccountOfTheVendorIsFreeMovesThereAtOnce(): void
    {
        $vendor = self::createStub(Vendor::class);
        $vendor->method('verdictStep')->willThrowException(new ProviderRateLimited(300, new RuntimeException('429')));

        $this->expectException(VendorAccountOut::class);

        $this->vendor($vendor, $this->waiting(0))->verdictStep('intakt', new VerdictStepRequest('Add a cart.', [], new UuidV7(), new Paths()));
    }

    public function testARateLimitWhileEveryAccountOfTheVendorCoolsDownWaitsUntilTheFirstIsFree(): void
    {
        $out = $this->failureOf($this->vendor($this->failing(new ProviderRateLimited(300, new RuntimeException('429'))), $this->waiting(45)));

        self::assertInstanceOf(ProviderRateLimited::class, $out);
        self::assertSame(45, $out->retryAfterSeconds);
    }

    public function testARateLimitCarryingTheFailoversWaitWaitsThatLongEvenWhenTheModelReadsFree(): void
    {
        $limited = new ProviderRateLimited(300, new EveryAccountCoolingDown(Provider::OpenAiCompatible, 42));

        $out = $this->failureOf($this->vendor($this->failing($limited), $this->waiting(0)));

        self::assertInstanceOf(ProviderRateLimited::class, $out);
        self::assertSame(42, $out->retryAfterSeconds);
    }

    public function testATransientFailureWhileAnotherAccountOfTheVendorIsFreeMovesTheReviewThereAtOnce(): void
    {
        $out = $this->failureOf($this->vendor($this->failing(new ProviderFailedTransiently(new RuntimeException('503'))), $this->waiting(0)));

        self::assertInstanceOf(VendorAccountOut::class, $out);
    }

    public function testATransientFailureWhileEveryAccountOfTheVendorCoolsDownWaitsUntilTheFirstIsFree(): void
    {
        $failed = new ProviderFailedTransiently(new RuntimeException('503'));

        $out = $this->failureOf($this->vendor($this->failing($failed), $this->waiting(45)));

        self::assertInstanceOf(ProviderRateLimited::class, $out);
        self::assertSame(45, $out->retryAfterSeconds);
        self::assertSame($failed, $out->getPrevious());
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function failuresOfAStartedCall(): iterable
    {
        yield 'a rate limit' => [new ProviderRateLimited(300, new RuntimeException('429'))];
        yield 'a transient failure' => [new ProviderFailedTransiently(new RuntimeException('503'))];
    }

    #[DataProvider('failuresOfAStartedCall')]
    public function testARetryWhoseAccountFailsWaitsForItWhileTheAccountItLeavesOutIsFree(Throwable $failure): void
    {
        $vendor = $this->onTwoAccountsWhoseSecondFails($failure);

        $out = $this->failureOf($vendor, new AccountChoice('anthropic.first'));

        self::assertInstanceOf(ProviderRateLimited::class, $out);
        self::assertSame(120, $out->retryAfterSeconds);
        self::assertSame($failure, $out->getPrevious());
    }

    #[DataProvider('failuresOfAStartedCall')]
    public function testACallThatLeavesNoAccountOutMovesFromTheFailedAccountToTheFreeOne(Throwable $failure): void
    {
        $vendor = $this->onTwoAccountsWhoseSecondFails($failure);

        $out = $this->failureOf($vendor, new AccountChoice());

        self::assertInstanceOf(VendorAccountOut::class, $out);
    }

    public function testAnotherFailureIsNeverAMoveToAnotherAccount(): void
    {
        $failure = new RuntimeException('bad request');

        self::assertSame($failure, $this->failureOf($this->vendor($this->failing($failure), $this->waiting(0))));
    }

    public function testALimitWhileEveryAccountIsOutStartsAgainAtOnceWhenTheTierHasSubstitutes(): void
    {
        $limited = new ProviderRateLimited(300, new RuntimeException('429'));

        $out = $this->failureOf($this->vendor($this->failing($limited), $this->waiting(45), $this->tierWithSubstitutes()));

        self::assertInstanceOf(VendorAccountOut::class, $out);
    }

    // Tier selection reads the stores, so only a stored wait can be left to it.
    public function testAWaitNoStoreHoldsIsWaitedForEvenWhenTheTierHasSubstitutes(): void
    {
        $unstored = new ProviderRateLimited(120, EveryAccountCoolingDown::inNoStore(Provider::OpenAiCompatible, 120));
        $stored = new ProviderRateLimited(120, new EveryAccountCoolingDown(Provider::OpenAiCompatible, 120));

        $waits = $this->failureOf($this->vendor($this->failing($unstored), $this->waiting(0), $this->tierWithSubstitutes()));
        $moves = $this->failureOf($this->vendor($this->failing($stored), $this->waiting(0), $this->tierWithSubstitutes()));

        self::assertInstanceOf(ProviderRateLimited::class, $waits);
        self::assertSame(120, $waits->retryAfterSeconds);
        self::assertInstanceOf(VendorAccountOut::class, $moves);
    }

    public function testARejectedKeyWithNoOtherAccountOrSubstituteIsTheReviewersFailure(): void
    {
        $rejected = new ProviderRejectedTheKey(new RuntimeException('401'));

        self::assertSame($rejected, $this->failureOf($this->vendor($this->failing($rejected), $this->waiting(45))));
    }

    public function testARejectedKeyWhileAnotherAccountIsFreeMovesTheReviewThereAtOnce(): void
    {
        $rejected = new ProviderRejectedTheKey(new KeyRejected(new Account(Provider::Anthropic, 'first')));

        $out = $this->failureOf($this->vendor($this->failing($rejected), $this->waiting(0)));

        self::assertInstanceOf(VendorAccountOut::class, $out);
    }

    public function testARejectedKeyOnAProviderWithoutAnAccountsListEndsTheReviewer(): void
    {
        $rejected = new ProviderRejectedTheKey(new RuntimeException('401'));

        self::assertSame($rejected, $this->failureOf($this->vendor($this->failing($rejected), $this->waiting(0))));
    }

    public function testARejectedKeyOnEveryAccountEndsTheReviewerEvenWhileTheCooldownsReportAFreeOne(): void
    {
        $rejected = new ProviderRejectedTheKey(new EveryKeyRejected(Provider::Anthropic));

        self::assertSame($rejected, $this->failureOf($this->vendor($this->failing($rejected), $this->waiting(0))));
    }

    public function testARejectedKeyWithASubstituteStartsAgainAtOnce(): void
    {
        $rejected = new ProviderRejectedTheKey(new RuntimeException('401'));

        $out = $this->failureOf($this->vendor($this->failing($rejected), $this->waiting(45), $this->tierWithSubstitutes()));

        self::assertInstanceOf(VendorAccountOut::class, $out);
    }

    public function testAFailureOfASubstituteWhileTheTiersOwnProviderIsDisabledStartsAgainAtOnce(): void
    {
        $resolver = self::createStub(TierResolver::class);
        $resolver->method('resolve')->willThrowException(new TierProviderDisabled('intakt', Tier::Standard, 'disabled'));
        $resolver->method('hasSubstitutes')->willReturn(true);

        $limited = $this->failureOf($this->vendor($this->failing(new ProviderRateLimited(300, new RuntimeException('429'))), $this->waiting(45), $resolver));
        $rejected = $this->failureOf($this->vendor($this->failing(new ProviderRejectedTheKey(new RuntimeException('401'))), $this->waiting(45), $resolver));

        self::assertInstanceOf(VendorAccountOut::class, $limited);
        self::assertInstanceOf(VendorAccountOut::class, $rejected);
    }

    private function failing(Throwable $failure): Vendor
    {
        $vendor = self::createStub(Vendor::class);
        $vendor->method('review')->willThrowException($failure);

        return $vendor;
    }

    // Over the real tier selection and account failover, because which accounts a wait is read over is decided there. The second account cools down for 120 seconds as its call fails.
    private function onTwoAccountsWhoseSecondFails(Throwable $failure): AccountLimitedVendor
    {
        $clock = new MockClock('2026-12-28T12:00:00+00:00');
        $windows = new AccountWindowsOnAClock($clock, [Provider::Anthropic->value => ['first', 'second']]);
        $platform = MockPlatformFactory::createPlatform('reviewed');
        $accounts = new AccountFailoverPlatform(Provider::Anthropic, ['first' => $platform, 'second' => $platform], $windows, $clock, new NullLogger(), new NoPinnedProviderCooldowns(), new OwnersOrderRanking(), new PicksInMemory());
        $tiers = new TierPlatform($this->tier(), new ServiceLocator([Provider::Anthropic->value => static fn (): PlatformInterface => $accounts]), $windows, new NullLogger(), $clock);
        $vendor = self::createStub(Vendor::class);
        $vendor->method('review')->willReturnCallback(static function () use ($windows, $failure): never {
            $windows->coolDown(new Account(Provider::Anthropic, 'second'), 120);

            throw $failure;
        });

        return $this->vendor($vendor, $tiers);
    }

    private function vendor(Vendor $vendor, ?TierInvoker $tiers = null, ?TierResolver $resolver = null): AccountLimitedVendor
    {
        return new AccountLimitedVendor($vendor, $resolver ?? $this->tier(), $tiers ?? $this->waiting(0));
    }

    private function waiting(int $seconds): TierInvoker
    {
        $tiers = self::createStub(TierInvoker::class);
        $tiers->method('secondsUntilFree')->willReturn($seconds);

        return $tiers;
    }

    private function failureOf(AccountLimitedVendor $vendor, ?AccountChoice $accounts = null): Throwable
    {
        try {
            $_ = $vendor->review('intakt', Tier::Standard, $this->request($accounts));
        } catch (Throwable $failure) {
            return $failure;
        }

        self::fail('The review was expected to fail.');
    }

    private function tier(): TierResolver
    {
        $resolver = self::createStub(TierResolver::class);
        $resolver->method('resolve')->willReturn(new ResolvedModel(Provider::Anthropic, 'claude-test'));

        return $resolver;
    }

    private function tierWithSubstitutes(): TierResolver
    {
        $resolver = self::createStub(TierResolver::class);
        $resolver->method('resolve')->willReturn(new ResolvedModel(Provider::Anthropic, 'claude-test'));
        $resolver->method('hasSubstitutes')->willReturn(true);

        return $resolver;
    }

    private function request(?AccountChoice $accounts = null): ReviewRequest
    {
        return new ReviewRequest(new Checkout(sys_get_temp_dir()), new ReviewBrief(new ChangeUnderReview('alpha', 'Review the change.', 'diff --git a/a b/a'), [], 1), new ReviewerConversation('You review for correctness.', new UuidV7()), accounts: $accounts);
    }
}
