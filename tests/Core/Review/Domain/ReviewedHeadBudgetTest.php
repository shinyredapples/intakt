<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Domain;

use Intakt\Core\Review\Contract\BudgetOutcome;
use Intakt\Core\Review\Contract\DecidedFinding;
use Intakt\Core\Review\Contract\DecidedFindings;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingKind;
use Intakt\Core\Review\Contract\FindingTag;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Mark;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Domain\ReviewedHeadBudget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewedHeadBudget::class)]
#[UsesClass(Finding::class)]
#[UsesClass(DecidedFindings::class)]
#[UsesClass(Evidence::class)]
final class ReviewedHeadBudgetTest extends TestCase
{
    public function testAnUntaggedRejectionOnTheSecondReviewedHeadHasHeadsLeft(): void
    {
        self::assertNull($this->outcomeAt(2, $this->finding('F1', Severity::P1)));
    }

    public function testAnUntaggedP1OnTheThirdReviewedHeadMerges(): void
    {
        self::assertSame(BudgetOutcome::Merge, $this->outcomeAt(3, $this->finding('F1', Severity::P1)));
    }

    public function testAnUntaggedP1WithEvidenceOnTheThirdReviewedHeadStillMerges(): void
    {
        self::assertSame(BudgetOutcome::Merge, $this->outcomeAt(3, $this->demonstrated($this->finding('F1', Severity::P1))));
    }

    public function testAP2OnlyRejectionOnTheThirdReviewedHeadMerges(): void
    {
        self::assertSame(BudgetOutcome::Merge, $this->outcomeAt(3, $this->finding('F1', Severity::P2)));
    }

    public function testAnOpenTaggedP2LetsTheThirdAndFourthReviewedHeadsContinue(): void
    {
        $tagged = $this->finding('F1', Severity::P2, [FindingTag::Concurrency]);

        self::assertSame([null, null], [$this->outcomeAt(3, $tagged), $this->outcomeAt(4, $tagged)]);
    }

    public function testAnOpenTaggedP2OnTheFifthReviewedHeadMerges(): void
    {
        self::assertSame(BudgetOutcome::Merge, $this->outcomeAt(5, $this->finding('F1', Severity::P2, [FindingTag::DataLoss])));
    }

    public function testATaggedFollowUpTheVerdictStepDeferredStillExtendsTheBudget(): void
    {
        $p1 = $this->finding('F1', Severity::P1);
        $deferred = $this->finding('F2', Severity::P3, [FindingTag::Security]);
        $judged = DecidedFindings::of(new VerdictStepCall([new DecidedFinding('F1', Mark::Act), new DecidedFinding('F2', Mark::Defer)]), [$p1, $deferred]);

        self::assertNull(new ReviewedHeadBudget()->outcomeOfRejection(3, $judged));
    }

    public function testATaggedP3TheVerdictStepRejectedDoesNotExtendTheBudget(): void
    {
        $p1 = $this->finding('F1', Severity::P1);
        $rejected = $this->finding('F2', Severity::P3, [FindingTag::Security]);
        $judged = DecidedFindings::of(new VerdictStepCall([new DecidedFinding('F1', Mark::Act), new DecidedFinding('F2', Mark::Reject)]), [$p1, $rejected]);

        self::assertSame(BudgetOutcome::Merge, new ReviewedHeadBudget()->outcomeOfRejection(3, $judged));
    }

    public function testATaggedP3WithoutAMarkDoesNotExtendTheBudget(): void
    {
        $p1 = $this->finding('F1', Severity::P1);
        $unmarked = $this->finding('F2', Severity::P3, [FindingTag::Security]);
        $judged = DecidedFindings::of(new VerdictStepCall([new DecidedFinding('F1', Mark::Act)]), [$p1, $unmarked]);

        self::assertSame(BudgetOutcome::Merge, new ReviewedHeadBudget()->outcomeOfRejection(3, $judged));
    }

    public function testATaggedP1WithAReproducingInputOnTheFifthReviewedHeadGoesToTheMaintainer(): void
    {
        self::assertSame(BudgetOutcome::HandOver, $this->outcomeAt(5, $this->demonstrated($this->finding('F1', Severity::P1, [FindingTag::Security]))));
    }

    public function testATaggedP1WithAReproducingInputOnTheFourthReviewedHeadContinues(): void
    {
        self::assertNull($this->outcomeAt(4, $this->demonstrated($this->finding('F1', Severity::P1, [FindingTag::Security]))));
    }

    public function testATaggedP1WithAReproducingInputPastTheBudgetStillGoesToTheMaintainer(): void
    {
        self::assertSame(BudgetOutcome::HandOver, $this->outcomeAt(6, $this->demonstrated($this->finding('F1', Severity::P1, [FindingTag::Concurrency]))));
    }

    public function testATaggedP1WithoutEvidenceOnTheFifthReviewedHeadMerges(): void
    {
        self::assertSame(BudgetOutcome::Merge, $this->outcomeAt(5, $this->finding('F1', Severity::P1, [FindingTag::Security])));
    }

    public function testASecurityKindCountsAsTheTagOfAP1WithEvidence(): void
    {
        $finding = new Finding('F1', Severity::P1, 'src/A.php', 1, null, 'Broken.', FixableBy::Developer, false, 'A requirement of the task.', $this->probe(), kind: FindingKind::Security);

        self::assertSame(BudgetOutcome::HandOver, $this->outcomeAt(5, $finding));
    }

    public function testATagOnOneP1AndEvidenceOnAnotherMerge(): void
    {
        $tagged = $this->finding('F1', Severity::P1, [FindingTag::Security]);
        $evidenced = $this->demonstrated($this->finding('F2', Severity::P1));

        self::assertSame(BudgetOutcome::Merge, $this->outcomeAt(5, $tagged, $evidenced));
    }

    public function testATaggedP2WithEvidenceBesideAnUntaggedP1OnTheFifthReviewedHeadMerges(): void
    {
        $p1 = $this->finding('F1', Severity::P1);
        $p2 = $this->demonstrated($this->finding('F2', Severity::P2, [FindingTag::DataLoss]));

        self::assertSame(BudgetOutcome::Merge, $this->outcomeAt(5, $p1, $p2));
    }

    public function testATaggedP1WhoseProbePrintedNothingOnTheFifthReviewedHeadMerges(): void
    {
        self::assertSame(BudgetOutcome::Merge, $this->outcomeAt(5, $this->demonstrated($this->finding('F1', Severity::P1, [FindingTag::Concurrency]), new Evidence('tests/OrderTest.php', ''))));
    }

    public function testATaggedP1WhoseProbePrintedOnlyBlanksOnTheFifthReviewedHeadMerges(): void
    {
        self::assertSame(BudgetOutcome::Merge, $this->outcomeAt(5, $this->demonstrated($this->finding('F1', Severity::P1, [FindingTag::Concurrency]), new Evidence('tests/OrderTest.php', " \n\t"))));
    }

    public function testATaggedP1WithABlankProbeFileOnTheFifthReviewedHeadMerges(): void
    {
        self::assertSame(BudgetOutcome::Merge, $this->outcomeAt(5, $this->demonstrated($this->finding('F1', Severity::P1, [FindingTag::Concurrency]), new Evidence(' ', 'FAILURES! Tests: 1, Failures: 1.'))));
    }

    public function testATaggedP1WithOneLineOfProbeOutputOnTheFifthReviewedHeadGoesToTheMaintainer(): void
    {
        self::assertSame(BudgetOutcome::HandOver, $this->outcomeAt(5, $this->demonstrated($this->finding('F1', Severity::P1, [FindingTag::Concurrency]), new Evidence('tests/OrderTest.php', 'x'))));
    }

    /**
     * @param list<FindingTag> $tags
     */
    private function finding(string $id, Severity $severity, array $tags = []): Finding
    {
        return new Finding(
            $id,
            $severity,
            'src/A.php',
            1,
            null,
            'Broken.',
            FixableBy::Developer,
            false,
            'A requirement of the task.',
            null,
            kind: FindingKind::Logic,
            tags: $tags,
        );
    }

    private function outcomeAt(int $reviewedHead, Finding ...$findings): ?BudgetOutcome
    {
        $acted = array_values($findings);
        $judged = DecidedFindings::of(new VerdictStepCall(array_map(static fn (Finding $finding): DecidedFinding => new DecidedFinding($finding->id, Mark::Act), $acted)), $acted);

        return new ReviewedHeadBudget()->outcomeOfRejection($reviewedHead, $judged);
    }

    private function demonstrated(Finding $finding, ?Evidence $evidence = null): Finding
    {
        return new Finding(
            $finding->id,
            $finding->severity,
            $finding->file,
            $finding->line,
            null,
            $finding->text,
            FixableBy::Developer,
            false,
            $finding->requirement,
            $evidence ?? $this->probe(),
            kind: $finding->kind,
            tags: $finding->tags,
        );
    }

    private function probe(): Evidence
    {
        return new Evidence('tests/ProbeTest.php', 'FAILURES! Tests: 1, Assertions: 1, Failures: 1.');
    }
}
