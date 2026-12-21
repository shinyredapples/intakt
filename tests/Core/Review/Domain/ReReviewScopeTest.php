<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Domain;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\ScopedReReview;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\ReReviewScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReReviewScope::class)]
#[UsesClass(ScopedReReview::class)]
#[UsesClass(Verdict::class)]
final class ReReviewScopeTest extends TestCase
{
    private const string WHOLE = "diff --git a/src/A.php b/src/A.php\n+one\n+two\n+three\n";

    private const string DELTA = "diff --git a/src/A.php b/src/A.php\n+three\n";

    public function testAReviewerWithoutAnEarlierReviewIsShownTheWholeDiff(): void
    {
        $scope = ReReviewScope::whole(self::WHOLE);

        self::assertSame(self::WHOLE, $scope->diff);
        self::assertNull($scope->since);
    }

    public function testADeltaShorterThanTheWholeDiffIsShownWithTheEarlierReview(): void
    {
        $since = $this->since();

        $scope = ReReviewScope::of(self::WHOLE, self::DELTA, $since);

        self::assertSame(self::DELTA, $scope->diff);
        self::assertSame($since, $scope->since);
    }

    public function testADeltaThatCouldNotBeMadeFallsBackToTheWholeDiff(): void
    {
        $scope = ReReviewScope::of(self::WHOLE, null, $this->since());

        self::assertSame(self::WHOLE, $scope->diff);
        self::assertNull($scope->since);
    }

    public function testAnEmptyDeltaFallsBackToTheWholeDiff(): void
    {
        $scope = ReReviewScope::of(self::WHOLE, "\n", $this->since());

        self::assertSame(self::WHOLE, $scope->diff);
        self::assertNull($scope->since);
    }

    public function testADeltaAsLongAsTheWholeDiffFallsBackToTheWholeDiff(): void
    {
        $scope = ReReviewScope::of(self::WHOLE, str_repeat('x', strlen(self::WHOLE)), $this->since());

        self::assertSame(self::WHOLE, $scope->diff);
        self::assertNull($scope->since);
    }

    public function testADeltaOneByteShorterThanTheWholeDiffIsShown(): void
    {
        $delta = str_repeat('x', strlen(self::WHOLE) - 1);

        self::assertSame($delta, ReReviewScope::of(self::WHOLE, $delta, $this->since())->diff);
    }

    private function since(): ScopedReReview
    {
        return new ScopedReReview(str_repeat('a', 40), new Verdict(Decision::Approve, [], [], []));
    }
}
