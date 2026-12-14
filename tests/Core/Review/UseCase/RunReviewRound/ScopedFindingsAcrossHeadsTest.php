<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\DecidedFinding;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingKind;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Mark;
use Intakt\Core\Review\Contract\PanelVerdict;
use Intakt\Core\Review\Contract\ResolvedFinding;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictsOfRound;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Domain\FindingLedger;
use Intakt\Core\Review\Domain\FindingStatus;
use Intakt\Core\Review\Domain\GoalpostRule;
use Intakt\Core\Review\Domain\ReviewSubject;
use Intakt\Core\Review\Domain\TrackedFinding;
use Intakt\Core\Review\Infrastructure\MissingCallerClaims;
use Intakt\Core\Review\Infrastructure\ProductionCallers;
use Intakt\Core\Review\Infrastructure\ScopedFindings;
use Intakt\Core\Review\UseCase\DecideRound\DecidedRounds;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use Intakt\Core\Review\UseCase\DecideRound\DecideRoundHandler;
use Intakt\Core\Review\UseCase\ReadVerdicts\VerdictsOfRoundHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\StoredFindings;
use Intakt\Plugin\Forge\Contract\HeadMove;
use Intakt\Plugin\Forge\Contract\HeadMoveKind;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\DecideRound\ScriptedDecision;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(ReviewRounds::class)]
#[CoversClass(StoredFindings::class)]
#[CoversClass(ScopedFindings::class)]
#[CoversClass(MissingCallerClaims::class)]
#[CoversClass(ProductionCallers::class)]
#[CoversClass(DecideRoundHandler::class)]
#[CoversClass(DecidedRounds::class)]
#[UsesClass(FindingLedger::class)]
#[UsesClass(TrackedFinding::class)]
#[UsesClass(GoalpostRule::class)]
#[UsesClass(Finding::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(ReviewBrief::class)]
#[UsesClass(VerdictsOfRoundHandler::class)]
#[UsesClass(PanelVerdict::class)]
final class ScopedFindingsAcrossHeadsTest extends KernelTestCase
{
    private const string REVIEWER = 'Look at part 1.';

    private const string THIRD_HEAD = 'dddddddddddddddddddddddddddddddddddddddd';

    private const string TASK = "Add the cart total.\n\n## Decisions\n\n1. The production caller of `Cart::total` moves to #12.\n2. Keep the old rounding.\n";

    private const string TASK_WITHOUT_SUCCESSOR = "Add the cart total.\n\n## Decisions\n\n1. The production caller of `Cart::total` comes later.\n2. Keep the old rounding.\n";

    private const string DIFF = "diff --git a/src/Cart.php b/src/Cart.php\n--- a/src/Cart.php\n+++ b/src/Cart.php\n@@ -1,3 +1,6 @@\n final class Cart\n {\n+    public function total(): int\n+    {\n+        return 0;\n+    }\n }\n";

    private const string MOVED_DIFF = "diff --git a/src/Cart.php b/src/Cart.php\n--- a/src/Cart.php\n+++ b/src/Cart.php\n@@ -1,3 +1,10 @@\n final class Cart\n {\n+    private int \$sum = 0;\n+\n+    public const int ZERO = 0;\n+\n+    public function total(): int\n+    {\n+        return \$this->sum;\n+    }\n }\n";

    private const string CALLER = "diff --git a/src/Checkout.php b/src/Checkout.php\n--- a/src/Checkout.php\n+++ b/src/Checkout.php\n@@ -4,3 +4,4 @@\n     public function pay(Cart \$cart): int\n     {\n+        return \$cart->total();\n     }\n";

    private const string TEST_CALLER = "diff --git a/tests/CartTest.php b/tests/CartTest.php\n--- a/tests/CartTest.php\n+++ b/tests/CartTest.php\n@@ -4,3 +4,4 @@\n     public function testTheTotalStartsAtZero(): void\n     {\n+        self::assertSame(0, (new Cart())->total());\n     }\n";

    // Names neither the class nor the method of the claim, so the quote check finds none of its quotes in the change.
    private const string UNRELATED_DIFF = "diff --git a/src/Invoice.php b/src/Invoice.php\n--- a/src/Invoice.php\n+++ b/src/Invoice.php\n@@ -1,3 +1,4 @@\n final class Invoice\n {\n+    public const int DUE_DAYS = 30;\n }\n";

    private RoundFixture $fixture;

    public function testTheMovedClaimOnANewHeadIsNotRaisedAgainAsABlocker(): void
    {
        $this->recordTheClaimAtHead();

        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::MOVED_DIFF), $this->changes([], [$this->claim('x9', 14)]));

        self::assertSame([Severity::P3], $this->countedSeverities($roundId, SampleIdentity::NEW_HEAD, self::TASK));
        self::assertSame([Severity::P2, Severity::P3], $this->storedSeverities());
    }

    public function testTheCountedVerdictOfTheMovedClaimMayStandAsApproval(): void
    {
        $this->recordTheClaimAtHead();

        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::MOVED_DIFF), $this->changes([], [$this->claim('x9', 14)]));

        self::assertTrue(array_all($this->counted($roundId, SampleIdentity::NEW_HEAD, self::TASK), static fn (PanelVerdict $panel): bool => $panel->verdict->mayCountAsApproval()));
    }

    public function testTheVerdictStepDefersTheMovedClaimSoTheVoteCountsAsApproval(): void
    {
        $this->recordTheClaimAtHead();
        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::MOVED_DIFF), $this->changes([], [$this->claim('x9', 14)]));

        $this->fixture->judge($this->judgeMarkingTheClaimAct())(new DecideRound($roundId));

        self::assertSame([[], ['approve', 'approve']], [$this->judged('act'), $this->judged('votes')]);
    }

    public function testAMovedClaimQuotingASymbolTheHeadLeavesAloneIsDeferredNotDropped(): void
    {
        $this->recordTheClaimAtHead();
        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::UNRELATED_DIFF), $this->changes([], [$this->quotedClaim('x9')]));

        $this->fixture->judge($this->judgeMarkingTheClaimAct())(new DecideRound($roundId));

        self::assertSame([[], [], ['F2'], ['approve', 'approve']], [$this->judged('act'), $this->judged('dropped'), $this->judged('follow_ups'), $this->judged('votes')]);
    }

    public function testAClaimTheDecisionsNoLongerMoveIsStillDroppedForQuotingCodeOutsideTheChange(): void
    {
        $this->recordTheClaimAtHead();
        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK_WITHOUT_SUCCESSOR, self::UNRELATED_DIFF), $this->changes([], [$this->quotedClaim('x9')]));

        $this->fixture->judge($this->judgeMarkingTheClaimAct())(new DecideRound($roundId));

        self::assertSame([[], ['F2']], [$this->judged('follow_ups'), array_column($this->judged('dropped'), 'id')]);
    }

    public function testTheVerdictStepActsOnTheClaimOnceTheDiffAddsTheProductionCaller(): void
    {
        $this->recordTheClaimAtHead();
        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::MOVED_DIFF.self::CALLER), $this->changes([], [$this->claim('x9', 14)]));

        $this->fixture->judge($this->judgeMarkingTheClaimAct())(new DecideRound($roundId));

        self::assertSame([['F2'], ['changes', 'approve']], [$this->judged('act'), $this->judged('votes')]);
    }

    public function testAMovedClaimRepeatedUnderItsOpenIdIsLoweredToo(): void
    {
        $this->recordTheClaimAtHead();

        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::MOVED_DIFF), $this->changes([], [$this->repeatedClaim('F1')]));

        self::assertSame([Severity::P3], $this->countedSeverities($roundId, SampleIdentity::NEW_HEAD, self::TASK));
        self::assertSame([Severity::P3], array_map(static fn (Finding $finding): Severity => $finding->severity, $this->fixture->findingStore()->reportedIn($this->fixture->round($roundId))));
    }

    public function testAMovedClaimRepeatedUnderItsOpenIdClosesThatIdAndStaysAsAFollowUp(): void
    {
        $this->recordTheClaimAtHead();

        $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::MOVED_DIFF), $this->changes([], [$this->repeatedClaim('F1')]));

        $stored = $this->fixture->storedFindings(RoundFixture::CHANGE);
        self::assertSame([FindingStatus::Resolved, FindingStatus::Open], array_map(static fn (TrackedFinding $tracked): FindingStatus => $tracked->status, $stored));
        self::assertSame(Severity::P3, $stored[1]->latest->severity);
    }

    public function testAClaimResolvedOnAnEarlierHeadAndRaisedAgainStaysAFollowUp(): void
    {
        $this->recordTheClaimAtHead();
        $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::DIFF), $this->changes(['F1'], [$this->other()]));

        $roundId = $this->review(self::THIRD_HEAD, $this->subject(self::TASK, self::MOVED_DIFF), $this->changes([], [$this->claim('z3', 20)]));

        self::assertSame([Severity::P3], $this->countedSeverities($roundId, self::THIRD_HEAD, self::TASK));
    }

    public function testARestartedClaimCountsAsABlockerAgainOnceTheDecisionsLoseTheSuccessorLink(): void
    {
        $restarted = $this->restartTheClaimOnTheSecondHead();

        $roundId = $this->review(self::THIRD_HEAD, $this->subject(self::TASK_WITHOUT_SUCCESSOR, self::MOVED_DIFF), $this->changes([], [$this->repeatedClaim($restarted)]));

        self::assertSame([Severity::P2], $this->countedSeverities($roundId, self::THIRD_HEAD, self::TASK_WITHOUT_SUCCESSOR));
        self::assertSame([[FindingStatus::Resolved, Severity::P2], [FindingStatus::Resolved, Severity::P3], [FindingStatus::Open, Severity::P2]], $this->ledger());
    }

    public function testAClaimTheScopeLoweredAfterAReviewersOwnP3CountsAsABlockerOnceTheLinkIsLost(): void
    {
        $this->review(SampleIdentity::HEAD, $this->subject(self::TASK, self::DIFF), $this->changes([], [$this->claim('a1', 10)->withSeverity(Severity::P3)]));
        $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::MOVED_DIFF), $this->changes(['F1'], [$this->claim('b2', 14)]));
        $lowered = array_last($this->fixture->storedFindings(RoundFixture::CHANGE));
        self::assertNotNull($lowered);

        $roundId = $this->review(self::THIRD_HEAD, $this->subject(self::TASK_WITHOUT_SUCCESSOR, self::MOVED_DIFF), $this->changes([], [$this->repeatedClaim($lowered->id)]));

        self::assertSame([Severity::P2], $this->countedSeverities($roundId, self::THIRD_HEAD, self::TASK_WITHOUT_SUCCESSOR));
    }

    public function testAReviewersOwnP3BesideAResolvedBlockerKeepsItsSeverityWithoutAnySuccessor(): void
    {
        $this->review(SampleIdentity::HEAD, $this->subject(self::TASK_WITHOUT_SUCCESSOR, self::DIFF), $this->changes([], [$this->claim('a1', 10)]));
        $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK_WITHOUT_SUCCESSOR, self::MOVED_DIFF), $this->changes(['F1'], [$this->claim('b2', 14)->withSeverity(Severity::P3)]));
        $graded = array_last($this->fixture->storedFindings(RoundFixture::CHANGE));
        self::assertNotNull($graded);

        $roundId = $this->review(self::THIRD_HEAD, $this->subject(self::TASK_WITHOUT_SUCCESSOR, self::MOVED_DIFF), $this->changes([], [$this->repeatedClaim($graded->id)]));

        self::assertSame([Severity::P3], $this->countedSeverities($roundId, self::THIRD_HEAD, self::TASK_WITHOUT_SUCCESSOR));
    }

    public function testARestartedClaimStaysAFollowUpWhileTheSuccessorLinkHolds(): void
    {
        $restarted = $this->restartTheClaimOnTheSecondHead();

        $roundId = $this->review(self::THIRD_HEAD, $this->subject(self::TASK, self::MOVED_DIFF), $this->changes([], [$this->repeatedClaim($restarted)]));

        self::assertSame([Severity::P3], $this->countedSeverities($roundId, self::THIRD_HEAD, self::TASK));
        self::assertSame([[FindingStatus::Resolved, Severity::P2], [FindingStatus::Open, Severity::P3]], $this->ledger());
    }

    public function testTheClaimIsRaisedAgainWhenTheDiffAddsTheProductionCaller(): void
    {
        $this->recordTheClaimAtHead();

        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::MOVED_DIFF.self::CALLER), $this->changes([], [$this->claim('x9', 14)]));

        self::assertSame([Severity::P2], $this->countedSeverities($roundId, SampleIdentity::NEW_HEAD, self::TASK));
    }

    public function testTheClaimIsRaisedAgainWhenTheDiffDeletesOnlyTheCommentAroundACaller(): void
    {
        $uncommenting = $this->gitDiffUncommentingTheCaller();
        $this->recordTheClaimAtHead();

        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::MOVED_DIFF.$uncommenting), $this->changes([], [$this->claim('x9', 14)]));

        $lines = explode("\n", $uncommenting);
        self::assertSame(['-        /*', '-        */'], array_values(array_filter($lines, static fn (string $line): bool => 1 === preg_match('~^[-+](?![-+]{2} )~', $line))), 'The delimiters are the only changed lines.');
        self::assertSame(['         $sum = $cart->total();'], array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, 'total'))), 'The call is a context line.');
        self::assertSame([Severity::P2], $this->countedSeverities($roundId, SampleIdentity::NEW_HEAD, self::TASK));
    }

    public function testACallerTheDiffAddsOnlyInATestKeepsTheClaimAFollowUp(): void
    {
        $this->recordTheClaimAtHead();

        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::MOVED_DIFF.self::TEST_CALLER), $this->changes([], [$this->claim('x9', 14)]));

        self::assertSame([Severity::P3], $this->countedSeverities($roundId, SampleIdentity::NEW_HEAD, self::TASK));
    }

    public function testTheClaimIsRaisedAgainWhenTheDecisionsLoseTheSuccessorLink(): void
    {
        $this->recordTheClaimAtHead();

        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK_WITHOUT_SUCCESSOR, self::MOVED_DIFF), $this->changes([], [$this->claim('x9', 14)]));

        self::assertSame([Severity::P2], $this->countedSeverities($roundId, SampleIdentity::NEW_HEAD, self::TASK_WITHOUT_SUCCESSOR));
    }

    public function testTheClaimIsRaisedAgainWhenTheOnlyDecisionFollowsAnIndentedMarkerInsideAnExample(): void
    {
        $this->recordTheClaimAtHead();
        $example = "Add the cart total.\n\n## Decisions\n\n```markdown\n    ```\n1. The production caller of `Cart::total` moves to #12.\n```\n";

        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject($example, self::MOVED_DIFF), $this->changes([], [$this->claim('x9', 14)]));

        self::assertSame([Severity::P2], $this->countedSeverities($roundId, SampleIdentity::NEW_HEAD, $example));
    }

    public function testTheMovedClaimIsLoweredWhenItsDecisionFollowsALongerClosingFence(): void
    {
        $this->recordTheClaimAtHead();
        $example = "Add the cart total.\n\n## Decisions\n\n```markdown\n1. An example.\n  `````\n\n1. The production caller of `Cart::total` moves to #12.\n";

        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject($example, self::MOVED_DIFF), $this->changes([], [$this->claim('x9', 14)]));

        self::assertSame([Severity::P3], $this->countedSeverities($roundId, SampleIdentity::NEW_HEAD, $example));
    }

    public function testTheClaimIsRaisedAgainWhenTheDecisionsNameAnotherSuccessor(): void
    {
        $this->recordTheClaimAtHead();
        $renumbered = str_replace('#12', '#13', self::TASK);

        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject($renumbered, self::MOVED_DIFF), $this->changes([], [$this->claim('x9', 14)]));

        self::assertSame([Severity::P2], $this->countedSeverities($roundId, SampleIdentity::NEW_HEAD, $renumbered));
    }

    public function testTheSameClaimOnAnotherSymbolStillBlocks(): void
    {
        $this->recordTheClaimAtHead();
        $elsewhere = new Finding('x9', Severity::P2, 'src/Cart.php', 14, 'Cart::count', 'No production code calls Cart::count.', FixableBy::Builder, false, 'No overengineering', null);

        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::MOVED_DIFF), $this->changes([], [$elsewhere]));

        self::assertSame([Severity::P2], $this->countedSeverities($roundId, SampleIdentity::NEW_HEAD, self::TASK));
    }

    public function testADefectOnTheMovedSymbolStillBlocks(): void
    {
        $this->recordTheClaimAtHead();
        $defect = new Finding('x9', Severity::P2, 'src/Cart.php', 14, 'Cart::total', 'Cart::total is never called with the discount, so it overcharges.', FixableBy::Builder, false, 'No overengineering', null, kind: FindingKind::Logic);

        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::MOVED_DIFF), $this->changes([], [$defect]));

        self::assertSame([Severity::P2], $this->countedSeverities($roundId, SampleIdentity::NEW_HEAD, self::TASK));
    }

    public function testAClaimNoEarlierRoundRecordedIsLeftToTheReviewer(): void
    {
        $this->review(SampleIdentity::HEAD, $this->subject(self::TASK, self::DIFF), $this->changes([], [$this->other()]));

        $roundId = $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::MOVED_DIFF), $this->changes([], [$this->claim('x9', 14)]));

        self::assertSame([Severity::P2], $this->countedSeverities($roundId, SampleIdentity::NEW_HEAD, self::TASK));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function recordTheClaimAtHead(): void
    {
        $this->review(SampleIdentity::HEAD, $this->subject(self::TASK, self::DIFF), $this->changes([], [$this->claim('a1', 10)]));
    }

    // From git itself, so the hunk is the one a real head that removes only the comment delimiters produces.
    private function gitDiffUncommentingTheCaller(): string
    {
        $repository = new TemporaryRepository();
        $body = "<?php\n\nfinal class Checkout\n{\n    public function pay(Cart \$cart): int\n    {\n        \$sum = 0;\n%s        \$sum = \$cart->total();\n%s        return \$sum;\n    }\n}\n";

        try {
            $base = $repository->commitFile('src/Checkout.php', sprintf($body, "        /*\n", "        */\n"));
            $head = $repository->commitFile('src/Checkout.php', sprintf($body, '', ''));

            return $repository->diff($base, $head);
        } finally {
            $repository->remove();
        }
    }

    // As a reviewer that follows the persistent-id instructions would, because the scope then resolves the open id and starts the claim again as a P3 the goalpost rule would keep.
    private function restartTheClaimOnTheSecondHead(): string
    {
        $this->recordTheClaimAtHead();
        $this->review(SampleIdentity::NEW_HEAD, $this->subject(self::TASK, self::MOVED_DIFF), $this->changes([], [$this->repeatedClaim('F1')]));
        $restarted = array_last($this->fixture->storedFindings(RoundFixture::CHANGE));
        self::assertNotNull($restarted);

        return $restarted->id;
    }

    /**
     * @return list<array{FindingStatus, Severity}>
     */
    private function ledger(): array
    {
        return array_map(static fn (TrackedFinding $tracked): array => [$tracked->status, $tracked->latest->severity], $this->fixture->storedFindings(RoundFixture::CHANGE));
    }

    private function subject(string $task, string $diff): ReviewSubject
    {
        return new ReviewSubject('alpha', __DIR__, $task, $diff);
    }

    private function claim(string $id, int $line): Finding
    {
        return new Finding($id, Severity::P2, 'src/Cart.php', $line, 'Cart::total', 'No production code calls Cart::total at line '.$line.'.', FixableBy::Builder, false, 'No overengineering', null, kind: FindingKind::TidyUp);
    }

    /**
     * @param list<string>  $resolved
     * @param list<Finding> $findings
     */
    private function changes(array $resolved, array $findings): Verdict
    {
        return new Verdict(Decision::Changes, $findings, array_map(static fn (string $id): ResolvedFinding => new ResolvedFinding($id), $resolved), []);
    }

    private function review(string $head, ReviewSubject $subject, Verdict $verdict): string
    {
        $queue = new RecordingBus();
        $roundId = $this->fixture->startSubjectAtHead($subject, $head, $queue);
        $vendor = new VerdictPerRole([self::REVIEWER => $verdict]);

        foreach ($queue->messages as $message) {
            $this->fixture->deliver($message, $vendor);
        }

        return $roundId;
    }

    /**
     * @return list<Severity>
     */
    private function countedSeverities(string $roundId, string $head, string $task): array
    {
        $findings = array_merge(...array_map(static fn (PanelVerdict $panel): array => $panel->verdict->findings, $this->counted($roundId, $head, $task)));

        return array_map(static fn (Finding $finding): Severity => $finding->severity, $findings);
    }

    /**
     * @return list<PanelVerdict>
     */
    private function counted(string $roundId, string $head, string $task): array
    {
        return $this->fixture->verdictsOf(new VerdictsOfRound($roundId, $this->fixture->identityFor($task, $head), new HeadMove(HeadMoveKind::Unmoved, new Paths())))->counting;
    }

    /**
     * @return list<Severity>
     */
    private function storedSeverities(): array
    {
        return array_map(static fn (TrackedFinding $tracked): Severity => $tracked->latest->severity, $this->fixture->storedFindings(RoundFixture::CHANGE));
    }

    // Act on the second round's claim (F2 in the ledger), as a verdict step that ignores the decisions would.
    private function judgeMarkingTheClaimAct(): ScriptedDecision
    {
        return new ScriptedDecision(new VerdictStepCall([new DecidedFinding('F2', Mark::Act)]));
    }

    // From the round's judge_done entry, the values only, because the reviewer ids are generated anew in every run.
    /**
     * @return list<mixed>
     */
    private function judged(string $field): array
    {
        $done = array_values(array_filter(iterator_to_array($this->fixture->ledger()->readInOrder()), static fn (RecordedEvent $event): bool => LedgerEventKind::JudgeDone === $event->event->kind));
        self::assertCount(1, $done);
        $payload = json_decode($done[0]->event->payload, true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertIsArray($payload[$field]);

        return array_values($payload[$field]);
    }

    private function repeatedClaim(string $id): Finding
    {
        return new Finding($id, Severity::P2, 'src/Cart.php', 14, 'Cart::total', 'No production code calls Cart::total yet.', FixableBy::Builder, true, 'No overengineering', null, kind: FindingKind::TidyUp);
    }

    private function quotedClaim(string $id): Finding
    {
        return new Finding($id, Severity::P2, 'src/Cart.php', 14, 'Cart::total', 'No production code calls `Cart::total` yet.', FixableBy::Builder, false, 'No overengineering', null, kind: FindingKind::TidyUp);
    }

    private function other(): Finding
    {
        return new Finding('y1', Severity::P2, 'src/Cart.php', 3, 'Cart', 'The class has no docblock types.', FixableBy::Builder, false, 'Comments say why, never what', null);
    }
}
