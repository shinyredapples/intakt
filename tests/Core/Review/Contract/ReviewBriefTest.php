<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\ProtectedClass;
use Intakt\Core\Review\Contract\ProtectedPart;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ScopedReReview;
use Intakt\Core\Review\Contract\Verdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewBrief::class)]
final class ReviewBriefTest extends TestCase
{
    /**
     * @return iterable<string, array{ProtectedPart, int, ProtectedClass, ?ProtectedClass}>
     */
    public static function classesBesideADiff(): iterable
    {
        $unreadable = new ProtectedPart(ProtectedChanges::unreadable('no mirror'));
        $paths = new ProtectedPart(ProtectedChanges::touching(new Paths('rules/style.txt')));
        $shown = new ProtectedPart(ProtectedChanges::unreadable('no mirror'), "diff --git a/a b/a\n");
        $ceiling = PromptCut::CEILING_BYTES;

        yield 'unreadable paths, a whole diff at the ceiling' => [$unreadable, $ceiling, ProtectedClass::Neutral, ProtectedClass::Neutral];
        yield 'unreadable paths, neutral on a cut diff' => [$unreadable, $ceiling + 1, ProtectedClass::Neutral, null];
        yield 'unreadable paths, tightens on a cut diff' => [$unreadable, $ceiling + 1, ProtectedClass::Tightens, null];
        yield 'unreadable paths, loosens on a cut diff' => [$unreadable, $ceiling + 1, ProtectedClass::Loosens, ProtectedClass::Loosens];
        yield 'the paths alone beside a cut diff' => [$paths, $ceiling + 1, ProtectedClass::Neutral, null];
        yield 'a part of its own beside a cut diff' => [$shown, $ceiling + 1, ProtectedClass::Neutral, ProtectedClass::Neutral];
    }

    #[DataProvider('classesBesideADiff')]
    public function testAReassuringClassCountsOnlyWhenTheReviewerSawTheProtectedChanges(ProtectedPart $part, int $bytes, ProtectedClass $given, ?ProtectedClass $counted): void
    {
        self::assertSame($counted, $this->countedClassOf($given, $part, str_repeat('x', $bytes)));
    }

    public function testAReassuringClassOfADeltaWithoutTheUnreadablePartDoesNotCount(): void
    {
        $since = new ScopedReReview(str_repeat('a', 40), $this->classed(ProtectedClass::Neutral));

        self::assertNull($this->countedClassOf(ProtectedClass::Neutral, new ProtectedPart(ProtectedChanges::unreadable('no mirror')), 'x', $since));
    }

    private function countedClassOf(ProtectedClass $class, ProtectedPart $part, string $diff, ?ScopedReReview $since = null): ?ProtectedClass
    {
        $brief = new ReviewBrief(new ChangeUnderReview('alpha', 'Task.', $diff), [], 1, since: $since, protected: $part);

        return $brief->countingOnlyAClassOfWhatItShows($this->classed($class), new PromptCut(new Fence()))->protected;
    }

    private function classed(ProtectedClass $class): Verdict
    {
        return new Verdict(
            Decision::Approve,
            [],
            [],
            [],
            protected: $class,
            protected_reason: 'Why.',
        );
    }
}
