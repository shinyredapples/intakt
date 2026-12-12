<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\DecideRound;

use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\BudgetOutcome;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\EscalationStillPending;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingKind;
use Intakt\Core\Review\Contract\FindingTag;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\FlagProjectAsReplay;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\TaskHandedOverAtReviewBudget;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Domain\CountedVotes;
use Intakt\Core\Review\Domain\ReviewedHeadBudget;
use Intakt\Core\Review\UseCase\DecideRound\DecidedRounds;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\BudgetHandOvers;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalationsOfChange;
use Intakt\Core\Review\UseCase\MarkReplay\FlagProjectAsReplayHandler;
use Intakt\Core\Review\UseCase\ReviewChange\RoundDecision;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Tests\Core\Review\UseCase\EscalateRecurringP1\BeforeEachReadMentioning;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(DecidedRounds::class)]
#[CoversClass(CountedVotes::class)]
#[CoversClass(RoundLedger::class)]
#[CoversClass(VerdictStepDone::class)]
#[CoversClass(EscalationsOfChange::class)]
#[CoversClass(TaskHandedOverAtReviewBudget::class)]
#[CoversClass(BudgetHandOvers::class)]
#[CoversClass(RoundDecision::class)]
#[UsesClass(FlagProjectAsReplayHandler::class)]
#[UsesClass(FlagProjectAsReplay::class)]
#[UsesClass(ReviewedHeadBudget::class)]
#[UsesClass(RoundLedgerReading::class)]
final class ReviewedHeadBudgetRoundTest extends KernelTestCase
{
    private const string CHANGE = 'https://github.com/acme/widgets/pull/7';

    private RoundFixture $fixture;

    public function testOnlyTheThirdReviewedHeadOfAnUntaggedP1RejectionIsMergeEligible(): void
    {
        $rounds = array_map(fn (int $head): string => $this->judgedRoundAt($head, $this->rejection($this->finding($head))), [1, 2, 3]);

        self::assertSame([null, null, BudgetOutcome::Merge], array_map($this->budgetOf(...), $rounds));
        self::assertNull($this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::CHANGE));
    }

    public function testATaggedP1WithAReproducingInputHandsTheFifthReviewedHeadToTheMaintainer(): void
    {
        $rounds = array_map(fn (int $head): string => $this->judgedRoundAt($head, $this->rejection($this->finding($head, [FindingTag::Security], $this->probe()))), [1, 2, 3, 4, 5]);

        self::assertSame([null, null, null, null, BudgetOutcome::HandOver], array_map($this->budgetOf(...), $rounds));

        $this->expectException(TaskHandedOverAtReviewBudget::class);

        $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::CHANGE);
    }

    public function testATaggedP1WithoutEvidenceMakesTheFifthReviewedHeadMergeEligible(): void
    {
        $rounds = array_map(fn (int $head): string => $this->judgedRoundAt($head, $this->rejection($this->finding($head, [FindingTag::DataLoss]))), [1, 2, 3, 4, 5]);

        self::assertSame([null, null, null, null, BudgetOutcome::Merge], array_map($this->budgetOf(...), $rounds));
    }

    public function testASecondRoundOnTheSameHeadDoesNotSpendAReviewedHead(): void
    {
        $rounds = array_map(fn (int $head): string => $this->judgedRoundAt($head, $this->rejection($this->finding($head))), [1, 2, 2]);

        self::assertSame([null, null, null], array_map($this->budgetOf(...), $rounds));
    }

    public function testAHeadOnWhichEveryCodeReviewerWasBlockedDoesNotSpendAReviewedHead(): void
    {
        $this->judgedRoundAt(1, ['Look at part 1.' => Verdict::unreadApproval(), 'Look at part 2.' => Verdict::unreadApproval()]);
        $rounds = array_map(fn (int $head): string => $this->judgedRoundAt($head, $this->rejection($this->finding($head))), [2, 3]);

        self::assertSame([null, null], array_map($this->budgetOf(...), $rounds));
    }

    public function testAnApprovalOnTheThirdReviewedHeadRecordsNoBudgetOutcome(): void
    {
        $this->judgedRoundAt(1, $this->rejection($this->finding(1)));
        $this->judgedRoundAt(2, $this->rejection($this->finding(2)));

        self::assertNull($this->budgetOf($this->judgedRoundAt(3, [])));
    }

    // Decided as the published verdict decides it, so a replay that the loop never counts as a review spends no budget either.
    public function testAReplayRejectionOnTheThirdHeadSpendsNoBudget(): void
    {
        $this->judgedRoundAt(1, $this->rejection($this->finding(1)));
        $this->judgedRoundAt(2, $this->rejection($this->finding(2)));
        new FlagProjectAsReplayHandler($this->fixture->entities)(new FlagProjectAsReplay('alpha'));

        self::assertNull($this->budgetOf($this->judgedRoundAt(3, $this->rejection($this->finding(3)))));
    }

    // Under a majority quorum two approvals carry the round, but the act list still holds the P1, so the loop publishes changes and the head is a reviewed rejection.
    public function testAMajorityApprovalWithAP1InTheActListSpendsTheBudget(): void
    {
        $rounds = array_map(fn (int $head): string => $this->judgedRoundAt($head, $this->rejection($this->finding($head)), QuorumPolicy::Majority), [1, 2, 3]);

        self::assertSame([null, null, BudgetOutcome::Merge], array_map($this->budgetOf(...), $rounds));
    }

    public function testAMajorityApprovalWithOnlyAP2InTheActListSpendsNoBudget(): void
    {
        $rounds = array_map(fn (int $head): string => $this->judgedRoundAt($head, $this->rejection($this->p2($head)), QuorumPolicy::Majority), [1, 2, 3]);

        self::assertSame([null, null, null], array_map($this->budgetOf(...), $rounds));
    }

    public function testAReplayEarlierInTheHistoryIsNoReviewedHead(): void
    {
        new FlagProjectAsReplayHandler($this->fixture->entities)(new FlagProjectAsReplay('alpha'));
        $this->judgedRoundAt(1, $this->rejection($this->finding(1)));
        $this->fixture->entities->getConnection()->delete('review_replay_project', ['project' => 'alpha']);
        $this->judgedRoundAt(2, $this->rejection($this->finding(2)));

        self::assertNull($this->budgetOf($this->judgedRoundAt(3, $this->rejection($this->finding(3)))));
    }

    public function testALaterApprovingRoundOnTheHandedOverHeadStillRefusesTheBuild(): void
    {
        foreach ([1, 2, 3, 4, 5] as $head) {
            $this->judgedRoundAt($head, $this->rejection($this->finding($head, [FindingTag::Security], $this->probe())));
        }

        $this->judgedRoundAt(5, []);

        $this->expectException(TaskHandedOverAtReviewBudget::class);

        $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::CHANGE);
    }

    public function testTheRecordedVerdictStepLeavesOutAnUnsetBudgetAndNamesAHandOver(): void
    {
        $rounds = array_map(fn (int $head): string => $this->judgedRoundAt($head, $this->rejection($this->finding($head, [FindingTag::Security], $this->probe()))), [1, 2, 3, 4, 5]);

        self::assertSame([false, 'hand_over'], [array_key_exists('budget', $this->storedJudgeDone($rounds[0])), $this->storedJudgeDone($rounds[4])['budget'] ?? null]);
    }

    public function testTheRefusalForTheMaintainerIsReadWhileTheHandedOverHeadIsTheLatest(): void
    {
        foreach ([1, 2, 3, 4, 5] as $head) {
            $this->judgedRoundAt($head, $this->rejection($this->finding($head, [FindingTag::Security], $this->probe())));
        }

        self::assertTrue($this->fixture->escalationsOfChange()->handedOverAtReviewBudget('alpha', self::CHANGE, $this->head(5)));
    }

    public function testNoRefusalForTheMaintainerIsReadForAHeadNewerThanTheLatestRound(): void
    {
        foreach ([1, 2, 3, 4, 5] as $head) {
            $this->judgedRoundAt($head, $this->rejection($this->finding($head, [FindingTag::Security], $this->probe())));
        }

        self::assertFalse($this->fixture->escalationsOfChange()->handedOverAtReviewBudget('alpha', self::CHANGE, $this->head(6)));
    }

    public function testNoRefusalForTheMaintainerIsReadAtAMergeEligibleBudget(): void
    {
        foreach ([1, 2, 3] as $head) {
            $this->judgedRoundAt($head, $this->rejection($this->finding($head)));
        }

        self::assertFalse($this->fixture->escalationsOfChange()->handedOverAtReviewBudget('alpha', self::CHANGE, $this->head(3)));
    }

    public function testANewHeadAfterTheHandOverReleasesTheRefusalForTheMaintainer(): void
    {
        foreach ([1, 2, 3, 4, 5] as $head) {
            $this->judgedRoundAt($head, $this->rejection($this->finding($head, [FindingTag::Concurrency], $this->probe())));
        }

        $this->fixture->startAtHead(self::CHANGE, $this->head(6));

        self::assertFalse($this->fixture->escalationsOfChange()->handedOverAtReviewBudget('alpha', self::CHANGE, $this->head(6)));
    }

    // Refused, not accepted, because a rework built on a head that cannot be compared could be the one the budget handed over.
    public function testARoundWhoseHeadCannotBeReadLeavesTheReworkPending(): void
    {
        $this->judgedRoundAt(1, $this->rejection($this->finding(1)));
        $this->fixture->entities->getConnection()->executeStatement("UPDATE review_round SET verdict_identity = 'broken'");
        $this->fixture->entities->clear();

        $this->expectException(EscalationStillPending::class);

        $this->fixture->escalationsOfChange()->handedOverAtReviewBudget('alpha', self::CHANGE, $this->head(1));
    }

    public function testAVerdictStepRowOnTheLatestHeadThatCannotBeReadLeavesTheReworkPending(): void
    {
        $round = $this->judgedRoundAt(1, $this->rejection($this->finding(1)));
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::JudgeDone, '{"round":"'.$round.'","act":"broken"}'))->succeeded());

        $this->expectException(EscalationStillPending::class);

        $this->fixture->escalationsOfChange()->handedOverAtReviewBudget('alpha', self::CHANGE, $this->head(1));
    }

    public function testAVerdictStepRowOnAnOlderHeadThatCannotBeReadLeavesNoHandOver(): void
    {
        $older = $this->judgedRoundAt(1, $this->rejection($this->finding(1)));
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::JudgeDone, '{"round":"'.$older.'","act":"broken"}'))->succeeded());
        $this->judgedRoundAt(2, $this->rejection($this->finding(2)));

        self::assertFalse($this->fixture->escalationsOfChange()->handedOverAtReviewBudget('alpha', self::CHANGE, $this->head(2)));
    }

    // The hand-over is recorded by a newer round on the checked head after the rounds were read, because that round's events name an id the first read did not choose.
    public function testAHandOverRecordedByARoundOpenedDuringTheReadRefusesTheRework(): void
    {
        foreach ([1, 2, 3, 4] as $head) {
            $this->judgedRoundAt($head, $this->rejection($this->finding($head, [FindingTag::Security], $this->probe())));
        }

        $this->judgedRoundAt(5, ['Look at part 1.' => Verdict::unreadApproval(), 'Look at part 2.' => Verdict::unreadApproval()]);
        $ledger = new BeforeEachReadMentioning($this->fixture->ledger(), function (int $read): void {
            if (1 === $read) {
                self::assertSame(BudgetOutcome::HandOver, $this->budgetOf($this->judgedRoundAt(5, $this->rejection($this->finding(5, [FindingTag::Security], $this->probe())))));
            }
        });

        self::assertTrue($this->fixture->escalationsOfChange($ledger)->handedOverAtReviewBudget('alpha', self::CHANGE, $this->head(5)));
    }

    public function testAChangeThatKeepsOpeningRoundsOnTheCheckedHeadLeavesTheReworkPending(): void
    {
        $this->judgedRoundAt(1, $this->rejection($this->finding(1)));
        $ledger = new BeforeEachReadMentioning($this->fixture->ledger(), function (): void {
            $this->fixture->startAtHead(self::CHANGE, $this->head(1));
        });

        $this->expectException(EscalationStillPending::class);

        $this->fixture->escalationsOfChange($ledger)->handedOverAtReviewBudget('alpha', self::CHANGE, $this->head(1));
    }

    public function testANewHeadAfterTheHandOverReleasesTheBuild(): void
    {
        foreach ([1, 2, 3, 4, 5] as $head) {
            $this->judgedRoundAt($head, $this->rejection($this->finding($head, [FindingTag::Concurrency], $this->probe())));
        }

        $this->fixture->startAtHead(self::CHANGE, $this->head(6));

        self::assertNull($this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::CHANGE));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    // A new id, text and file on each head, so no P1 recurs in one place and the recurring-P1 route stays out of the way.
    /**
     * @param list<FindingTag> $tags
     */
    private function finding(int $head, array $tags = [], ?Evidence $evidence = null): Finding
    {
        return new Finding(
            'N'.$head,
            Severity::P1,
            sprintf('src/Part%d.php', $head),
            3,
            null,
            sprintf('Part %d loses the order.', $head),
            FixableBy::Developer,
            false,
            'The task asks for the order.',
            $evidence,
            kind: FindingKind::Logic,
            tags: $tags,
        );
    }

    private function p2(int $head): Finding
    {
        return new Finding('N'.$head, Severity::P2, sprintf('src/Part%d.php', $head), 3, null, sprintf('Part %d names a variable badly.', $head), FixableBy::Developer, false, 'The task asks for clear names.', null, kind: FindingKind::Logic);
    }

    // Only the second reviewer asks for changes, with a proof that it read the change, because a dissent without that proof does not count as a reviewed rejection.
    /**
     * @return array<string, Verdict>
     */
    private function rejection(Finding $finding): array
    {
        return ['Look at part 2.' => new Verdict(Decision::Changes, [$finding], [], [])->provedBy(ApprovalProof::CheckoutRead)];
    }

    // Every reviewer approves unless the test names its verdict; only this round's messages are delivered and judged, because the earlier rounds' messages were judged already.
    /**
     * @param array<string, Verdict> $verdicts
     */
    private function judgedRoundAt(int $head, array $verdicts, ?QuorumPolicy $quorum = null): string
    {
        $vendor = new VerdictPerRole($verdicts);
        $sent = count($this->fixture->bus->messages);
        $judged = count($this->fixture->judgings());
        $roundId = $quorum instanceof QuorumPolicy ? $this->fixture->startAtHeadUnder(self::CHANGE, $this->head($head), $quorum) : $this->fixture->startAtHead(self::CHANGE, $this->head($head));

        foreach (array_slice($this->fixture->bus->messages, $sent) as $message) {
            $this->fixture->deliver($message, $vendor);
        }

        foreach (array_slice($this->fixture->judgings(), $judged) as $judging) {
            $this->fixture->judge($vendor)($judging);
        }

        return $roundId;
    }

    private function head(int $number): string
    {
        return str_repeat(dechex($number), 40);
    }

    private function probe(): Evidence
    {
        return new Evidence('tests/OrderProbeTest.php', 'FAILURES! Tests: 1, Assertions: 1, Failures: 1.');
    }

    private function budgetOf(string $roundId): ?BudgetOutcome
    {
        $done = new RoundLedgerReading($this->fixture->ledger(), $this->fixture->ledgerPayloads(), new ConfiguredPrices([]))->judgeDoneOf($roundId);
        self::assertInstanceOf(VerdictStepDone::class, $done);

        return $done->budget;
    }

    /**
     * @return array<mixed>
     */
    private function storedJudgeDone(string $roundId): array
    {
        $row = array_find([...$this->fixture->ledger()->readMentioning(new Mentions($roundId))], static fn (RecordedEvent $recorded): bool => LedgerEventKind::JudgeDone === $recorded->event->kind);
        self::assertInstanceOf(RecordedEvent::class, $row);
        $payload = json_decode($row->event->payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }
}
