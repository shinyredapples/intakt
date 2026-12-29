<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingIds;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\PanelVerdict;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ResolvedFinding;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\ReviewStarted;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictReceived;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Contract\VerdictStepDoneFinding;
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ChangeDecision::class)]
#[UsesClass(Finding::class)]
#[UsesClass(ReviewLane::class)]
#[UsesClass(QuorumPolicy::class)]
#[UsesClass(PanelVerdict::class)]
#[UsesClass(Verdict::class)]
final class ChangeDecisionTest extends TestCase
{
    public function testAMetQuorumApproves(): void
    {
        self::assertSame(Decision::Approve, new ChangeDecision()->of(QuorumPolicy::Majority, [$this->vote(Decision::Approve), $this->vote(Decision::Approve), $this->vote(Decision::Changes)]));
    }

    public function testAnUnmetQuorumWithAChangesVerdictAsksForChanges(): void
    {
        self::assertSame(Decision::Changes, new ChangeDecision()->of(QuorumPolicy::All, [$this->vote(Decision::Approve), $this->vote(Decision::Changes)]));
    }

    public function testAnUnmetQuorumWithNoChangesVerdictIsBlocked(): void
    {
        self::assertSame(Decision::Blocked, new ChangeDecision()->of(QuorumPolicy::All, [$this->vote(Decision::Approve), $this->vote(Decision::Blocked)]));
    }

    public function testAChangesVerdictDoesNotOverrideAMetQuorum(): void
    {
        self::assertSame(Decision::Approve, new ChangeDecision()->of(QuorumPolicy::OneStrongPlusOne, [$this->vote(Decision::Approve, Tier::Strong), $this->vote(Decision::Approve), $this->vote(Decision::Changes)]));
    }

    public function testAMissingVerdictCountedAsBlockedNeverHelpsAQuorum(): void
    {
        self::assertSame(Decision::Blocked, new ChangeDecision()->of(QuorumPolicy::OneStrongPlusOne, [$this->vote(Decision::Blocked, Tier::Strong), $this->vote(Decision::Approve)]));
    }

    public function testAStoredChangesVerdictWithAReservedFailureIdAloneAsksForChanges(): void
    {
        self::assertSame(Decision::Changes, new ChangeDecision()->of(QuorumPolicy::Majority, [$this->legacyVote()]));
    }

    public function testAStoredChangesVerdictWithAReservedFailureIdDoesNotOverrideAMetQuorum(): void
    {
        self::assertSame(Decision::Approve, new ChangeDecision()->of(QuorumPolicy::Majority, [$this->legacyVote(), $this->vote(Decision::Approve), $this->vote(Decision::Approve)]));
    }

    public function testAStoredChangesVerdictWithAReservedFailureIdAsksForChangesWhenAllMustApprove(): void
    {
        self::assertSame(Decision::Changes, new ChangeDecision()->of(QuorumPolicy::All, [$this->legacyVote(), $this->vote(Decision::Approve), $this->vote(Decision::Approve)]));
    }

    public function testATechnicalWriterAskingForChangesSendsTheChangeBackDespiteAMetQuorum(): void
    {
        self::assertSame(Decision::Changes, new ChangeDecision()->of(QuorumPolicy::Majority, [$this->vote(Decision::Approve), $this->vote(Decision::Approve), $this->docsVote(Decision::Changes)]));
    }

    public function testATechnicalWriterWithoutAVerdictHoldsTheChangeDespiteAMetQuorum(): void
    {
        self::assertSame(Decision::Blocked, new ChangeDecision()->of(QuorumPolicy::Majority, [$this->vote(Decision::Approve), $this->docsVote(Decision::Blocked)]));
    }

    public function testATechnicalWriterApprovalNeverStandsInForACodeReviewer(): void
    {
        self::assertSame(Decision::Blocked, new ChangeDecision()->of(QuorumPolicy::Majority, [$this->vote(Decision::Approve), $this->vote(Decision::Blocked), $this->docsVote(Decision::Approve)]));
    }

    public function testATechnicalWriterApprovalOnTopOfAMetQuorumApproves(): void
    {
        self::assertSame(Decision::Approve, new ChangeDecision()->of(QuorumPolicy::All, [$this->vote(Decision::Approve), $this->docsVote(Decision::Approve)]));
    }

    public function testAnApprovalWhoseActListHoldsAP1IsPublishedAsChanges(): void
    {
        self::assertSame(Decision::Changes, new ChangeDecision()->published(Decision::Approve, [$this->finding(Severity::P1)]));
    }

    public function testAnApprovalWhoseActListHoldsOnlyAP2IsPublishedAsAnApproval(): void
    {
        self::assertSame(Decision::Approve, new ChangeDecision()->published(Decision::Approve, [$this->finding(Severity::P2)]));
    }

    public function testABlockedDecisionWithAP1IsPublishedAsBlocked(): void
    {
        self::assertSame(Decision::Blocked, new ChangeDecision()->published(Decision::Blocked, [$this->finding(Severity::P1)]));
    }

    #[TestWith([Decision::Approve, null, Decision::Approve])]
    #[TestWith([Decision::Approve, Decision::Changes, Decision::Changes])]
    #[TestWith([null, Decision::Approve, Decision::Blocked])]
    public function testAVoteIsTheCountedOneAndBlockedWithoutAVerdict(?Decision $given, ?Decision $counted, Decision $vote): void
    {
        self::assertSame($vote, new ChangeDecision()->voteOf($given, $counted));
    }

    public function testAReviewerThatLeftNoVoteAtAllCountsAsBlocked(): void
    {
        $votes = new ChangeDecision()->withSilentReviewers([$this->vote(Decision::Approve)], 2);

        self::assertSame([Decision::Approve, Decision::Blocked], array_map(static fn (PanelVerdict $vote): Decision => $vote->verdict->verdict, $votes));
    }

    #[TestWith([QuorumPolicy::All, Decision::Changes])]
    #[TestWith([null, null])]
    public function testARecordedRoundIsDecidedOnlyWithARecordedQuorum(?QuorumPolicy $quorum, ?Decision $published): void
    {
        $started = new ReviewStarted('r', 'alpha', 1, 'https://github.com/acme/widgets/pull/7', 1, '', quorum: $quorum);
        $verdicts = ['r1' => new VerdictReceived('r', 'r1', 'correctness', Tier::Standard, Decision::Approve, 1, ProjectMode::ReviewerForLoop)];
        $judged = new VerdictStepDone('r', new FindingIds('F1'), new FindingIds(), [new VerdictStepDoneFinding('F1', Severity::P1, 'Broken.')]);

        self::assertSame($published, new ChangeDecision()->publishedFromRows($started, $verdicts, $judged));
    }

    private function finding(Severity $severity): Finding
    {
        return new Finding('F1', $severity, 'src/A.php', 1, null, 'Broken.', FixableBy::Developer, false, 'A requirement of the task.', null);
    }

    private function docsVote(Decision $decision): PanelVerdict
    {
        return new PanelVerdict(Tier::Standard, new Verdict($decision, [], [], []), ReviewLane::Docs);
    }

    private function legacyVote(): PanelVerdict
    {
        $legacy = new Verdict(Decision::Changes, Verdict::noTools()->findings, [new ResolvedFinding('F1')], []);
        self::assertTrue($legacy->isFailedReview(), 'The stored verdict does not read as a failed review.');

        return new PanelVerdict(Tier::Strong, $legacy);
    }

    private function vote(Decision $decision, Tier $tier = Tier::Standard): PanelVerdict
    {
        return new PanelVerdict($tier, new Verdict($decision, [], [], []));
    }
}
