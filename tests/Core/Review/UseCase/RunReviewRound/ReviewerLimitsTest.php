<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerEnd;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLimits;
use Intakt\Plugin\Vendor\Contract\NoProviderLeft;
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

        self::assertSame(ReviewerEnd::Blocked, new ReviewerLimits()->endOf('sample', $limited));
    }

    public function testACoolingDownCauseWithTheLimitMarkIsReadAsLimited(): void
    {
        $limited = new ProviderRateLimited(60, EveryAccountCoolingDown::rateLimited(Provider::Anthropic, 60));

        self::assertSame(ReviewerEnd::Failed, new ReviewerLimits()->endOf('sample', $limited));
    }

    public function testAFailureWithoutAnyKnownCauseIsReadAsAnOutage(): void
    {
        self::assertSame(ReviewerEnd::Blocked, new ReviewerLimits()->endOf('sample', new ProviderRateLimited(60, new RuntimeException('429'))));
    }

    public function testARealProjectIsRetriedAfterALimitAndBlockedWithoutAProvider(): void
    {
        $limits = new ReviewerLimits();
        $cause = EveryAccountCoolingDown::rateLimited(Provider::Anthropic, 60);

        self::assertSame(ReviewerEnd::Retry, $limits->endOf('alpha', new ProviderRateLimited(60, $cause)));
        self::assertSame(ReviewerEnd::Blocked, $limits->endOf('alpha', new NoProviderLeft('out', $cause)));
    }
}
