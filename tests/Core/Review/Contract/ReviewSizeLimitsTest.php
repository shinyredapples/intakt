<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Review\Contract\ProjectSizeLimit;
use Intakt\Core\Review\Contract\ReviewSizeLimit;
use Intakt\Core\Review\Contract\ReviewSizeLimits;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewSizeLimits::class)]
#[CoversClass(ProjectSizeLimit::class)]
#[CoversClass(ReviewSizeLimit::class)]
final class ReviewSizeLimitsTest extends TestCase
{
    public function testTheConfiguredLimitOfAProjectIsReadAsATypedValue(): void
    {
        $limit = new ReviewSizeLimits([new ProjectSizeLimit('alpha', new ReviewSizeLimit(350000))])->for('alpha');

        self::assertSame(350000, $limit->characters);
    }

    public function testAProjectMissingFromTheListReadsTheDefaultLimit(): void
    {
        $limits = new ReviewSizeLimits([new ProjectSizeLimit('alpha', new ReviewSizeLimit(350000))]);

        self::assertSame(200000, $limits->for('beta')->characters);
    }

    public function testAnEmptyListReadsTheDefaultLimit(): void
    {
        self::assertSame(200000, new ReviewSizeLimits([])->for('beta')->characters);
    }

    public function testAProjectNamedWithDigitsOnlyReadsItsOwnLimit(): void
    {
        $limits = new ReviewSizeLimits([new ProjectSizeLimit('2024', new ReviewSizeLimit(41))]);

        self::assertSame(41, $limits->for('2024')->characters);
        self::assertSame(200000, $limits->for('02024')->characters);
    }

    public function testALimitBelowOneCharacterIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ReviewSizeLimit(0);
    }
}
