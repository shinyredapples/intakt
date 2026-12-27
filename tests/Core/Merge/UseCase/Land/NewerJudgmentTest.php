<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\Land;

use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\UseCase\Land\LandingHeld;
use Intakt\Core\Merge\UseCase\Land\LandingReadiness;
use Intakt\Core\Merge\UseCase\Land\MainPush;
use Intakt\Core\Merge\UseCase\Land\NewerJudgment;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\BudgetOutcome;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingTag;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\HeadJudgments;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Infrastructure\StoredHeadJudgments;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Merge\LandingWorld;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

// The real judging, hand-off and landing job on one database, because the refusal must follow from what an install stores; the verdicts are scripted and the forge is simulated, so each test forces the moment of the later judgment.
#[Group('persistence')]
#[CoversClass(NewerJudgment::class)]
#[CoversClass(StoredHeadJudgments::class)]
#[CoversClass(LandingReadiness::class)]
#[CoversClass(MainPush::class)]
#[CoversClass(LandingRefusal::class)]
final class NewerJudgmentTest extends KernelTestCase
{
    // Spelled as a forge may list it, because a round stores the address in lower case.
    private const string PULL = 'https://github.com/Acme/Widgets/pull/7';

    private const string HEAD = '5555555555555555555555555555555555555555';

    private const string MERGED = '9999999999999999999999999999999999999999';

    private const string REFUSED = 'landing_refused alpha '.self::PULL.' review_changed';

    private LandingRig $rig;

    private RoundFixture $review;

    private int $findings = 0;

    public function testAQueuedHeadJudgedHandOverBeforeItsLandingIsRefusedAndMainStays(): void
    {
        $this->queuedByIntaktOnAMerge();
        $this->judgedHandOver();

        $this->rig->runQueuedJobs();

        self::assertSame([
            'landing_slot_taken alpha '.self::PULL,
            self::REFUSED,
            'landing_slot_released alpha '.self::PULL.' no_longer_ready',
        ], $this->rig->lines());
        self::assertSame([[], [], null, []], [$this->rig->world->prepared, $this->rig->world->moved, $this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
    }

    // The third read of main is the last look at the forge before the push, so only the check beside the recorded attempt can still see the judgment.
    public function testAHeadJudgedHandOverDuringTheLastReadBeforeThePushIsRefusedAndMainStays(): void
    {
        $this->queuedByIntaktOnAMerge();
        $reads = 0;
        $this->rig->world->mainTip = function () use (&$reads): string {
            if (3 === ++$reads) {
                $this->judgedHandOver();
            }

            return LandingWorld::MAIN;
        };

        $this->rig->runQueuedJobs();

        self::assertSame(3, $reads);
        $this->assertRefused();
    }

    public function testAHeadJudgedHandOverWhileItsMergeOfMainWaitsForCiIsRefusedAndMainStays(): void
    {
        $this->rig->world->preparing = static fn (BranchMerge $merge): PreparedMerge => new PreparedMerge($merge->project, $merge->branch, $merge->head, self::MERGED);
        $this->queuedByIntaktOnAMerge();
        $job = $this->rig->queued[0];
        self::assertInstanceOf(LandingHeld::class, $this->rig->deliver($job));

        $this->judgedHandOver();
        $this->rig->world->mergedCi = [CiRunState::Succeeded];
        $this->rig->deliver($job);

        $this->assertRefused();
    }

    public function testAQueuedHeadALaterRoundApprovesNoLongerLandsOnItsMerge(): void
    {
        $this->queuedByIntaktOnAMerge();
        self::assertNull($this->judgedAgain(new VerdictPerRole([])));

        $this->rig->runQueuedJobs();

        $this->assertRefused();
    }

    public function testAQueuedHeadALaterRoundMergesAgainLands(): void
    {
        $this->queuedByIntaktOnAMerge();
        self::assertSame(BudgetOutcome::Merge, $this->judgedAgain($this->rejection()));

        $this->rig->runQueuedJobs();

        $this->assertLanded();
    }

    public function testAQueuedHeadWhoseLaterJudgmentCannotBeReadIsRefused(): void
    {
        $this->queuedByIntaktOnAMerge();
        self::assertSame(BudgetOutcome::Merge, $this->judgedAgain($this->rejection()));
        $this->damage($this->newestJudgment(), '/"budget":"merge"/', '"budget":"soon"');

        $this->rig->runQueuedJobs();

        $this->assertRefused();
    }

    #[TestWith(['/"round":"[^"]+"/', '"round":7'])]
    #[TestWith(['/"round":"[^"]+",/', ''])]
    #[TestWith(['/^\{/', '['])]
    public function testAQueuedHeadWhoseLaterJudgmentDoesNotSayItsRoundIsRefused(string $part, string $damaged): void
    {
        $this->queuedByIntaktOnAMerge();
        $this->judgedHandOver();
        $this->damage($this->newestJudgment(), $part, $damaged);

        $this->rig->runQueuedJobs();

        $this->assertRefused();
    }

    public function testAQueuedHeadWhoseLaterRoundHasNoStoredJudgmentIsRefused(): void
    {
        $this->queuedByIntaktOnAMerge();
        $this->judgedHandOver();
        $this->loseTheNewestJudgment();

        $this->rig->runQueuedJobs();

        $this->assertRefused();
    }

    // Nothing says when the lost judgment fell, so only a judgment that can be read settles whether the head may land.
    public function testAHeadWhoseJudgmentIsLostLandsOnlyAfterAnotherRoundMergesIt(): void
    {
        $this->queuedByIntaktOnAMerge();
        $this->judgedHandOver();
        $this->loseTheNewestJudgment();
        $this->rig->runQueuedJobs();
        $this->rig->clock->modify('2026-12-19 10:06:00');
        $this->rig->hand('alpha', self::PULL, self::HEAD);
        $this->rig->runQueuedJobs();
        $this->assertRefused();

        self::assertSame(BudgetOutcome::Merge, $this->judgedAgain($this->rejection()));
        $this->rig->hand('alpha', self::PULL, self::HEAD);
        $this->rig->runQueuedJobs();

        $this->assertLanded();
    }

    public function testAQueuedHeadALaterRoundApprovesIsRefusedWhenItsEarlierJudgmentCannotBeRead(): void
    {
        $this->queuedByIntaktOnAMerge();
        $this->damage($this->newestJudgment(), '/"budget":"merge"/', '"budget":"soon"');
        self::assertNull($this->judgedAgain(new VerdictPerRole([])));

        $this->rig->runQueuedJobs();

        $this->assertRefused();
    }

    public function testARoundWithADamagedIdentityDoesNotKeepAQueuedHeadFromLanding(): void
    {
        $this->queuedByIntaktOnAMerge();
        self::assertSame(1, $this->rig->connection()->executeStatement("UPDATE review_round SET verdict_identity = 'damaged' WHERE round_number = 1"));

        $this->rig->runQueuedJobs();

        $this->assertLanded();
    }

    public function testAnApprovedHeadAPersonHandedOverIsRefusedOnceALaterRoundHandsItOver(): void
    {
        $this->rejectedBelowTheBudget();
        self::assertNull($this->judge(self::HEAD, new VerdictPerRole([])));
        $this->rig->hand('alpha', self::PULL, self::HEAD);
        $this->judgedHandOver();

        $this->rig->runQueuedJobs();

        $this->assertRefused();
    }

    public function testAHeadAPersonHandedOverThatNeverHadAMergeLandsAfterAnotherRoundWithoutAnOutcome(): void
    {
        self::assertNull($this->judge(self::HEAD, new VerdictPerRole([])));
        $this->rig->hand('alpha', self::PULL, self::HEAD);
        self::assertNull($this->judgedAgain(new VerdictPerRole([])));

        $this->rig->runQueuedJobs();

        $this->assertLanded();
    }

    // Kept in whole seconds, so a judgment in the second of the hand-over may be the later one.
    #[TestWith(['2026-12-19 10:05:00', false])]
    #[TestWith(['2026-12-19 10:05:01', true])]
    public function testAPersonWhoHandsTheHeadOverAfterTheLaterJudgmentDecidesOverIt(string $handedAt, bool $lands): void
    {
        $this->queuedByIntaktOnAMerge();
        $this->judgedHandOver();
        $this->rig->runQueuedJobs();
        self::assertSame([], $this->rig->world->moved);

        $this->rig->clock->modify($handedAt);
        $this->rig->hand('alpha', self::PULL, self::HEAD);
        $this->rig->runQueuedJobs();

        self::assertCount($lands ? 1 : 0, $this->rig->world->moved);
    }

    public function testOnlyAJudgmentOfTheSameCommitOfTheSameChangeWithdrawsAMerge(): void
    {
        $this->queuedByIntaktOnAMerge();
        $this->judgedHandOver();
        $judgments = self::getContainer()->get(HeadJudgments::class);

        self::assertSame('2026-12-19 10:05:00', $judgments->mergeWithdrawnAt('alpha', self::PULL.'/', self::HEAD)?->format('Y-m-d H:i:s'));
        self::assertNull($judgments->mergeWithdrawnAt('alpha', self::PULL, LandingRig::FIRST));
        self::assertNull($judgments->mergeWithdrawnAt('alpha', self::PULL.'1', self::HEAD));
        self::assertNull($judgments->mergeWithdrawnAt('beta', self::PULL, self::HEAD));
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
        $this->review = new RoundFixture(self::getContainer());
        $this->review->clock->modify('2026-12-19 09:30:00');
    }

    // Through the real hand-off, so the head waits exactly as an install queues it.
    private function queuedByIntaktOnAMerge(): void
    {
        $this->rejectedBelowTheBudget();
        self::assertSame(BudgetOutcome::Merge, $this->judge(self::HEAD, $this->rejection()));
        $this->review->list(self::PULL, self::HEAD);
        $this->rig->world->pullHeads[self::PULL] = self::HEAD;
        $this->review->handOff($this->review->queuedHandOffs()[0], $this->rig->queue());

        self::assertSame(self::PULL, $this->rig->holderOf('alpha'));
    }

    // Four heads, because a tagged finding extends the budget to five.
    private function rejectedBelowTheBudget(): void
    {
        foreach ([1, 2, 3, 4] as $head) {
            self::assertNull($this->judge(str_repeat((string) $head, 40), $this->rejection()));
        }
    }

    private function judgedHandOver(): void
    {
        self::assertSame(BudgetOutcome::HandOver, $this->judgedAgain($this->rejection(new Evidence('tests/LeakProbeTest.php', 'FAILURES!'))));
    }

    private function judgedAgain(VerdictPerRole $vendor): ?BudgetOutcome
    {
        $this->review->clock->modify('2026-12-19 10:05:00');

        return $this->judge(self::HEAD, $vendor);
    }

    private function newestJudgment(): string
    {
        $newest = $this->rig->connection()->fetchOne("SELECT payload FROM ledger_event WHERE kind = 'judge_done' ORDER BY position DESC LIMIT 1");
        self::assertIsString($newest);

        return $newest;
    }

    private function damage(string $judgment, string $part, string $damaged): void
    {
        $payload = preg_replace($part, $damaged, $judgment, 1, $replaced);
        self::assertSame(1, $replaced);

        self::assertSame(1, $this->rig->connection()->executeStatement('UPDATE ledger_event SET payload = ? WHERE payload = ?', [$payload, $judgment]));
    }

    private function loseTheNewestJudgment(): void
    {
        self::assertSame(1, $this->rig->connection()->executeStatement('DELETE FROM ledger_event WHERE payload = ?', [$this->newestJudgment()]));
    }

    // Each finding in a file of its own, so no P1 recurs.
    private function rejection(?Evidence $evidence = null): VerdictPerRole
    {
        $part = ++$this->findings;
        $finding = new Finding('N'.$part, Severity::P1, sprintf('src/Part%d.php', $part), 3, null, sprintf('Part %d leaks.', $part), FixableBy::Developer, false, 'The task asks for it.', $evidence, tags: [FindingTag::Security]);

        return new VerdictPerRole(['Look at part 2.' => new Verdict(Decision::Changes, [$finding], [], [])->provedBy(ApprovalProof::CheckoutRead)]);
    }

    private function judge(string $head, VerdictPerRole $vendor): ?BudgetOutcome
    {
        $sent = count($this->review->bus->messages);
        $judged = count($this->review->judgings());
        $round = $this->review->startAtHead(self::PULL, $head);
        foreach (array_slice($this->review->bus->messages, $sent) as $message) {
            $this->review->deliver($message, $vendor);
        }
        foreach (array_slice($this->review->judgings(), $judged) as $judging) {
            $this->review->judge($vendor)($judging);
        }

        $done = new RoundLedgerReading($this->review->ledger(), $this->review->ledgerPayloads(), new ConfiguredPrices([]))->judgeDoneOf($round);
        self::assertNotNull($done);

        return $done->budget;
    }

    private function assertRefused(): void
    {
        self::assertContains(self::REFUSED, $this->rig->lines());
        self::assertNotContains('landing_attempted alpha '.self::PULL, $this->rig->lines());
        self::assertSame([[], null], [$this->rig->world->moved, $this->rig->holderOf('alpha')]);
    }

    private function assertLanded(): void
    {
        self::assertContains('head_landed alpha '.self::PULL, $this->rig->lines());
        self::assertSame([self::HEAD], array_map(static fn (BranchMerge $landing): string => $landing->head, $this->rig->world->moved));
    }
}
