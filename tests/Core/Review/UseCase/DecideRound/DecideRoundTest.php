<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\DecideRound;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Platform\Infrastructure\HeldCredentialRedactor;
use Intakt\Core\Platform\Infrastructure\HeldCredentials;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\DecidedFinding;
use Intakt\Core\Review\Contract\DecidedFindings;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\DroppedFinding;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\FollowUp;
use Intakt\Core\Review\Contract\Mark;
use Intakt\Core\Review\Contract\NearLine;
use Intakt\Core\Review\Contract\QuoteNearLines;
use Intakt\Core\Review\Contract\RoundDecided;
use Intakt\Core\Review\Contract\RoundProgress;
use Intakt\Core\Review\Contract\SearchTarget;
use Intakt\Core\Review\Contract\SearchTargetKind;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Core\Review\Domain\CausesInOneHunk;
use Intakt\Core\Review\Domain\FindingLedger;
use Intakt\Core\Review\Domain\NearestChangedLines;
use Intakt\Core\Review\Domain\QuotesInChange;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\Domain\RoundTransition;
use Intakt\Core\Review\Infrastructure\AddedLinesInCheckout;
use Intakt\Core\Review\Infrastructure\ChangeText;
use Intakt\Core\Review\Infrastructure\CheckedOutFile;
use Intakt\Core\Review\Infrastructure\DiffAddedLines;
use Intakt\Core\Review\Infrastructure\DiffHunks;
use Intakt\Core\Review\Infrastructure\DiffPaths;
use Intakt\Core\Review\UseCase\DecideRound\DecidedRounds;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use Intakt\Core\Review\UseCase\DecideRound\DecideRoundHandler;
use Intakt\Core\Review\UseCase\DecideRound\PublishDecidedRound;
use Intakt\Core\Review\UseCase\DecideRound\QueueVerdictStepOfCompletedRound;
use Intakt\Core\Review\UseCase\DecideRound\VerdictStepLimited;
use Intakt\Core\Review\UseCase\RunReviewRound\LiveRoundProgress;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Core\Review\UseCase\RunReviewRound\StoredFindings;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Plugin\Vendor\Contract\ProviderFailedTransiently;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Plugin\Vendor\Contract\VendorAccountBusy;
use Intakt\Plugin\Vendor\Contract\VendorAccountOut;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Throwable;

#[Group('persistence')]
#[CoversClass(DecideRoundHandler::class)]
#[CoversClass(PublishDecidedRound::class)]
#[UsesClass(LiveRoundProgress::class)]
#[CoversClass(DecideRound::class)]
#[CoversClass(DecidedRounds::class)]
#[CoversClass(VerdictStepLimited::class)]
#[CoversClass(QueueVerdictStepOfCompletedRound::class)]
#[CoversClass(RoundLedger::class)]
#[CoversClass(ReviewRounds::class)]
#[CoversClass(StoredFindings::class)]
#[CoversClass(FindingLedger::class)]
#[CoversClass(RoundTransition::class)]
#[CoversClass(QuotesInChange::class)]
#[CoversClass(ChangeText::class)]
#[UsesClass(DiffPaths::class)]
#[UsesClass(Paths::class)]
#[CoversClass(CausesInOneHunk::class)]
#[CoversClass(DiffHunks::class)]
#[UsesClass(DecidedFindings::class)]
#[UsesClass(DroppedFinding::class)]
#[UsesClass(NearestChangedLines::class)]
#[UsesClass(DiffAddedLines::class)]
#[UsesClass(AddedLinesInCheckout::class)]
#[UsesClass(CheckedOutFile::class)]
#[UsesClass(Checkout::class)]
#[UsesClass(QuoteNearLines::class)]
#[UsesClass(NearLine::class)]
#[UsesClass(RoundDecided::class)]
#[UsesClass(FollowUp::class)]
#[UsesClass(VerdictStepCall::class)]
#[UsesClass(DecidedFinding::class)]
#[UsesClass(Finding::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(ReviewRound::class)]
#[UsesClass(HeldCredentialRedactor::class)]
#[UsesClass(HeldCredentials::class)]
#[UsesClass(Redaction::class)]
final class DecideRoundTest extends KernelTestCase
{
    private RoundFixture $fixture;
    private ?TemporaryRepository $checkout = null;

    public function testACompletedRoundIsQueuedForJudgingOnce(): void
    {
        $round = $this->completedRound();

        $this->fixture->deliver($this->fixture->bus->messages[0], new VerdictPerRole([]));

        self::assertEquals([new DecideRound($round->id()->toRfc4122())], $this->fixture->judgings());
    }

    public function testARoundStillCollectingIsNotQueuedForJudging(): void
    {
        $this->fixture->start(2);
        $this->fixture->deliver($this->fixture->bus->messages[0], new VerdictPerRole([]));

        self::assertSame([], $this->fixture->judgings());
    }

    public function testJudgingARoundRecordsJudgeDoneWithTheActIdsAndTheFollowUpIds(): void
    {
        $round = $this->completedRound();
        $judgement = new VerdictStepCall([new DecidedFinding('F1', Mark::Act), new DecidedFinding('F2', Mark::Act), new DecidedFinding('F3', Mark::Defer)]);

        $this->fixture->judge(new ScriptedDecision($judgement))($this->judgingOf($round));

        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F1', 'F2'], 'follow_ups' => ['F3']]], $this->judgeCalls());
        self::assertFalse($this->judgeDonePayloads()[0]['fallback']);
    }

    public function testJudgeDoneRecordsEachReviewersVoteAsTheQuorumCountsIt(): void
    {
        $round = $this->roundReporting([$this->finding('A', Severity::P3)]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Defer)])))($this->judgingOf($round));

        self::assertSame(['approve', 'approve'], $this->recordedVotes());
    }

    public function testJudgeDoneRecordsANullKeyForAP1NamingNoFileAndNoneForAP2(): void
    {
        $round = $this->roundReporting([$this->finding('A', Severity::P1), $this->finding('B', Severity::P2)]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));

        self::assertSame(['F1' => null], $this->judgeDonePayloads()[0]['p1_keys']);
    }

    public function testJudgeDoneRecordsAChangesVoteForAP3TheJudgeMarksAct(): void
    {
        $round = $this->roundReporting([$this->finding('A', Severity::P3)]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Act)])))($this->judgingOf($round));

        self::assertSame(['changes', 'approve'], $this->recordedVotes());
    }

    public function testAGateGapP3TheJudgeMarksActIsRecordedAsAFollowUpAndNotOnTheActList(): void
    {
        $gateGap = new Finding('A', Severity::P3, null, null, null, 'The cs gate misses this case.', FixableBy::Builder, false, 'cs', null, gate_gap: true);
        $round = $this->roundReporting([$gateGap, $this->finding('B', Severity::P3)]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Act), new DecidedFinding('F2', Mark::Act)])))($this->judgingOf($round));

        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F2'], 'follow_ups' => ['F1']]], $this->judgeCalls());
    }

    public function testAReviewerWhoseOnlyFindingIsAGateGapP3TheJudgeMarksActVotesApprove(): void
    {
        $round = $this->roundReporting([new Finding('A', Severity::P3, null, null, null, 'The cs gate misses this case.', FixableBy::Builder, false, 'cs', null, gate_gap: true)]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Act)])))($this->judgingOf($round));

        self::assertSame(['approve', 'approve'], $this->recordedVotes());
    }

    public function testAGateGapP1TheJudgeMarksActStaysOnTheActListAndItsReviewerVotesChanges(): void
    {
        $round = $this->roundReporting([new Finding('A', Severity::P1, null, null, null, 'The cs gate misses this case.', FixableBy::Builder, false, null, null, gate_gap: true)]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Act)])))($this->judgingOf($round));

        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F1'], 'follow_ups' => []]], $this->judgeCalls());
        self::assertSame(['changes', 'approve'], $this->recordedVotes());
    }

    public function testAJudgeThatRejectsAP1AndDefersAP2LeavesBothOnTheActList(): void
    {
        $round = $this->completedRound();
        $judgement = new VerdictStepCall([new DecidedFinding('F1', Mark::Reject), new DecidedFinding('F2', Mark::Defer), new DecidedFinding('F3', Mark::Reject)]);

        $this->fixture->judge(new ScriptedDecision($judgement))($this->judgingOf($round));

        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F1', 'F2'], 'follow_ups' => []]], $this->judgeCalls());
    }

    public function testJudgeDoneHoldsEveryJudgedFindingWithItsLedgerIdSeverityAndText(): void
    {
        $round = $this->completedRound();

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));

        self::assertSame(
            [['id' => 'F1', 'severity' => 'P1', 'text' => 'Text of A.', 'merged' => [], 'file' => null, 'line' => null, 'verdict_note' => null, 'gate_gap' => false, 'title' => null, 'kind' => null, 'code_hash' => null], ['id' => 'F2', 'severity' => 'P2', 'text' => 'Text of B.', 'merged' => [], 'file' => null, 'line' => null, 'verdict_note' => null, 'gate_gap' => false, 'title' => null, 'kind' => null, 'code_hash' => null], ['id' => 'F3', 'severity' => 'P3', 'text' => 'Text of C.', 'merged' => [], 'file' => null, 'line' => null, 'verdict_note' => null, 'gate_gap' => false, 'title' => null, 'kind' => null, 'code_hash' => null]],
            $this->judgeDonePayloads()[0]['findings'],
        );
    }

    public function testAJudgeAnswerThatRejectsAP1KeepsItsNoteWithTheStoredFinding(): void
    {
        $round = $this->completedRound();

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Reject, null, 'The branch is unreachable.')])))($this->judgingOf($round));

        $payload = $this->judgeDonePayloads()[0];
        self::assertSame(['F1', 'F2'], $payload['act']);
        self::assertSame(['F1' => 'The branch is unreachable.', 'F2' => null, 'F3' => null], $this->notesOf($payload));
    }

    public function testAJudgeAnswerThatDefersAP2KeepsItsNoteWithTheStoredFinding(): void
    {
        $round = $this->completedRound();

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Act), new DecidedFinding('F2', Mark::Defer, null, 'Needs its own design.')])))($this->judgingOf($round));

        $payload = $this->judgeDonePayloads()[0];
        self::assertSame(['F1', 'F2'], $payload['act']);
        self::assertSame(['F1' => null, 'F2' => 'Needs its own design.', 'F3' => null], $this->notesOf($payload));
    }

    public function testAP1TheJudgeDoesNotAnswerIsStoredWithoutANote(): void
    {
        $round = $this->completedRound();

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F2', Mark::Reject, null, 'Not a bug.')])))($this->judgingOf($round));

        self::assertNull($this->notesOf($this->judgeDonePayloads()[0])['F1']);
    }

    public function testAJudgesNoteOfOnlyWhitespaceIsStoredAsNoNote(): void
    {
        $round = $this->completedRound();

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Reject, null, " \n ")])))($this->judgingOf($round));

        self::assertNull($this->notesOf($this->judgeDonePayloads()[0])['F1']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function notesQuotingAHeldCredential(): iterable
    {
        yield 'at the start' => ["probe-judge-secret-value is in the diff.\n", '[redacted] is in the diff.'];
        yield 'in the middle' => ['The diff quotes probe-judge-secret-value in a test.', 'The diff quotes [redacted] in a test.'];
        yield 'at the end' => [' The diff quotes probe-judge-secret-value', 'The diff quotes [redacted]'];
    }

    #[DataProvider('notesQuotingAHeldCredential')]
    public function testAHeldCredentialInAJudgesNoteIsStoredRedactedAndTrimmed(string $note, string $stored): void
    {
        $round = $this->completedRound();
        $previous = $_SERVER['APP_SECRET'] ?? null;
        $_SERVER['APP_SECRET'] = " probe-judge-secret-value\n";

        try {
            $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Reject, null, $note)])))($this->judgingOf($round));
        } finally {
            if (null === $previous) {
                unset($_SERVER['APP_SECRET']);
            } else {
                $_SERVER['APP_SECRET'] = $previous;
            }
        }

        self::assertSame($stored, $this->notesOf($this->judgeDonePayloads()[0])['F1']);
    }

    public function testJudgingARoundMovesItToJudged(): void
    {
        $round = $this->completedRound();

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));

        self::assertSame(RoundState::Judged, $this->fixture->round($round->id()->toRfc4122())->state());
    }

    public function testAReviewerThatFinishesPublishesHowManyOfTheRoundAreIn(): void
    {
        $round = $this->fixture->start(2);

        $this->fixture->deliver($this->fixture->bus->messages[0], new VerdictPerRole([]));

        self::assertSame([sprintf('round %s 0/2', $round->id()->toRfc4122()), sprintf('round %s 1/2', $round->id()->toRfc4122())], $this->fixture->updates->seen);
    }

    public function testAfterTheJudgesCallEveryReviewerCountsAsStartedAndFinished(): void
    {
        $round = $this->completedRound();
        $this->fixture->updates->progress = [];

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));

        $last = array_last($this->fixture->updates->progress);
        self::assertInstanceOf(RoundProgress::class, $last);
        self::assertSame([2, 2, 2], [$last->reviewersStarted, $last->reviewersFinished, $last->reviewers]);
    }

    public function testAJudgedRoundPublishesItsFinalState(): void
    {
        $round = $this->completedRound();
        $this->fixture->updates->seen = [];

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));

        self::assertSame([sprintf('round %s 2/2 judged', $round->id()->toRfc4122())], $this->fixture->updates->seen);
    }

    public function testAReviewerMessageDeliveredAgainAfterTheJudgeStillShowsTheRoundJudged(): void
    {
        $round = $this->completedRound();
        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));
        $this->fixture->updates->seen = [];

        $this->fixture->deliver($this->fixture->bus->messages[0], new VerdictPerRole([]));

        self::assertSame([sprintf('round %s 2/2 judged', $round->id()->toRfc4122())], $this->fixture->updates->seen);
    }

    public function testAJudgedRoundAnnouncesTheCheckoutItsReviewersRead(): void
    {
        $round = $this->completedRound();
        $announced = [];
        $this->fixture->events->addListener(RoundDecided::class, static function (RoundDecided $judged) use (&$announced): void {
            $announced[] = $judged;
        });

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));

        self::assertEquals([new RoundDecided($round->id()->toRfc4122(), $round->checkoutRoot())], $announced);
    }

    public function testARoundJudgedAlreadyIsNotAnnouncedAgain(): void
    {
        $round = $this->completedRound();
        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));
        $announced = 0;
        $this->fixture->events->addListener(RoundDecided::class, static function () use (&$announced): void {
            ++$announced;
        });

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));

        self::assertSame(0, $announced);
    }

    public function testTheJudgeIsAskedAboutTheFindingsOfTheRoundUnderTheLedgerIdsWithItsTask(): void
    {
        $round = $this->completedRound();
        $vendor = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($vendor)($this->judgingOf($round));

        $asked = $vendor->asked;
        self::assertInstanceOf(VerdictStepRequest::class, $asked);
        self::assertSame(RoundFixture::TASK, $asked->task);
        self::assertSame([['F1', 'Text of A.'], ['F2', 'Text of B.'], ['F3', 'Text of C.']], $this->idsAndTexts($asked));
    }

    public function testTheJudgeIsGivenTheFilesOfTheRoundsDiff(): void
    {
        $round = $this->completedRound();
        $vendor = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($vendor)($this->judgingOf($round));

        $asked = $vendor->asked;
        self::assertInstanceOf(VerdictStepRequest::class, $asked);
        self::assertSame(['src/Thing.php'], [...$asked->changedFiles]);
    }

    public function testTwoReviewersReportingDifferentFindingsUnderOneIdBothReachTheJudge(): void
    {
        $round = $this->fixture->start(2);
        $vendor = new VerdictPerRole([
            'Look at part 1.' => new Verdict(Decision::Changes, [$this->finding('A', Severity::P1)], [], []),
            'Look at part 2.' => new Verdict(Decision::Changes, [new Finding('A', Severity::P1, null, null, null, 'Another defect.', FixableBy::Builder, false, null, null)], [], []),
        ]);
        foreach ($this->fixture->bus->messages as $message) {
            $this->fixture->deliver($message, $vendor);
        }
        $judge = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($judge)($this->judgingOf($round));

        $asked = $judge->asked;
        self::assertInstanceOf(VerdictStepRequest::class, $asked);
        self::assertSame([['F1', 'Text of A.'], ['F2', 'Another defect.']], $this->idsAndTexts($asked));
    }

    public function testAnOlderRoundCompletingAfterANewerOneStillSendsItsFindingsToTheJudge(): void
    {
        $older = $this->fixture->start(1);
        $this->fixture->start(1);
        $this->fixture->deliver($this->fixture->bus->messages[1], new VerdictPerRole([]));
        $this->fixture->deliver($this->fixture->bus->messages[0], new VerdictPerRole(['Look at part 1.' => $this->forTheModel('A')]));
        $judge = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($judge)($this->judgingOf($older));

        $asked = $judge->asked;
        self::assertInstanceOf(VerdictStepRequest::class, $asked);
        self::assertSame([['R1-F1', 'Text of A.']], $this->idsAndTexts($asked));
    }

    public function testANewFindingOfAnOlderRoundCompletingAfterANewerOneKeepsAnIdNoLaterRoundIsGiven(): void
    {
        $older = $this->fixture->start(1);
        $this->fixture->start(1);
        $this->fixture->deliver($this->fixture->bus->messages[1], new VerdictPerRole(['Look at part 1.' => new Verdict(Decision::Changes, [$this->finding('B', Severity::P1)], [], [])]));
        $this->fixture->deliver($this->fixture->bus->messages[0], new VerdictPerRole(['Look at part 1.' => $this->forTheModel('A')]));
        $later = $this->fixture->start(1);
        $this->fixture->deliver($this->fixture->bus->messages[2], new VerdictPerRole(['Look at part 1.' => $this->forTheModel('C')]));

        self::assertSame([['F2', 'Text of C.']], $this->askedAbout($later));
        self::assertSame([['R1-F2', 'Text of A.']], $this->askedAbout($older));
    }

    public function testARoundThatReportedNoFindingsIsJudgedWithoutAskingTheJudge(): void
    {
        $round = $this->fixture->start(1);
        $this->fixture->deliver($this->fixture->bus->messages[0], new VerdictPerRole([]));
        $vendor = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Act)]));

        $this->fixture->judge($vendor)($this->judgingOf($round));

        self::assertSame(0, $vendor->calls);
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => [], 'follow_ups' => []]], $this->judgeCalls());
        self::assertSame(RoundState::Judged, $this->fixture->round($round->id()->toRfc4122())->state());
    }

    public function testWhenEveryReviewerRaisesTheSameBlockingFindingsTheRoundEndsWithoutAModelCall(): void
    {
        $shared = new Verdict(Decision::Changes, [$this->finding('A', Severity::P1), $this->finding('B', Severity::P2)], [], []);
        $round = $this->roundOfTwo($shared, $shared);
        $model = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame(0, $model->calls);
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F1', 'F2', 'F3', 'F4'], 'follow_ups' => []]], $this->judgeCalls());
        self::assertSame(['changes', 'changes'], $this->recordedVotes());
        self::assertFalse($this->judgeDonePayloads()[0]['fallback']);
        self::assertSame(RoundState::Judged, $this->fixture->round($round->id()->toRfc4122())->state());
    }

    public function testWhenEveryReviewerApprovesWithoutFindingsTheRoundEndsApprovedWithoutAModelCall(): void
    {
        $approve = new Verdict(Decision::Approve, [], [], []);
        $round = $this->roundOfTwo($approve, $approve);
        $model = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame(0, $model->calls);
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => [], 'follow_ups' => []]], $this->judgeCalls());
        self::assertSame(['approve', 'approve'], $this->recordedVotes());
    }

    public function testWhenOneReviewerApprovesAndTheOtherRequestsChangesTheModelIsAsked(): void
    {
        $round = $this->roundOfTwo(new Verdict(Decision::Changes, [$this->finding('A', Severity::P1)], [], []), new Verdict(Decision::Approve, [], [], []));
        $model = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Reject, null, 'Not a bug.')]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame(1, $model->calls);
        self::assertSame([['F1', 'Text of A.']], $this->askedOf($model));
        self::assertSame(['F1' => 'Not a bug.'], $this->notesOf($this->judgeDonePayloads()[0]));
    }

    public function testWhenTheBlockingFindingsAreNotSharedTheModelIsAsked(): void
    {
        $round = $this->roundOfTwo(new Verdict(Decision::Changes, [$this->finding('A', Severity::P1)], [], []), new Verdict(Decision::Changes, [$this->finding('B', Severity::P1)], [], []));
        $model = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame(1, $model->calls);
        self::assertSame([['F1', 'Text of A.'], ['F2', 'Text of B.']], $this->askedOf($model));
    }

    public function testWhenOnlySomeBlockingFindingsAreSharedTheModelIsAskedOnlyAboutTheOthers(): void
    {
        $round = $this->roundOfTwo(
            new Verdict(Decision::Changes, [$this->finding('A', Severity::P1), $this->finding('B', Severity::P2)], [], []),
            new Verdict(Decision::Changes, [$this->finding('A', Severity::P1)], [], []),
        );
        $model = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F2', Mark::Defer, null, 'Needs its own design.')]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame([['F2', 'Text of B.']], $this->askedOf($model));
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F1', 'F2', 'F3'], 'follow_ups' => []]], $this->judgeCalls());
        self::assertSame(['F1' => null, 'F2' => 'Needs its own design.', 'F3' => null], $this->notesOf($this->judgeDonePayloads()[0]));
        self::assertSame(['changes', 'changes'], $this->recordedVotes());
        self::assertFalse($this->judgeDonePayloads()[0]['fallback']);
    }

    public function testAnAgreeingRoundRecordsThePlainCodePathOnJudgeDone(): void
    {
        $shared = new Verdict(Decision::Changes, [$this->finding('A', Severity::P1)], [], []);
        $round = $this->roundOfTwo($shared, $shared);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));

        self::assertSame('plain_code', $this->judgeDonePayloads()[0]['path']);
    }

    public function testADisagreeingRoundThatAsksTheModelRecordsTheModelPath(): void
    {
        $round = $this->roundOfTwo(new Verdict(Decision::Changes, [$this->finding('A', Severity::P1)], [], []), new Verdict(Decision::Approve, [], [], []));

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Act)])))($this->judgingOf($round));

        self::assertSame('model', $this->judgeDonePayloads()[0]['path']);
    }

    public function testARoundThatReportedNoFindingsRecordsThePlainCodePath(): void
    {
        $round = $this->fixture->start(1);
        $this->fixture->deliver($this->fixture->bus->messages[0], new VerdictPerRole([]));

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));

        self::assertSame('plain_code', $this->judgeDonePayloads()[0]['path']);
    }

    public function testARoundWhoseEveryFindingIsDroppedRecordsThePlainCodePath(): void
    {
        $round = $this->roundReporting([$this->quoting('A', Severity::P1, '`grepName` is not defined.')]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));

        self::assertSame('plain_code', $this->judgeDonePayloads()[0]['path']);
    }

    public function testWhenAP3NeedsAMarkTheSharedBlockingFindingIsActWithoutReachingTheModel(): void
    {
        $round = $this->roundOfTwo(
            new Verdict(Decision::Changes, [$this->finding('A', Severity::P1), $this->finding('C', Severity::P3)], [], []),
            new Verdict(Decision::Changes, [$this->finding('A', Severity::P1)], [], []),
        );
        $model = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F2', Mark::Defer)]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame([['F2', 'Text of C.']], $this->askedOf($model));
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F1', 'F3'], 'follow_ups' => ['F2']]], $this->judgeCalls());
        self::assertSame(['changes', 'changes'], $this->recordedVotes());
    }

    public function testASharedBlockingFindingCitedAtNearbyLinesOfOneHunkIsOneEntryWhenTheReviewersAgree(): void
    {
        $round = $this->roundOfTwo(new Verdict(Decision::Changes, [$this->sharedAt('A', 3)], [], []), new Verdict(Decision::Changes, [$this->sharedAt('B', 5)], [], []));
        $model = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($model)($this->judgingOf($round));

        $payload = $this->judgeDonePayloads()[0];
        self::assertSame(0, $model->calls);
        self::assertSame(['F2' => 'F1'], $payload['same_cause']);
        self::assertSame(['F1' => ['F2'], 'F2' => []], $this->mergedOf($payload));
    }

    public function testASharedBlockingFindingCitedAtNearbyLinesOfOneHunkIsOneEntryBesideAP3ForTheModel(): void
    {
        $round = $this->roundOfTwo(
            new Verdict(Decision::Changes, [$this->sharedAt('A', 3), $this->finding('C', Severity::P3)], [], []),
            new Verdict(Decision::Changes, [$this->sharedAt('B', 5)], [], []),
        );
        $model = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F2', Mark::Defer)]));

        $this->fixture->judge($model)($this->judgingOf($round));

        $payload = $this->judgeDonePayloads()[0];
        self::assertSame([['F2', 'Text of C.']], $this->askedOf($model));
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F1', 'F3'], 'follow_ups' => ['F2']]], $this->judgeCalls());
        self::assertSame(['F3' => 'F1'], $payload['same_cause']);
        self::assertSame(['F1' => ['F3'], 'F2' => [], 'F3' => []], $this->mergedOf($payload));
    }

    public function testASharedBlockingFindingCitedMoreThanFiveLinesApartStaysTwoEntries(): void
    {
        $round = $this->roundOfTwo(new Verdict(Decision::Changes, [$this->sharedAt('A', 3)], [], []), new Verdict(Decision::Changes, [$this->sharedAt('B', 9)], [], []));
        $model = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($model)($this->judgingOf($round));

        $payload = $this->judgeDonePayloads()[0];
        self::assertSame(0, $model->calls);
        self::assertSame([], $payload['same_cause']);
        self::assertSame(['F1' => [], 'F2' => []], $this->mergedOf($payload));
    }

    public function testMatchingP1sAtLinesOneAndSevenAndAnotherReviewersAtLineNineMergeTheNearbyPairWithoutAModelCall(): void
    {
        $round = $this->roundOfTwo(new Verdict(Decision::Changes, [$this->sharedAt('A', 1), $this->sharedAt('B', 7)], [], []), new Verdict(Decision::Changes, [$this->sharedAt('C', 9)], [], []));
        $model = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($model)($this->judgingOf($round));

        $payload = $this->judgeDonePayloads()[0];
        self::assertSame(0, $model->calls);
        self::assertSame(['F3' => 'F2'], $payload['same_cause']);
        self::assertSame(['F1' => [], 'F2' => ['F3'], 'F3' => []], $this->mergedOf($payload));
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F1', 'F2', 'F3'], 'follow_ups' => []]], $this->judgeCalls());
    }

    public function testAChainOfMatchingP1sAtLinesThreeSevenAndElevenMergesOnlyAsFarAsOnePerPlaceAllows(): void
    {
        $diff = "diff --git a/src/Thing.php b/src/Thing.php\n@@ -1,20 +1,20 @@\n-old\n+new\n";
        $round = $this->roundOfTwo(new Verdict(Decision::Changes, [$this->sharedAt('A', 3), $this->sharedAt('B', 7)], [], []), new Verdict(Decision::Changes, [$this->sharedAt('C', 11)], [], []), $diff);
        $model = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($model)($this->judgingOf($round));

        $payload = $this->judgeDonePayloads()[0];
        self::assertSame(0, $model->calls);
        self::assertSame(['F2' => 'F1', 'F3' => 'F2'], $payload['same_cause']);
        self::assertSame(['F1' => ['F2'], 'F2' => [], 'F3' => []], $this->mergedOf($payload));
    }

    public function testAModelsMarkForASharedBlockingFindingItWasNotAskedAboutIsIgnored(): void
    {
        $round = $this->roundOfTwo(
            new Verdict(Decision::Changes, [$this->finding('A', Severity::P1), $this->finding('C', Severity::P3)], [], []),
            new Verdict(Decision::Changes, [$this->finding('A', Severity::P1)], [], []),
        );
        $model = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Reject, null, 'forged'), new DecidedFinding('F2', Mark::Defer)]));

        $this->fixture->judge($model)($this->judgingOf($round));

        $payload = $this->judgeDonePayloads()[0];
        self::assertSame([['F2', 'Text of C.']], $this->askedOf($model));
        self::assertSame(['F1' => null, 'F2' => null, 'F3' => null], $this->notesOf($payload));
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F1', 'F3'], 'follow_ups' => ['F2']]], $this->judgeCalls());
    }

    public function testAModelsLinkToASharedBlockingFindingItWasNotAskedAboutIsNotRecorded(): void
    {
        $round = $this->roundOfTwo(
            new Verdict(Decision::Changes, [$this->sharedAt('A', 3), $this->atLine('B', Severity::P2, 5)], [], []),
            new Verdict(Decision::Changes, [$this->sharedAt('A', 3)], [], []),
        );
        $model = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F2', Mark::Defer, 'F1', 'Needs its own design.')]));

        $this->fixture->judge($model)($this->judgingOf($round));

        $payload = $this->judgeDonePayloads()[0];
        self::assertSame([['F2', 'Text of B.']], $this->askedOf($model));
        self::assertSame(['F3' => 'F1'], $payload['same_cause']);
        self::assertSame(['F1' => null, 'F2' => 'Needs its own design.', 'F3' => null], $this->notesOf($payload));
    }

    public function testAFallbackAnswerForTheUnsharedFindingsIsStillRecordedAsTheFallback(): void
    {
        $round = $this->roundOfTwo(
            new Verdict(Decision::Changes, [$this->finding('A', Severity::P1), $this->finding('B', Severity::P2)], [], []),
            new Verdict(Decision::Changes, [$this->finding('A', Severity::P1)], [], []),
        );

        $this->fixture->judge(new ScriptedDecision(VerdictStepCall::everyBlockingFindingActs([$this->finding('F2', Severity::P2)])))($this->judgingOf($round));

        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F1', 'F2', 'F3'], 'follow_ups' => []]], $this->judgeCalls());
        self::assertTrue($this->judgeDonePayloads()[0]['fallback']);
    }

    public function testWhenEveryReviewerApprovesWithTheSameP3TheModelIsAskedToMarkIt(): void
    {
        $approve = new Verdict(Decision::Approve, [$this->finding('C', Severity::P3)], [], []);
        $round = $this->roundOfTwo($approve, $approve);
        $model = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Defer)]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame(1, $model->calls);
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => [], 'follow_ups' => ['F1']]], $this->judgeCalls());
    }

    public function testWhenOneReviewerFailedTheModelIsAskedAboutTheOthersFindings(): void
    {
        $round = $this->fixture->start(2);
        $this->fixture->deliver($this->fixture->bus->messages[0], new VerdictPerRole(['Look at part 1.' => new Verdict(Decision::Changes, [$this->finding('A', Severity::P1)], [], [])]));
        $this->fixture->deliver($this->fixture->bus->messages[1], new VerdictPerRole([], new RuntimeException('The provider is down.')));
        $model = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($model)($this->judgingOf($this->fixture->round($round->id()->toRfc4122())));

        self::assertSame(1, $model->calls);
    }

    public function testAFindingALaterRoundReportsAgainStillReachesTheJudgeOfTheRoundThatReportedItFirst(): void
    {
        $first = $this->fixture->start(1);
        $this->fixture->deliver($this->fixture->bus->messages[0], new VerdictPerRole(['Look at part 1.' => $this->forTheModel('A')]));
        $this->fixture->start(1);
        $repeat = new Finding('F1', Severity::P1, null, null, null, 'Text of A, again.', FixableBy::Builder, true, null, null);
        $this->fixture->deliver($this->fixture->bus->messages[1], new VerdictPerRole(['Look at part 1.' => new Verdict(Decision::Changes, [$repeat], [], [])]));
        $judge = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($judge)($this->judgingOf($first));

        $asked = $judge->asked;
        self::assertInstanceOf(VerdictStepRequest::class, $asked);
        self::assertSame([['F1', 'Text of A.']], $this->idsAndTexts($asked));
    }

    // Decision 5 of #2981: the dashboard leaves such a round out of the judge's chart, because its unmarked P3 is no rejection of the judge's.
    public function testAnInvalidJudgeAnswerIsRecordedAsTheFallback(): void
    {
        $fallback = $this->completedRound();
        $this->fixture->judge(new ScriptedDecision(VerdictStepCall::everyBlockingFindingActs([$this->finding('F1', Severity::P1), $this->finding('F2', Severity::P2), $this->finding('F3', Severity::P3)])))($this->judgingOf($fallback));

        self::assertTrue($this->judgeDonePayloads()[0]['fallback']);
        self::assertSame([['round' => $fallback->id()->toRfc4122(), 'act' => ['F1', 'F2'], 'follow_ups' => []]], $this->judgeCalls());
    }

    // The fallback marks every finding when none is a P3, so only the place that chooses it can tell; the marks cannot (PR #2989, second review round).
    public function testAFallbackThatMarksEveryFindingIsStillRecordedAsTheFallback(): void
    {
        $fallback = $this->completedRound();
        $this->fixture->judge(new ScriptedDecision(VerdictStepCall::everyBlockingFindingActs([$this->finding('F1', Severity::P1), $this->finding('F2', Severity::P1), $this->finding('F3', Severity::P1)])))($this->judgingOf($fallback));

        self::assertTrue($this->judgeDonePayloads()[0]['fallback']);
    }

    public function testAJudgedRoundDeliveredAgainAsksTheJudgeNothingAndRecordsNoSecondJudgeDone(): void
    {
        $round = $this->completedRound();
        $vendor = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Act)]));
        $handler = $this->fixture->judge($vendor);

        $handler($this->judgingOf($round));
        $handler($this->judgingOf($round));

        self::assertSame(1, $vendor->calls);
        self::assertCount(1, $this->judgeDonePayloads());
    }

    public function testARoundJudgedByAnotherWorkerDuringTheCallKeepsOnlyThatWorkersJudgeDone(): void
    {
        $round = $this->completedRound();
        $first = new VerdictStepCall([new DecidedFinding('F1', Mark::Act)]);
        $second = new VerdictStepCall([new DecidedFinding('F1', Mark::Defer)]);
        $otherWorker = fn () => $this->fixture->judge(new ScriptedDecision($first))($this->judgingOf($round));

        $this->fixture->judge(new ScriptedDecision($second, $otherWorker))($this->judgingOf($round));

        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F1', 'F2'], 'follow_ups' => []]], $this->judgeCalls());
    }

    public function testAFindingQuotingANameAbsentFromTheChangeNeverReachesTheJudge(): void
    {
        $round = $this->roundReporting([$this->quoting('A', Severity::P1, '`grepName` is not defined.'), $this->quoting('B', Severity::P2, '`old` is still read.')]);
        $judge = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($judge)($this->judgingOf($round));

        $asked = $judge->asked;
        self::assertInstanceOf(VerdictStepRequest::class, $asked);
        self::assertSame([['F2', '`old` is still read.']], $this->idsAndTexts($asked));
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F2'], 'follow_ups' => []]], $this->judgeCalls());
    }

    public function testAnAgreedP3QuotingAnUnchangedLineTheChangeMakesWrongIsJudgedAndActedOn(): void
    {
        $this->checkOutHead(['src/Thing.php' => "new\n", 'src/Order.php' => "return \$this->ghostTotal();\n"]);
        $shared = new Verdict(Decision::Changes, [$this->unchanged('A', Severity::P3)], [], []);
        $round = $this->roundOfTwo($shared, $shared);
        $model = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Act), new DecidedFinding('F2', Mark::Act)]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame(1, $model->calls);
        self::assertSame(['F1', 'F2'], $this->askedAsUnchangedLines($model));
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F1', 'F2'], 'follow_ups' => []]], $this->judgeCalls());
        self::assertSame(['changes', 'changes'], $this->recordedVotes());
        self::assertSame('model', $this->judgeDonePayloads()[0]['path']);
    }

    public function testAnOldDefectInAnUnchangedLineBecomesAFollowUpAndDoesNotBlock(): void
    {
        $this->checkOutHead(['src/Thing.php' => "new\n", 'src/Order.php' => "return \$this->ghostTotal();\n"]);
        $shared = new Verdict(Decision::Changes, [$this->unchanged('A', Severity::P3)], [], []);
        $round = $this->roundOfTwo($shared, $shared);
        $model = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Defer), new DecidedFinding('F2', Mark::Defer)]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => [], 'follow_ups' => ['F1', 'F2']]], $this->judgeCalls());
        self::assertSame(['approve', 'approve'], $this->recordedVotes());
    }

    /**
     * @return iterable<string, array{array<string, string>, ?string}>
     */
    public static function headsWithoutTheQuoteInTheNamedFile(): iterable
    {
        yield 'in no file' => [['src/Order.php' => "return 0;\n"], 'src/Order.php'];
        yield 'only in another file' => [['src/Order.php' => "return 0;\n", 'src/Other.php' => "ghostTotal();\n"], 'src/Order.php'];
        yield 'in a file the finding does not name' => [['src/Order.php' => "ghostTotal();\n"], null];
        yield 'in a file the head does not hold' => [['src/Other.php' => "ghostTotal();\n"], 'src/Order.php'];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('headsWithoutTheQuoteInTheNamedFile')]
    public function testAP3WhoseQuoteIsNotInTheFileItNamesIsStillDropped(array $files, ?string $named): void
    {
        $this->checkOutHead($files);

        $this->assertDroppedForItsQuote($this->unchanged('A', Severity::P3, $named));
    }

    public function testAP3NamingAFileOutsideTheCheckoutThatHoldsItsQuoteIsStillDropped(): void
    {
        $this->checkOutHead(['src/Order.php' => "return 0;\n"]);
        $outside = $this->checkout->path.'-outside.php';
        file_put_contents($outside, "ghostTotal();\n");
        $named = '../'.basename($outside);

        try {
            // The name reaches the file from the checkout, because a file no path reaches would prove nothing about the bound.
            self::assertStringEqualsFile($this->checkout->path.'/'.$named, "ghostTotal();\n");
            $this->assertDroppedForItsQuote($this->unchanged('A', Severity::P3, $named));
        } finally {
            unlink($outside);
        }
    }

    public function testAP3NamingALinkToAFileThatHoldsItsQuoteIsStillDropped(): void
    {
        $this->checkOutHead(['src/Real.php' => "ghostTotal();\n"]);
        self::assertTrue(symlink('Real.php', $this->checkout->path.'/src/Order.php'));

        $this->assertDroppedForItsQuote($this->unchanged('A', Severity::P3));
    }

    public function testAP3QuotingAnUnchangedLineIsStillDroppedWhenTheCheckoutIsGone(): void
    {
        $this->checkOutHead(['src/Order.php' => "ghostTotal();\n"]);
        $round = $this->roundReporting([$this->unchanged('A', Severity::P3)]);
        $this->checkout->remove();
        $this->checkout = null;
        $model = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame(0, $model->calls);
        self::assertSame(['F1'], $this->droppedIds());
    }

    #[DataProvider('blockingSeverities')]
    public function testAnAgreedBlockingFindingQuotingAnUnchangedLineIsJudgedAndActedOn(Severity $severity): void
    {
        $this->checkOutHead(['src/Thing.php' => "new\n", 'src/Order.php' => "return \$this->ghostTotal();\n"]);
        $shared = new Verdict(Decision::Changes, [$this->unchanged('A', $severity)], [], []);
        $round = $this->roundOfTwo($shared, $shared);
        $model = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Act), new DecidedFinding('F2', Mark::Act)]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame(1, $model->calls);
        self::assertSame(['F1', 'F2'], $this->askedAsUnchangedLines($model));
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F1', 'F2'], 'follow_ups' => []]], $this->judgeCalls());
        self::assertSame(['changes', 'changes'], $this->recordedVotes());
    }

    #[DataProvider('blockingSeverities')]
    public function testAnOldBlockingDefectInAnUnchangedLineBecomesAFollowUpAndDoesNotBlock(Severity $severity): void
    {
        $this->checkOutHead(['src/Thing.php' => "new\n", 'src/Order.php' => "return \$this->ghostTotal();\n"]);
        $shared = new Verdict(Decision::Changes, [$this->unchanged('A', $severity)], [], [])->provedBy(ApprovalProof::CheckoutRead);
        $round = $this->roundOfTwo($shared, $shared);
        $model = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Defer), new DecidedFinding('F2', Mark::Defer)]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => [], 'follow_ups' => ['F1', 'F2']]], $this->judgeCalls());
        self::assertSame(['approve', 'approve'], $this->recordedVotes());
    }

    // Without the proof an approval needs, because a reviewer that read nothing must never count as approving.
    public function testAReviewerWithoutAReadProofWhoseBlockingFindingIsDeferredVotesBlocked(): void
    {
        $this->checkOutHead(['src/Thing.php' => "new\n", 'src/Order.php' => "return \$this->ghostTotal();\n"]);
        $shared = new Verdict(Decision::Changes, [$this->unchanged('A', Severity::P2)], [], []);
        $round = $this->roundOfTwo($shared, $shared);
        $model = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Defer), new DecidedFinding('F2', Mark::Defer)]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => [], 'follow_ups' => ['F1', 'F2']]], $this->judgeCalls());
        self::assertSame(['blocked', 'blocked'], $this->recordedVotes());
    }

    public function testASharedBlockerActsInPlainCodeWhileOneAboutAnUnchangedLineSharingANameIsJudged(): void
    {
        $this->checkOutHead(['src/Thing.php' => "return \$this->total();\n", 'src/Order.php' => "return \$this->ghostTotal();\n"]);
        $local = $this->quoting('A', Severity::P1, '`$this->total()` skips the discount.');
        $old = new Finding('B', Severity::P2, 'src/Order.php', 1, null, '`$this->ghostTotal()` still reads the old total.', FixableBy::Builder, false, null, null);
        $shared = new Verdict(Decision::Changes, [$local, $old], [], [])->provedBy(ApprovalProof::CheckoutRead);
        $round = $this->roundOfTwo($shared, $shared, "diff --git a/src/Thing.php b/src/Thing.php\n@@ -1 +1 @@\n-return 0;\n+return \$this->total();\n");
        $model = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F2', Mark::Defer), new DecidedFinding('F4', Mark::Defer)]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame(['F2', 'F4'], array_column($this->askedOf($model), 0));
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F1', 'F3'], 'follow_ups' => ['F2', 'F4']]], $this->judgeCalls());
        self::assertSame(['changes', 'changes'], $this->recordedVotes());
    }

    /**
     * @return iterable<string, array{Severity, string}>
     */
    public static function blockersAboutAddedCodeOnAnUntouchedFile(): iterable
    {
        yield 'a P1 whose quote shares one name with the file' => [Severity::P1, '`Cart::applyDiscount()` has no test.'];
        yield 'a P2 whose quote shares one name with the file' => [Severity::P2, '`Cart::applyDiscount()` has no test.'];
        yield 'a P2 that also quotes the file whole' => [Severity::P2, '`CartTest` has no case for `Cart::applyDiscount()`.'];
        yield 'a P2 whose quote of the added code plain code cannot read for sure' => [Severity::P2, '`CartTest` has no case for ` applyDiscount() `.'];
    }

    // The change adds the quoted code, so the finding is about the change and must keep its veto, although the untouched test file it names holds the name of the class.
    #[DataProvider('blockersAboutAddedCodeOnAnUntouchedFile')]
    public function testAnAgreedBlockerAboutCodeTheChangeAddsKeepsItsVetoWhenItNamesAnUntouchedFile(Severity $severity, string $text): void
    {
        $this->checkOutHead(['src/Cart.php' => "public function applyDiscount(): void\n", 'tests/CartTest.php' => "final class CartTest { public function testATotal(): void { new Cart(); } }\n"]);
        $shared = new Verdict(Decision::Changes, [new Finding('A', $severity, 'tests/CartTest.php', 1, null, $text, FixableBy::Builder, false, null, null)], [], [])->provedBy(ApprovalProof::CheckoutRead);
        $round = $this->roundOfTwo($shared, $shared, "diff --git a/src/Cart.php b/src/Cart.php\n@@ -0,0 +1 @@\n+public function applyDiscount(): void\n");
        $model = new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Defer), new DecidedFinding('F2', Mark::Defer)]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame(0, $model->calls);
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => ['F1', 'F2'], 'follow_ups' => []]], $this->judgeCalls());
        self::assertSame(['changes', 'changes'], $this->recordedVotes());
    }

    // The change holds none of its names, so nothing but the named file speaks for the finding, and one name there is enough, as for a P3.
    #[DataProvider('blockingSeverities')]
    public function testABlockingFindingTheChangeSaysNothingAboutIsJudgedWhenTheNamedFileHoldsOneOfItsNames(Severity $severity): void
    {
        $this->checkOutHead(['src/Thing.php' => "new\n", 'src/Order.php' => "public function ghostTotal(int \$rate): int\n"]);

        $this->assertJudgedWithMarkers(['F1'], $this->unchanged('A', $severity));
    }

    #[DataProvider('blockingSeverities')]
    public function testABlockingFindingWhoseQuoteIsNeitherInTheChangeNorInTheNamedFileIsStillDropped(Severity $severity): void
    {
        $this->checkOutHead(['src/Order.php' => "return 0;\n", 'src/Other.php' => "ghostTotal();\n"]);

        $this->assertDroppedForItsQuote($this->unchanged('A', $severity));
    }

    #[DataProvider('blockingSeverities')]
    public function testABlockingFindingWhoseQuoteIsInNoFileOfTheHeadIsDropped(Severity $severity): void
    {
        $this->checkOutHead(['src/Thing.php' => "new\n", 'src/Order.php' => "return 0;\n"]);

        $this->assertDroppedForItsQuote($this->unchanged('A', $severity));
    }

    /**
     * @return iterable<string, array{Severity}>
     */
    public static function blockingSeverities(): iterable
    {
        yield 'P1' => [Severity::P1];
        yield 'P2' => [Severity::P2];
    }

    public function testOnlyTheP3FoundOutsideTheChangeIsMarkedAsAboutAnUnchangedLine(): void
    {
        $this->checkOutHead(['src/Thing.php' => "new\n", 'src/Order.php' => "ghostTotal();\n"]);
        $round = $this->roundReporting([$this->quoting('A', Severity::P3, '`new` hides the total.'), $this->unchanged('B', Severity::P3), $this->finding('C', Severity::P3)]);
        $model = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame(['F1', 'F2', 'F3'], array_column($this->askedOf($model), 0));
        self::assertSame(['F2'], $this->askedAsUnchangedLines($model));
    }

    public function testAP3OnAnUntouchedFileIsMarkedAlsoWhenTheChangeHoldsOneOfItsNames(): void
    {
        $this->checkOutHead(['src/Thing.php' => "return \$this->total();\n", 'src/Order.php' => "return \$this->ghostTotal();\n"]);
        $finding = new Finding('A', Severity::P3, 'src/Order.php', 1, null, '`$this->ghostTotal()` still reads the old total.', FixableBy::Builder, false, null, null);

        $this->assertJudgedWithMarkers(['F1'], $finding, "diff --git a/src/Thing.php b/src/Thing.php\n@@ -1 +1 @@\n-return 0;\n+return \$this->total();\n");
    }

    public function testAP3QuotingAnUnchangedLineOfATouchedFileIsKeptWithoutTheMarker(): void
    {
        $this->checkOutHead(['src/Thing.php' => "new\nghostTotal();\n"]);

        $this->assertJudgedWithMarkers([], $this->unchanged('A', Severity::P3, 'src/Thing.php'));
    }

    /**
     * @return iterable<string, array{string, ?SearchTarget}>
     */
    public static function findingsWithoutTheMarker(): iterable
    {
        yield 'quoting code only the change holds' => ['`new` hides the total.', null];
        yield 'without a quote' => ['The old total is still read.', null];
        yield 'with a quote plain code cannot read for sure' => ['` ghostTotal() ` still reads the old total.', null];
        yield 'naming what it searched for' => ['`ghostTotal()` still reads the old total.', new SearchTarget(SearchTargetKind::Name, 'ghostTotal')];
    }

    #[DataProvider('findingsWithoutTheMarker')]
    public function testAP3OnAnUntouchedFileWithoutASureQuoteFromItIsKeptWithoutTheMarker(string $text, ?SearchTarget $target): void
    {
        $this->checkOutHead(['src/Thing.php' => "new\n", 'src/Order.php' => "ghostTotal();\n"]);

        $this->assertJudgedWithMarkers([], new Finding('A', Severity::P3, 'src/Order.php', 1, null, $text, FixableBy::Builder, false, null, null, search_target: $target));
    }

    public function testAFindingWithoutAQuoteAndASymbolAbsentFromTheChangeReachesTheJudge(): void
    {
        $finding = new Finding('A', Severity::P1, 'src/Thing.php', 1, 'grepName', 'The command is built from user input.', FixableBy::Builder, false, null, null);
        $round = $this->roundReporting([$finding]);
        $judge = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($judge)($this->judgingOf($round));

        $asked = $judge->asked;
        self::assertInstanceOf(VerdictStepRequest::class, $asked);
        self::assertSame([['F1', 'The command is built from user input.']], $this->idsAndTexts($asked));
    }

    public function testAFindingQuotingANameAbsentFromTheChangeIsStoredWithTheRoundAsDroppedWithItsReason(): void
    {
        $round = $this->roundReporting([$this->quoting('A', Severity::P1, '`grepName` is not defined.'), $this->quoting('B', Severity::P2, '`old` is still read.')]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));

        self::assertSame(
            [['id' => 'F1', 'severity' => 'P1', 'text' => '`grepName` is not defined.', 'file' => 'src/Thing.php', 'line' => 1, 'reason' => 'none of its 1 quoted code fragments is in the change', 'nearest' => [], 'gate_gap' => false, 'kind' => 'quote']],
            $this->judgeDonePayloads()[0]['dropped'],
        );
    }

    public function testAHeldCredentialOnANearestChangedLineIsRecordedRedacted(): void
    {
        $this->checkOutThingHolding("\$thing = new Thing();\n");
        $round = $this->roundReporting([$this->quoting('A', Severity::P1, '`newThing` is not defined.')]);
        $previous = $_SERVER['APP_SECRET'] ?? null;
        $_SERVER['APP_SECRET'] = 'new';

        try {
            $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));
        } finally {
            if (null === $previous) {
                unset($_SERVER['APP_SECRET']);
            } else {
                $_SERVER['APP_SECRET'] = $previous;
            }
        }

        self::assertSame(
            [['id' => 'F1', 'severity' => 'P1', 'text' => '`newThing` is not defined.', 'file' => 'src/Thing.php', 'line' => 1, 'reason' => 'none of its 1 quoted code fragments is in the change', 'nearest' => [['quote' => '[redacted]Thing', 'lines' => [['file' => 'src/Thing.php', 'line' => 1, 'text' => '$thing = [redacted] Thing();']]]], 'gate_gap' => false, 'kind' => 'quote']],
            $this->judgeDonePayloads()[0]['dropped'],
        );
    }

    public function testAFindingDroppedForItsQuotesIsRecordedWithTheNearestChangedLines(): void
    {
        $this->checkOutThingHolding("new\n");
        $round = $this->roundReporting([$this->quoting('A', Severity::P1, '`newThing` is not defined.')]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));

        self::assertSame(
            [['id' => 'F1', 'severity' => 'P1', 'text' => '`newThing` is not defined.', 'file' => 'src/Thing.php', 'line' => 1, 'reason' => 'none of its 1 quoted code fragments is in the change', 'nearest' => [['quote' => 'newThing', 'lines' => [['file' => 'src/Thing.php', 'line' => 1, 'text' => 'new']]]], 'gate_gap' => false, 'kind' => 'quote']],
            $this->judgeDonePayloads()[0]['dropped'],
        );
    }

    public function testAFindingWithoutAQuoteAndASymbolAbsentFromTheChangeIsNotStoredAsDropped(): void
    {
        $round = $this->roundReporting([new Finding('A', Severity::P1, 'src/Thing.php', 1, 'grepName', 'The command is built from user input.', FixableBy::Builder, false, null, null)]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));

        self::assertSame([], $this->judgeDonePayloads()[0]['dropped']);
        self::assertSame(['F1'], $this->judgeDonePayloads()[0]['act']);
    }

    public function testADroppedFindingIsNeverMergedWithARealOneAtItsPlace(): void
    {
        $round = $this->roundReporting([$this->quoting('A', Severity::P1, '`grepName` is not defined.'), $this->quoting('B', Severity::P2, '`old` is still read.')]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))($this->judgingOf($round));

        self::assertSame([['id' => 'F2', 'severity' => 'P2', 'text' => '`old` is still read.', 'merged' => [], 'file' => 'src/Thing.php', 'line' => 1, 'verdict_note' => null, 'gate_gap' => false, 'title' => null, 'kind' => null, 'code_hash' => null]], $this->judgeDonePayloads()[0]['findings']);
    }

    public function testTwoFindingsTheJudgeGivesOneCauseAreRecordedAsOneEntryWithTheHigherSeverityAndTheLink(): void
    {
        $round = $this->roundReporting([$this->atLine('A', Severity::P2, 3), $this->atLine('B', Severity::P1, 5)]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Act), new DecidedFinding('F2', Mark::Act, 'F1')])))($this->judgingOf($round));

        $payload = $this->judgeDonePayloads()[0];
        self::assertSame(['F2' => 'F1'], $payload['same_cause']);
        self::assertSame([['id' => 'F1', 'severity' => 'P1', 'text' => 'Text of A.', 'merged' => ['F2'], 'file' => 'src/Thing.php', 'line' => 3, 'verdict_note' => null, 'gate_gap' => false, 'title' => null, 'kind' => null, 'code_hash' => null], ['id' => 'F2', 'severity' => 'P1', 'text' => 'Text of B.', 'merged' => [], 'file' => 'src/Thing.php', 'line' => 5, 'verdict_note' => null, 'gate_gap' => false, 'title' => null, 'kind' => null, 'code_hash' => null]], $payload['findings']);
    }

    public function testTwoFindingsInOneHunkWithDifferentCausesAreRecordedAsTwoEntries(): void
    {
        $round = $this->roundReporting([$this->atLine('A', Severity::P2, 3), $this->atLine('B', Severity::P1, 5)]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Act), new DecidedFinding('F2', Mark::Act)])))($this->judgingOf($round));

        $payload = $this->judgeDonePayloads()[0];
        self::assertSame([], $payload['same_cause']);
        self::assertSame($this->twoSeparateEntries(5), $payload['findings']);
    }

    public function testALinkBetweenFindingsOutsideOneHunkOfTheChangeIsNotRecorded(): void
    {
        $round = $this->roundReporting([$this->atLine('A', Severity::P2, 3), $this->atLine('B', Severity::P1, 12)]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Act), new DecidedFinding('F2', Mark::Act, 'F1')])))($this->judgingOf($round));

        $payload = $this->judgeDonePayloads()[0];
        self::assertSame([], $payload['same_cause']);
        self::assertSame($this->twoSeparateEntries(12), $payload['findings']);
    }

    public function testTheLinkThatWouldStretchAChainFurtherThanFiveLinesIsNotAppliedToTheRecordedEntries(): void
    {
        $round = $this->roundReporting([$this->atLine('A', Severity::P2, 1), $this->atLine('B', Severity::P2, 5), $this->atLine('C', Severity::P2, 9)]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F1', Mark::Act), new DecidedFinding('F2', Mark::Act, 'F1'), new DecidedFinding('F3', Mark::Act, 'F2')])))($this->judgingOf($round));

        $findings = $this->judgeDonePayloads()[0]['findings'];
        self::assertIsArray($findings);
        self::assertSame([['F1', 'F2', 'F3'], ['Text of A.', 'Text of B.', 'Text of C.'], [['F2'], [], []]], [array_column($findings, 'id'), array_column($findings, 'text'), array_column($findings, 'merged')]);
    }

    public function testALinkToAFindingDroppedBeforeTheJudgeIsNotRecorded(): void
    {
        $round = $this->roundReporting([$this->quoting('A', Severity::P1, '`grepName` is not defined.'), $this->atLine('B', Severity::P2, 3)]);

        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F2', Mark::Act, 'F1')])))($this->judgingOf($round));

        self::assertSame([], $this->judgeDonePayloads()[0]['same_cause']);
    }

    public function testARoundWhoseEveryFindingIsDroppedIsJudgedWithoutAskingTheJudge(): void
    {
        $round = $this->roundReporting([$this->quoting('A', Severity::P1, '`grepName` is not defined.')]);
        $judge = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($judge)($this->judgingOf($round));

        self::assertSame(0, $judge->calls);
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => [], 'follow_ups' => []]], $this->judgeCalls());
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function limitedCalls(): iterable
    {
        yield 'busy account' => [VendorAccountBusy::at('anthropic')];
        yield 'rate limit' => [new ProviderRateLimited(30, new RuntimeException('limited'))];
        yield 'transient failure' => [new ProviderFailedTransiently(new RuntimeException('down'))];
        yield 'account out' => [new VendorAccountOut(new RuntimeException('out'))];
    }

    #[DataProvider('limitedCalls')]
    public function testALimitedJudgeCallIsRetriedAndRecordsNothing(Throwable $limit): void
    {
        $round = $this->completedRound();

        try {
            $this->fixture->judge(new FailingVerdictStep($limit))($this->judgingOf($round));
            self::fail('The limited call was not reported.');
        } catch (VerdictStepLimited) {
            self::assertSame([], $this->judgeDonePayloads());
            self::assertSame(RoundState::Complete, $this->fixture->round($round->id()->toRfc4122())->state());
        }
    }

    public function testARateLimitedJudgeCallIsRetriedAfterTheProvidersReset(): void
    {
        $round = $this->completedRound();

        try {
            $this->fixture->judge(new FailingVerdictStep(new ProviderRateLimited(30, new RuntimeException('limited'))))($this->judgingOf($round));
            self::fail('The limited call was not reported.');
        } catch (VerdictStepLimited $limited) {
            self::assertSame(30_000, $limited->getRetryDelay());
        }
    }

    public function testAHeldAppSecretWithATrailingNewlineIsRedactedWhereTheJudgesTextQuotesItWithoutIt(): void
    {
        $previous = $_SERVER['APP_SECRET'] ?? null;
        $_SERVER['APP_SECRET'] = "probe-app-secret-value\n";

        try {
            $redacted = self::getContainer()->get(Redactor::class)->redact('the judge saw probe-app-secret-value in the diff');
        } finally {
            if (null === $previous) {
                unset($_SERVER['APP_SECRET']);
            } else {
                $_SERVER['APP_SECRET'] = $previous;
            }
        }

        self::assertSame('the judge saw [redacted] in the diff', $redacted);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    protected function tearDown(): void
    {
        $this->checkout?->remove();
        parent::tearDown();
    }

    private function completedRound(): ReviewRound
    {
        $round = $this->fixture->start(2);
        $findings = [$this->finding('A', Severity::P1), $this->finding('B', Severity::P2), $this->finding('C', Severity::P3)];
        $vendor = new VerdictPerRole(['Look at part 1.' => new Verdict(Decision::Changes, $findings, [], [])]);

        foreach ($this->fixture->bus->messages as $message) {
            $this->fixture->deliver($message, $vendor);
        }

        return $this->fixture->round($round->id()->toRfc4122());
    }

    // A checkout holding the file the round's diff changes, because the nearest lines are read from the checked-out file.
    private function checkOutThingHolding(string $content): void
    {
        $this->checkOutHead(['src/Thing.php' => $content]);
    }

    /**
     * @param array<string, string> $files
     */
    private function checkOutHead(array $files): void
    {
        $this->checkout = new TemporaryRepository();
        foreach ($files as $path => $content) {
            $this->checkout->commitFile($path, $content);
        }
        $this->fixture = new RoundFixture(self::getContainer(), new ConfiguredProjectModes([]), $this->checkout->path);
    }

    // On a file the round's diff does not touch, because the text of a touched file already belongs to the change.
    private function unchanged(string $id, Severity $severity, ?string $file = 'src/Order.php'): Finding
    {
        return new Finding($id, $severity, $file, 1, null, '`ghostTotal()` still reads the old total.', FixableBy::Builder, false, null, null);
    }

    private function assertDroppedForItsQuote(Finding $finding): void
    {
        $round = $this->roundReporting([$finding]);
        $model = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame(0, $model->calls);
        self::assertSame(['F1'], $this->droppedIds());
        self::assertSame([['round' => $round->id()->toRfc4122(), 'act' => [], 'follow_ups' => []]], $this->judgeCalls());
    }

    /**
     * @param list<string> $marked
     */
    private function assertJudgedWithMarkers(array $marked, Finding $finding, string $diff = RoundFixture::DIFF): void
    {
        $round = $this->roundOfTwo(new Verdict(Decision::Changes, [$finding], [], []), new Verdict(Decision::Approve, [], [], []), $diff);
        $model = new ScriptedDecision(new VerdictStepCall([]));

        $this->fixture->judge($model)($this->judgingOf($round));

        self::assertSame(['F1'], array_column($this->askedOf($model), 0));
        self::assertSame($marked, $this->askedAsUnchangedLines($model));
        self::assertSame([], $this->droppedIds());
    }

    /**
     * @return array<mixed>
     */
    private function droppedIds(): array
    {
        $dropped = $this->judgeDonePayloads()[0]['dropped'];
        self::assertIsArray($dropped);

        return array_column($dropped, 'id');
    }

    /**
     * @return list<string>
     */
    private function askedAsUnchangedLines(ScriptedDecision $model): array
    {
        $asked = $model->asked;
        self::assertInstanceOf(VerdictStepRequest::class, $asked);

        return array_map(static fn (Finding $finding): string => $finding->id, $asked->aboutUnchangedLines);
    }

    // At one place, so a finding that is dropped would otherwise be merged with the other.
    private function quoting(string $id, Severity $severity, string $text): Finding
    {
        return new Finding($id, $severity, 'src/Thing.php', 1, null, $text, FixableBy::Builder, false, null, null);
    }

    private function atLine(string $id, Severity $severity, int $line): Finding
    {
        return new Finding($id, $severity, 'src/Thing.php', $line, null, 'Text of '.$id.'.', FixableBy::Builder, false, null, null);
    }

    // One wording at any line, because reviewers who share a defect cite neighboring lines of it.
    private function sharedAt(string $id, int $line): Finding
    {
        return new Finding($id, Severity::P1, 'src/Thing.php', $line, null, 'The total skips the discount.', FixableBy::Builder, false, null, null);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function mergedOf(array $payload): array
    {
        $findings = $payload['findings'];
        self::assertIsArray($findings);

        return array_column($findings, 'merged', 'id');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function twoSeparateEntries(int $lineOfB): array
    {
        return [
            ['id' => 'F1', 'severity' => 'P2', 'text' => 'Text of A.', 'merged' => [], 'file' => 'src/Thing.php', 'line' => 3, 'verdict_note' => null, 'gate_gap' => false, 'title' => null, 'kind' => null, 'code_hash' => null],
            ['id' => 'F2', 'severity' => 'P1', 'text' => 'Text of B.', 'merged' => [], 'file' => 'src/Thing.php', 'line' => $lineOfB, 'verdict_note' => null, 'gate_gap' => false, 'title' => null, 'kind' => null, 'code_hash' => null],
        ];
    }

    private function judgingOf(ReviewRound $round): DecideRound
    {
        return new DecideRound($round->id()->toRfc4122());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function judgeCalls(): array
    {
        return array_map(static fn (array $payload): array => array_diff_key($payload, ['findings' => true, 'dropped' => true, 'same_cause' => true, 'votes' => true, 'p1_keys' => true, 'fallback' => true, 'path' => true, 'open_p2s' => true]), $this->judgeDonePayloads());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function judgeDonePayloads(): array
    {
        $events = array_filter(iterator_to_array($this->fixture->ledger()->readInOrder()), static fn (RecordedEvent $event): bool => LedgerEventKind::JudgeDone === $event->event->kind);

        return array_values(array_map(static function (RecordedEvent $event): array {
            /** @var array<string, mixed> $payload */
            $payload = json_decode($event->event->payload, true, 8, JSON_THROW_ON_ERROR);

            return $payload;
        }, $events));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function notesOf(array $payload): array
    {
        $findings = $payload['findings'];
        self::assertIsArray($findings);

        return array_column($findings, 'verdict_note', 'id');
    }

    /**
     * @return list<array{string, string}>
     */
    private function askedAbout(ReviewRound $round): array
    {
        $judge = new ScriptedDecision(new VerdictStepCall([]));
        $this->fixture->judge($judge)($this->judgingOf($round));
        $asked = $judge->asked;
        self::assertInstanceOf(VerdictStepRequest::class, $asked);

        return $this->idsAndTexts($asked);
    }

    /**
     * @return list<array{string, string}>
     */
    private function askedOf(ScriptedDecision $model): array
    {
        $asked = $model->asked;
        self::assertInstanceOf(VerdictStepRequest::class, $asked);

        return $this->idsAndTexts($asked);
    }

    /**
     * @return list<array{string, string}>
     */
    private function idsAndTexts(VerdictStepRequest $request): array
    {
        return array_map(static fn (Finding $finding): array => [$finding->id, $finding->text], $request->findings);
    }

    private function finding(string $id, Severity $severity): Finding
    {
        return new Finding($id, $severity, null, null, null, 'Text of '.$id.'.', FixableBy::Builder, false, null, null);
    }

    // With a second reviewer who approves, because reviewers who disagree send every finding to the model, while one lone reviewer agrees with itself.
    /**
     * @param list<Finding> $findings
     */
    private function roundReporting(array $findings): ReviewRound
    {
        return $this->roundOfTwo(new Verdict(Decision::Changes, $findings, [], []), new Verdict(Decision::Approve, [], [], []));
    }

    // A P3, because a lone reviewer agrees with itself and only a finding the model may defer still asks it.
    private function forTheModel(string $id): Verdict
    {
        return new Verdict(Decision::Changes, [$this->finding($id, Severity::P3)], [], []);
    }

    private function roundOfTwo(Verdict $first, Verdict $second, string $diff = RoundFixture::DIFF): ReviewRound
    {
        $round = $this->fixture->startWithDiffAtHead(RoundFixture::CHANGE, SampleIdentity::HEAD, $diff);
        $vendor = new VerdictPerRole(['Look at part 1.' => $first, 'Look at part 2.' => $second]);

        foreach ($this->fixture->bus->messages as $message) {
            $this->fixture->deliver($message, $vendor);
        }

        return $this->fixture->round($round);
    }

    // In panel order without the reviewer ids, because the ids are generated anew in every run.
    /**
     * @return list<mixed>
     */
    private function recordedVotes(): array
    {
        $votes = $this->judgeDonePayloads()[0]['votes'];
        self::assertIsArray($votes);

        return array_values($votes);
    }
}
