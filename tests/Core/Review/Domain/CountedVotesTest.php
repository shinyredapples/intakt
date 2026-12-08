<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Domain;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingIds;
use Intakt\Core\Review\Contract\FindingKind;
use Intakt\Core\Review\Contract\FindingTag;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\CountedVotes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CountedVotes::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(Finding::class)]
#[UsesClass(FindingIds::class)]
final class CountedVotesTest extends TestCase
{
    private const string APPROVER = 'reviewer-a';
    private const string DISSENTER = 'reviewer-b';
    private const string WRITER = 'technical-writer';
    private const array PROVEN = [self::APPROVER, self::DISSENTER, 'reviewer-c'];

    public function testAnApprovalBesideAP2OnlyRejectionOnTheSecondReviewedHeadCountsAsApprovalWithTheP2Open(): void
    {
        $p2 = $this->finding('F1', Severity::P2);

        $counted = $this->split(2, $this->changes($p2), [$p2, $this->finding('F2', Severity::P3)]);

        self::assertSame([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Approve], $counted->votes);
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

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->approval(), self::DISSENTER => $this->changes($p2)], [$p2], [self::APPROVER]);

        self::assertSame([Decision::Changes, []], [$counted->votes[self::DISSENTER], [...$counted->openP2s]]);
    }

    public function testTwoRejectionsBesideAnApprovalDoNotConverge(): void
    {
        $p2 = $this->finding('F1', Severity::P2);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes, 'reviewer-c' => Decision::Changes]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->approval(), self::DISSENTER => $this->changes($p2), 'reviewer-c' => $this->changes($p2)], [$p2], self::PROVEN);

        self::assertSame(Decision::Changes, $counted->votes[self::DISSENTER]);
    }

    public function testARejectionBesideAReviewerWithoutAVerdictDoesNotConverge(): void
    {
        $p2 = $this->finding('F1', Severity::P2);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->approval(), self::DISSENTER => $this->changes($p2), 'reviewer-c' => null], [$p2], self::PROVEN);

        self::assertSame(Decision::Changes, $counted->votes[self::DISSENTER]);
    }

    public function testARejectionBesideP3ChangesTheJudgeCountedAsApprovalDoesNotConverge(): void
    {
        $p2 = $this->finding('F1', Severity::P2);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->changes($this->finding('F2', Severity::P3)), self::DISSENTER => $this->changes($p2)], [$p2], self::PROVEN);

        self::assertSame(Decision::Changes, $counted->votes[self::DISSENTER]);
    }

    public function testARejectionTheJudgeCountedAsBlockedDoesNotConverge(): void
    {
        $p2 = $this->finding('F1', Severity::P2);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Blocked]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->approval(), self::DISSENTER => $this->changes($p2)], [$p2], self::PROVEN);

        self::assertSame(Decision::Blocked, $counted->votes[self::DISSENTER]);
    }

    public function testTheTechnicalWritersRejectionIsLeftToTheQuorum(): void
    {
        $p2 = $this->finding('F1', Severity::P2);
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Approve, self::WRITER => Decision::Changes]);

        $counted = $votes->withSplitApproval(2, [self::APPROVER => $this->approval(), self::DISSENTER => $this->approval()], [$p2], self::PROVEN);

        self::assertSame(Decision::Changes, $counted->votes[self::WRITER]);
        self::assertSame([], [...$counted->openP2s]);
    }

    private function finding(string $id, Severity $severity): Finding
    {
        return new Finding($id, $severity, 'src/A.php', 1, null, 'Broken.', FixableBy::Developer, false, 'A requirement of the task.', null, kind: FindingKind::Logic);
    }

    private function changes(Finding ...$findings): Verdict
    {
        return new Verdict(Decision::Changes, array_values($findings), [], []);
    }

    /**
     * @param list<Finding> $actList
     */
    private function split(int $reviewedHead, Verdict $rejection, array $actList): CountedVotes
    {
        $votes = new CountedVotes([self::APPROVER => Decision::Approve, self::DISSENTER => Decision::Changes]);

        return $votes->withSplitApproval($reviewedHead, [self::APPROVER => $this->approval(), self::DISSENTER => $rejection], $actList, self::PROVEN);
    }

    private function approval(): Verdict
    {
        return new Verdict(Decision::Approve, [], [], []);
    }
}
