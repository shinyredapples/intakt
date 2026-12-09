<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use Intakt\Core\Lanes\Domain\ReviewCycleLimit;
use Intakt\Core\Lanes\Domain\ReviewCycleLimitMustBePositive;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewCycleLimit::class)]
#[CoversClass(ReviewCycleLimitMustBePositive::class)]
final class ReviewCycleLimitTest extends TestCase
{
    public function testAChangeWithAsManyCompletedCyclesAsTheLimitHasRunOut(): void
    {
        self::assertTrue(new ReviewCycleLimit(3)->hasRunOutAfter(3));
    }

    public function testAChangeWithMoreCompletedCyclesThanTheLimitHasRunOut(): void
    {
        self::assertTrue(new ReviewCycleLimit(3)->hasRunOutAfter(4));
    }

    public function testAChangeOneCycleBelowTheLimitHasACycleLeft(): void
    {
        self::assertFalse(new ReviewCycleLimit(3)->hasRunOutAfter(2));
    }

    public function testALimitOfOneCycleIsAccepted(): void
    {
        self::assertSame(1, new ReviewCycleLimit(1)->cycles);
    }

    public function testALimitOfZeroCyclesIsRefused(): void
    {
        $this->expectExceptionObject(ReviewCycleLimitMustBePositive::given(0));

        new ReviewCycleLimit(0);
    }
}
