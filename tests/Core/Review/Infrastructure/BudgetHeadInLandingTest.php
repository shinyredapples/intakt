<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Lanes\UseCase\HandToLanding\HandToLandingCommand;
use Intakt\Core\Lanes\UseCase\HandToLanding\HandToLandingInput;
use Intakt\Core\Merge\Contract\LandingBoard;
use Intakt\Core\Merge\Contract\LandingHead;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Infrastructure\StoredLandingBoards;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\BudgetOutcome;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingTag;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Infrastructure\StoredChangeRequests;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\BudgetHandOffs;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\BudgetHeadOutcome;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

// Scripted verdicts, the command a person hands a head over with and the real landing job on one database, so the send-back is read from what an install stores.
#[Group('persistence')]
#[CoversClass(StoredChangeRequests::class)]
#[CoversClass(BudgetHandOffs::class)]
#[UsesClass(HandToLandingCommand::class)]
#[UsesClass(LandingBoard::class)]
#[UsesClass(LandingHead::class)]
#[UsesClass(StoredLandingBoards::class)]
final class BudgetHeadInLandingTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string OTHER_PULL = 'https://github.com/acme/widgets/pull/8';

    private LandingRig $rig;

    private RoundFixture $review;

    public function testABudgetHeadLeftOutOfLandingIsSentBack(): void
    {
        $this->settledAtTheBudget(BudgetHeadOutcome::OwnerFindingOpen);

        self::assertTrue($this->isSentBack(LandingRig::THIRD));
    }

    public function testABudgetHeadWhoseHandOffIsOpenIsSentBackOnlyAnHourAfterItsPublication(): void
    {
        $this->rejectedAtTheBudget();
        $this->review->clock->modify('+59 minutes +59 seconds');
        $decisions = [$this->isSentBack(LandingRig::THIRD)];

        $this->review->clock->modify('+1 second');

        self::assertSame([false, true], [...$decisions, $this->isSentBack(LandingRig::THIRD)]);
    }

    public function testABudgetHeadIsNotSentBackWhileItWaitsForAndHoldsTheLandingSlotAndIsAgainOnceLandingRefusesIt(): void
    {
        $round = $this->rejectedAtTheBudget();
        $this->land(self::OTHER_PULL, LandingRig::FIRST);
        $decisions = ['before the hand-over' => $this->isSentBack(LandingRig::THIRD)];

        $this->land(self::PULL, LandingRig::THIRD);
        $this->review->budgetHandOffs()->settle($this->review->round($round), BudgetHeadOutcome::HandedToLanding);
        self::assertSame([self::PULL], $this->rig->waitingIn('alpha'));
        $decisions['waiting'] = $this->isSentBack(LandingRig::THIRD);

        self::assertTrue($this->rig->queue()->release('alpha', new ChangeId(self::OTHER_PULL), LandingRelease::Merged));
        self::assertSame(self::PULL, $this->rig->holderOf('alpha'));
        $decisions['holding'] = $this->isSentBack(LandingRig::THIRD);

        $this->rig->world->ci = [CiRunState::Failed];
        $this->rig->runQueuedJobs();
        self::assertContains('landing_refused alpha '.self::PULL.' ci_not_green', $this->rig->lines());
        $decisions['refused'] = $this->isSentBack(LandingRig::THIRD);

        self::assertSame(['before the hand-over' => false, 'waiting' => false, 'holding' => false, 'refused' => true], $decisions);
    }

    public function testABudgetHeadTakenOutOfTheQueueIsSentBackAgain(): void
    {
        $this->settledAtTheBudget(BudgetHeadOutcome::HandedToLanding);
        $this->land(self::OTHER_PULL, LandingRig::FIRST);
        $this->land(self::PULL, LandingRig::THIRD);

        self::assertTrue($this->rig->queue()->release('alpha', new ChangeId(self::PULL), LandingRelease::NoLongerReady));

        self::assertTrue($this->isSentBack(LandingRig::THIRD));
    }

    public function testABudgetHeadHandedOverUnderAnotherSpellingOfItsAddressIsNotSentBack(): void
    {
        $this->settledAtTheBudget(BudgetHeadOutcome::HandedToLanding);

        $this->land('https://GitHub.com/Acme/Widgets/pull/7/', LandingRig::THIRD);

        self::assertFalse($this->isSentBack(LandingRig::THIRD));
    }

    public function testARejectedHeadBelowTheBudgetIsSentBackAlsoWhileLandingHoldsIt(): void
    {
        $this->rejected(1);

        $this->land(self::PULL, LandingRig::FIRST);

        self::assertTrue($this->isSentBack(LandingRig::FIRST));
    }

    public function testAHeadTheBudgetHandedToTheMaintainerIsSentBackAlsoWhileLandingHoldsIt(): void
    {
        $rounds = array_map(fn (int $head): string => $this->rejected($head, [FindingTag::Security], new Evidence('tests/LeakProbeTest.php', 'FAILURES!')), [1, 2, 3, 4, 5]);
        self::assertSame(BudgetOutcome::HandOver, $this->budgetOf($rounds[4]));

        $this->land(self::PULL, str_repeat('5', 40));

        self::assertTrue($this->isSentBack(str_repeat('5', 40)));
    }

    public function testABudgetHeadIsSentBackWhileLandingHoldsAnotherChangeAtTheSameCommit(): void
    {
        $this->settledAtTheBudget(BudgetHeadOutcome::HandedToLanding);

        $this->land(self::OTHER_PULL, LandingRig::THIRD);

        self::assertTrue($this->isSentBack(LandingRig::THIRD));
    }

    public function testABudgetHeadIsSentBackWhileLandingHoldsAnotherCommitOfTheChange(): void
    {
        $this->settledAtTheBudget(BudgetHeadOutcome::HandedToLanding);

        $this->land(self::PULL, LandingRig::SECOND);

        self::assertTrue($this->isSentBack(LandingRig::THIRD));
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
        $this->review = new RoundFixture(self::getContainer());
    }

    // As the hand-off records it, so only the landing queue decides from here on.
    private function settledAtTheBudget(BudgetHeadOutcome $outcome): void
    {
        $this->review->budgetHandOffs()->settle($this->review->round($this->rejectedAtTheBudget()), $outcome);
    }

    private function rejectedAtTheBudget(): string
    {
        $rounds = array_map(fn (int $head): string => $this->rejected($head), [1, 2, 3]);

        self::assertSame(BudgetOutcome::Merge, $this->budgetOf($rounds[2]));

        return $rounds[2];
    }

    // The second reviewer rejects with a proven read, because a blind rejection counts as blocked; the finding sits in a file of its own on each head, so no P1 recurs.
    /**
     * @param list<FindingTag> $tags
     */
    private function rejected(int $head, array $tags = [], ?Evidence $evidence = null): string
    {
        $finding = new Finding('N'.$head, Severity::P1, sprintf('src/Part%d.php', $head), 3, null, sprintf('Part %d loses the order.', $head), FixableBy::Developer, false, 'The task asks for the order.', $evidence, tags: $tags);
        $vendor = new VerdictPerRole(['Look at part 2.' => new Verdict(Decision::Changes, [$finding], [], [])->provedBy(ApprovalProof::CheckoutRead)]);
        $sent = count($this->review->bus->messages);
        $judged = count($this->review->judgings());
        $round = $this->review->startAtHead(self::PULL, str_repeat((string) $head, 40));
        foreach (array_slice($this->review->bus->messages, $sent) as $message) {
            $this->review->deliver($message, $vendor);
        }
        foreach (array_slice($this->review->judgings(), $judged) as $judging) {
            $this->review->judge($vendor)($judging);
        }
        $this->review->transactions()->recordPublication($this->review->round($round), HeadStatus::Failure, OwnerFindings::None);

        return $round;
    }

    private function budgetOf(string $round): ?BudgetOutcome
    {
        return new RoundLedgerReading($this->review->ledger(), $this->review->ledgerPayloads(), new ConfiguredPrices([]))->judgeDoneOf($round)?->budget;
    }

    private function land(string $change, string $head): void
    {
        $this->rig->world->pullHeads[$change] = $head;
        $input = new HandToLandingInput();
        [$input->project, $input->change, $input->head] = ['alpha', $change, $head];

        self::assertSame(Command::SUCCESS, new HandToLandingCommand($this->rig->queue(), ['alpha' => []])(new SymfonyStyle(new ArrayInput([]), new BufferedOutput()), $input));
    }

    private function isSentBack(string $head): bool
    {
        return $this->review->changeRequests()->areAskedOn('alpha', self::PULL, new CommitId($head));
    }
}
