<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLimits;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ReviewerLimits::class)]
final class ReviewerLimitsTest extends TestCase
{
    public function testACoolingDownCauseWithoutTheLimitMarkIsReadAsAnOutage(): void
    {
        $limited = new ProviderRateLimited(60, new EveryAccountCoolingDown(Provider::Anthropic, 60));

        self::assertFalse(new ReviewerLimits()->isEveryProviderLimited($limited));
    }

    public function testACoolingDownCauseWithTheLimitMarkIsReadAsLimited(): void
    {
        $limited = new ProviderRateLimited(60, EveryAccountCoolingDown::rateLimited(Provider::Anthropic, 60));

        self::assertTrue(new ReviewerLimits()->isEveryProviderLimited($limited));
    }

    public function testAFailureWithoutAnyKnownCauseIsReadAsAnOutage(): void
    {
        self::assertFalse(new ReviewerLimits()->isEveryProviderLimited(new ProviderRateLimited(60, new RuntimeException('429'))));
    }

    public function testOnlyTheSampleProjectFailsFast(): void
    {
        $limits = new ReviewerLimits();

        self::assertTrue($limits->failsFastFor('sample'));
        self::assertFalse($limits->failsFastFor('alpha'));
    }
}
