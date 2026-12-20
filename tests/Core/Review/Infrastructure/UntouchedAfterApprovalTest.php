<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ScopedReReview;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Infrastructure\DiffAddedLines;
use Intakt\Core\Review\Infrastructure\DiffPaths;
use Intakt\Core\Review\Infrastructure\UntouchedAfterApproval;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(UntouchedAfterApproval::class)]
#[UsesClass(DiffAddedLines::class)]
#[UsesClass(DiffPaths::class)]
#[UsesClass(ReviewBrief::class)]
#[UsesClass(ChangeUnderReview::class)]
#[UsesClass(ScopedReReview::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(Finding::class)]
final class UntouchedAfterApprovalTest extends TestCase
{
    // One hunk of src/Cart.php that adds line 11 between the context lines 10 and 12, because each case puts its finding on an added line, beside it or elsewhere.
    private const string DELTA = "diff --git a/src/Cart.php b/src/Cart.php\n--- a/src/Cart.php\n+++ b/src/Cart.php\n@@ -10,2 +10,3 @@\n context\n+added\n context\n";

    public function testANewP2OnCodeTheDeltaLeavesUntouchedAfterTheReviewersApprovalCountsAsAP3(): void
    {
        $counted = $this->countedAfter(Decision::Approve, $this->finding(Severity::P2, 'src/Shelf.php', 3));

        self::assertSame(Severity::P3, $counted->severity);
    }

    public function testANewP2OnAnUntouchedLineOfAChangedFileAfterApprovalCountsAsAP3(): void
    {
        $counted = $this->countedAfter(Decision::Approve, $this->finding(Severity::P2, 'src/Cart.php', 40));

        self::assertSame(Severity::P3, $counted->severity);
    }

    public function testANewP2OnALineTheDeltaAddsKeepsItsSeverity(): void
    {
        $counted = $this->countedAfter(Decision::Approve, $this->finding(Severity::P2, 'src/Cart.php', 11));

        self::assertSame(Severity::P2, $counted->severity);
    }

    public function testANewP2OnTheContextLineBeforeAnAddedLineAfterApprovalCountsAsAP3(): void
    {
        $counted = $this->countedAfter(Decision::Approve, $this->finding(Severity::P2, 'src/Cart.php', 10));

        self::assertSame(Severity::P3, $counted->severity);
    }

    public function testANewP2OnTheContextLineAfterAnAddedLineAfterApprovalCountsAsAP3(): void
    {
        $counted = $this->countedAfter(Decision::Approve, $this->finding(Severity::P2, 'src/Cart.php', 12));

        self::assertSame(Severity::P3, $counted->severity);
    }

    public function testAP1OnUntouchedCodeAfterApprovalStillReopensIt(): void
    {
        $counted = $this->countedAfter(Decision::Approve, $this->finding(Severity::P1, 'src/Shelf.php', 3));

        self::assertSame(Severity::P1, $counted->severity);
    }

    public function testAP2OnUntouchedCodeAfterTheReviewersChangesVerdictKeepsItsSeverity(): void
    {
        $counted = $this->countedAfter(Decision::Changes, $this->finding(Severity::P2, 'src/Shelf.php', 3));

        self::assertSame(Severity::P2, $counted->severity);
    }

    public function testARepeatedOpenP2KeepsItsSeverityAfterApproval(): void
    {
        $counted = $this->countedAfter(Decision::Approve, new Finding('F1', Severity::P2, 'src/Shelf.php', 3, null, 'The total ignores the discount.', FixableBy::Developer, true, 'Storytelling', null));

        self::assertSame(Severity::P2, $counted->severity);
    }

    public function testAP2ThatNamesNoLineKeepsItsSeverityAfterApproval(): void
    {
        $counted = $this->countedAfter(Decision::Approve, $this->finding(Severity::P2, null, null));

        self::assertSame(Severity::P2, $counted->severity);
    }

    public function testAReviewShownTheWholeDiffKeepsEverySeverity(): void
    {
        $brief = new ReviewBrief(new ChangeUnderReview('alpha', 'task', self::DELTA), [], 2);
        $verdict = new Verdict(Decision::Changes, [$this->finding(Severity::P2, 'src/Shelf.php', 3)], [], []);

        self::assertSame(Severity::P2, new UntouchedAfterApproval()->applyTo($brief, $verdict)->findings[0]->severity);
    }

    private function finding(Severity $severity, ?string $file, ?int $line): Finding
    {
        return new Finding('F1', $severity, $file, $line, null, 'The total ignores the discount.', FixableBy::Developer, false, 'Storytelling', null);
    }

    private function countedAfter(Decision $earlier, Finding $finding): Finding
    {
        $since = new ScopedReReview('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', new Verdict($earlier, [], [], []));
        $brief = new ReviewBrief(new ChangeUnderReview('alpha', 'task', self::DELTA), [], 2, since: $since);

        return new UntouchedAfterApproval()->applyTo($brief, new Verdict(Decision::Changes, [$finding], [], []))->findings[0];
    }
}
