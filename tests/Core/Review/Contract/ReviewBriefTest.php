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
     * @return iterable<string, array{ReviewBrief, ProtectedClass, ?ProtectedClass}>
     */
    public static function classesOfAProtectedPart(): iterable
    {
        $unreadable = new ProtectedPart(ProtectedChanges::unreadable('no mirror'));
        $paths = new ProtectedPart(ProtectedChanges::touching(new Paths('rules/style.txt')));
        $shown = new ProtectedPart(ProtectedChanges::unreadable('no mirror'), "diff --git a/a b/a\n");
        $since = new ScopedReReview(str_repeat('a', 40), self::classed(ProtectedClass::Neutral));
        $cut = PromptCut::CEILING_BYTES + 1;

        yield 'unreadable paths, a whole diff at the ceiling' => [self::brief($unreadable, PromptCut::CEILING_BYTES), ProtectedClass::Neutral, ProtectedClass::Neutral];
        yield 'unreadable paths, neutral on a cut diff' => [self::brief($unreadable, $cut), ProtectedClass::Neutral, null];
        yield 'unreadable paths, tightens on a cut diff' => [self::brief($unreadable, $cut), ProtectedClass::Tightens, null];
        yield 'unreadable paths, loosens on a cut diff' => [self::brief($unreadable, $cut), ProtectedClass::Loosens, ProtectedClass::Loosens];
        yield 'unreadable paths beside a delta' => [self::brief($unreadable, 1, $since), ProtectedClass::Neutral, null];
        yield 'the paths alone beside a cut diff' => [self::brief($paths, $cut), ProtectedClass::Neutral, null];
        yield 'a diff of its own beside a cut diff' => [self::brief($shown, $cut), ProtectedClass::Neutral, ProtectedClass::Neutral];
    }

    #[DataProvider('classesOfAProtectedPart')]
    public function testAReassuringClassCountsOnlyWhenTheReviewerSawTheProtectedChanges(ReviewBrief $brief, ProtectedClass $given, ?ProtectedClass $counted): void
    {
        self::assertSame($counted, $brief->countingOnlyAClassOfWhatItShows(self::classed($given), new PromptCut(new Fence()))->protected);
    }

    private static function classed(ProtectedClass $class): Verdict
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

    private static function brief(ProtectedPart $part, int $bytes, ?ScopedReReview $since = null): ReviewBrief
    {
        return new ReviewBrief(
            new ChangeUnderReview('alpha', 'Task.', str_repeat('x', $bytes)),
            [],
            1,
            since: $since,
            protected: $part,
        );
    }
}
