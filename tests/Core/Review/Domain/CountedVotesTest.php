<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Domain;

use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\DecidedFinding;
use Intakt\Core\Review\Contract\DecidedFindings;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingIds;
use Intakt\Core\Review\Contract\FindingKind;
use Intakt\Core\Review\Contract\FindingTag;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Mark;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Domain\CountedVotes;
use Intakt\Core\Review\Domain\OnePerPlace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CountedVotes::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(Finding::class)]
#[UsesClass(FindingIds::class)]
#[UsesClass(DecidedFindings::class)]
#[UsesClass(OnePerPlace::class)]
final class CountedVotesTest extends TestCase
{
    private const string APPROVER = 'reviewer-a';
    private const string DISSENTER = 'reviewer-b';
    private const string WRITER = 'technical-writer';

    public function testAnApprovalBesideAP2OnlyRejectionOnTheSecondReviewedHeadCountsAsApprovalWithTheP2Open(): void
    {
        $p2 = $this->finding('F1', Severity::P2);

        $counted = $this->split(2, $this->changes($p2), [$p2, $this->finding('F2', Severity::P3)]);

        self::assertSame([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Approve], $counted->votes);
        self::assertSame(['F1'], [...$counted->openP2s]);
    }

    public function testAnApprovalBesideAProvenP3OnlyRejectionTheJudgeActsOnCountsAsApprovalWithNothingOpen(): void
    {
        $p3 = $this->finding('F1', Severity::P3);

        $counted = $this->split(2, $this->changes($p3), [$p3]);

        self::assertSame([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Approve], $counted->votes);
        self::assertSame([], [...$counted->openP2s]);
    }

    public function testAP2ReportedAfterAP3AtItsPlaceIsTheOpenEntry(): void
    {
        $p3 = $this->finding('F1', Severity::P3);
        $p2 = $this->finding('F2', Severity::P2);

        self::assertSame(['F2'], [...$this->split(2, $this->changes($p3, $p2), [$p3, $p2])->openP2s]);
    }

    public function testTwoP2sTheJudgeGaveOneCauseLeaveOneOpenEntry(): void
    {
        $first = $this->finding('F1', Severity::P2);
        $second = new Finding('F2', Severity::P2, 'src/A.php', 3, null, 'Broken too.', FixableBy::Developer, false, 'A requirement of the task.', null, kind: FindingKind::Logic);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes]);

        $judged = DecidedFindings::of(new VerdictStepCall([new DecidedFinding('F1', Mark::Act), new DecidedFinding('F2', Mark::Act, 'F1')]), [$first, $second]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->approval(), self::DISSENTER => $this->changes($first, $second)], $judged);

        self::assertSame(['F1'], [...$counted->openP2s]);
    }

    public function testTheSameSplitOnTheFirstReviewedHeadStillAsksForChanges(): void
    {
        $p2 = $this->finding('F1', Severity::P2);

        $counted = $this->split(1, $this->changes($p2), [$p2]);

        self::assertSame(Decision::Changes, $counted->votes[self::DISSENTER]);
        self::assertSame([], [...$counted->openP2s]);
    }

    public function testARejectionWithAP1StillAsksForChanges(): void
    {
        $p1 = $this->finding('F1', Severity::P1);

        $counted = $this->split(3, $this->changes($p1, $this->finding('F2', Severity::P2)), [$p1]);

        self::assertSame(Decision::Changes, $counted->votes[self::DISSENTER]);
    }

    /**
     * @return iterable<string, array{Finding}>
     */
    public static function taggedFindings(): iterable
    {
        foreach (FindingTag::cases() as $tag) {
            yield $tag->value => [new Finding(
                'F1',
                Severity::P2,
                'src/A.php',
                1,
                null,
                'Broken.',
                FixableBy::Developer,
                false,
                null,
                null,
                kind: FindingKind::Logic,
                tags: [$tag],
            )];
        }

        yield 'security kind' => [new Finding('F1', Severity::P2, 'src/A.php', 1, null, 'Broken.', FixableBy::Developer, false, null, null, kind: FindingKind::Security)];
    }

    #[DataProvider('taggedFindings')]
    public function testARejectionWithATaggedFindingStillAsksForChanges(Finding $tagged): void
    {
        $counted = $this->split(2, $this->changes($tagged), [$tagged]);

        self::assertSame(Decision::Changes, $counted->votes[self::DISSENTER]);
    }

    public function testATaggedP3OfTheRejectionStillAsksForChanges(): void
    {
        $p2 = $this->finding('F1', Severity::P2);
        $taggedP3 = new Finding('F2', Severity::P3, 'src/A.php', 2, null, 'Racy.', FixableBy::Developer, false, null, null, tags: [FindingTag::Concurrency]);

        $counted = $this->split(2, $this->changes($p2, $taggedP3), [$p2]);

        self::assertSame(Decision::Changes, $counted->votes[self::DISSENTER]);
    }

    public function testATagTheActListStillHoldsStopsTheSplitWhenTheRepeatLeftItOut(): void
    {
        $repeat = $this->finding('F1', Severity::P2);
        $stored = new Finding('F1', Severity::P2, 'src/A.php', 1, null, 'Broken.', FixableBy::Developer, true, null, null, tags: [FindingTag::DataLoss]);

        $counted = $this->split(2, $this->changes($repeat), [$stored]);

        self::assertSame(Decision::Changes, $counted->votes[self::DISSENTER]);
    }

    public function testAnUnprovenRejectionBesideAnApprovalDoesNotConverge(): void
    {
        $p2 = $this->finding('F1', Severity::P2);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->approval(), self::DISSENTER => new Verdict(Decision::Changes, [$p2], [], [])], $this->acted([$p2]));

        self::assertSame([Decision::Changes, []], [$counted->votes[self::DISSENTER], [...$counted->openP2s]]);
    }

    public function testAnUnprovenP3OnlyRejectionTheJudgeActsOnBesideAnApprovalDoesNotConverge(): void
    {
        $p3 = $this->finding('F1', Severity::P3);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->approval(), self::DISSENTER => new Verdict(Decision::Changes, [$p3], [], [])], $this->acted([$p3]));

        self::assertSame(Decision::Changes, $counted->votes[self::DISSENTER]);
    }

    public function testTwoRejectionsBesideAnApprovalDoNotConverge(): void
    {
        $p2 = $this->finding('F1', Severity::P2);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes, 'reviewer-c' => Decision::Changes]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->approval(), self::DISSENTER => $this->changes($p2), 'reviewer-c' => $this->changes($p2)], $this->acted([$p2]));

        self::assertSame(Decision::Changes, $counted->votes[self::DISSENTER]);
    }

    public function testARejectionBesideAReviewerWithoutAVerdictDoesNotConverge(): void
    {
        $p2 = $this->finding('F1', Severity::P2);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->approval(), self::DISSENTER => $this->changes($p2), 'reviewer-c' => null], $this->acted([$p2]));

        self::assertSame(Decision::Changes, $counted->votes[self::DISSENTER]);
    }

    public function testARejectionBesideP3ChangesTheJudgeCountedAsApprovalDoesNotConverge(): void
    {
        $p2 = $this->finding('F1', Severity::P2);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->changes($this->finding('F2', Severity::P3)), self::DISSENTER => $this->changes($p2)], $this->acted([$p2]));

        self::assertSame(Decision::Changes, $counted->votes[self::DISSENTER]);
    }

    public function testARejectionTheJudgeCountedAsBlockedDoesNotConverge(): void
    {
        $p2 = $this->finding('F1', Severity::P2);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Blocked]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->approval(), self::DISSENTER => $this->changes($p2)], $this->acted([$p2]));

        self::assertSame(Decision::Blocked, $counted->votes[self::DISSENTER]);
    }

    public function testTheTechnicalWritersRejectionIsLeftToTheQuorum(): void
    {
        $p2 = $this->finding('F1', Severity::P2);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Approve, self::WRITER => Decision::Changes], otherReviewers: [self::WRITER]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->approval(), self::DISSENTER => $this->approval()], $this->acted([$p2]));

        self::assertSame(Decision::Changes, $counted->votes[self::WRITER]);
        self::assertSame([], [...$counted->openP2s]);
    }

    /**
     * @return iterable<string, array{Decision}>
     */
    public static function writerVotesThatDoNotApprove(): iterable
    {
        yield 'blocked' => [Decision::Blocked];
        yield 'changes' => [Decision::Changes];
    }

    #[DataProvider('writerVotesThatDoNotApprove')]
    public function testADissentBesideATechnicalWriterThatDidNotApproveStaysChanges(Decision $writer): void
    {
        $p2 = $this->finding('F1', Severity::P2);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes, self::WRITER => $writer], otherReviewers: [self::WRITER]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->approval(), self::DISSENTER => $this->changes($p2)], $this->acted([$p2]));

        self::assertSame([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes, self::WRITER => $writer], $counted->votes);
        self::assertSame([], [...$counted->openP2s]);
    }

    public function testADissentBesideATechnicalWriterThatFailedBeforeItsVerdictStaysChanges(): void
    {
        $p2 = $this->finding('F1', Severity::P2);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes], otherReviewers: [self::WRITER]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->approval(), self::DISSENTER => $this->changes($p2)], $this->acted([$p2]));

        self::assertSame([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes], $counted->votes);
        self::assertSame([], [...$counted->openP2s]);
    }

    public function testADissentBesideATechnicalWriterThatApprovedCountsAsApproval(): void
    {
        $p2 = $this->finding('F1', Severity::P2);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes, self::WRITER => Decision::Approve], otherReviewers: [self::WRITER]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->approval(), self::DISSENTER => $this->changes($p2)], $this->acted([$p2]));

        self::assertSame(Decision::Approve, $counted->votes[self::DISSENTER]);
        self::assertSame(['F1'], [...$counted->openP2s]);
    }

    private function finding(string $id, Severity $severity): Finding
    {
        return new Finding($id, $severity, 'src/A.php', 1, null, 'Broken.', FixableBy::Developer, false, 'A requirement of the task.', null, kind: FindingKind::Logic);
    }

    private function changes(Finding ...$findings): Verdict
    {
        return new Verdict(Decision::Changes, array_values($findings), [], [])->provedBy(ApprovalProof::CheckoutRead);
    }

    /**
     * @param list<Finding> $actList
     */
    private function split(int $reviewedHead, Verdict $rejection, array $actList): CountedVotes
    {
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes]);

        return $votes->withSplitApproval($reviewedHead, [self::APPROVER => $this->approval(), self::DISSENTER => $rejection], $this->acted($actList));
    }

    /**
     * @param list<Finding> $actList
     */
    private function acted(array $actList): DecidedFindings
    {
        return DecidedFindings::of(new VerdictStepCall(array_map(static fn (Finding $finding): DecidedFinding => new DecidedFinding($finding->id, Mark::Act), $actList)), $actList);
    }

    private function approval(): Verdict
    {
        return new Verdict(Decision::Approve, [], [], []);
    }
}
