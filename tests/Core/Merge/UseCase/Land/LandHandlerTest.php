<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\Land;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Budget\Contract\Holds;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\Infrastructure\LandingJobBusy;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Merge\UseCase\HandReadyHead\HandReadyHead;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\LandHandler;
use Intakt\Core\Merge\UseCase\Land\LandingHeld;
use Intakt\Core\Merge\UseCase\Land\LandingReadiness;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Plugin\Forge\Contract\BranchTip;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\LandingPullRequest;
use Intakt\Plugin\Forge\Contract\LandingTask;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Merge\LandingWorld;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\ClockInterface;

#[Group('persistence')]
#[CoversClass(LandHandler::class)]
#[CoversClass(LandingJobLocks::class)]
#[CoversClass(LandingJobBusy::class)]
#[CoversClass(LandingReadiness::class)]
#[CoversClass(LandingHeld::class)]
#[CoversClass(LandingRefusal::class)]
#[UsesClass(Labels::class)]
#[UsesClass(BranchTip::class)]
#[UsesClass(CiState::class)]
#[UsesClass(LandingPullRequest::class)]
#[UsesClass(LandingTask::class)]
#[UsesClass(HandReadyHead::class)]
#[UsesClass(LandingTurns::class)]
#[UsesClass(LandingSlots::class)]
#[UsesClass(Land::class)]
#[UsesClass(LandingSlot::class)]
#[UsesClass(ChangeHead::class)]
#[UsesClass(ReadyHead::class)]
#[UsesClass(LandingRelease::class)]
#[UsesClass(BranchMerge::class)]
#[UsesClass(PreparedMerge::class)]
#[UsesClass(MainConflicts::class)]
#[UsesClass(Paths::class)]
#[UsesClass(BranchNotPushed::class)]
final class LandHandlerTest extends KernelTestCase
{
    private LandingRig $rig;

    // Redelivery after a crash between publication and acknowledgement must record once (test_lanes.py).
    public function testALandingJobHandedOutAgainAfterItLandedRecordsTheHandOffOnce(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $job = new Land('alpha', '7', LandingRig::FIRST, 1);
        $this->rig->land()($job);

        $this->rig->land()($job);

        self::assertSame(['landing_slot_taken alpha 7', 'landing_handed_off alpha 7', 'landing_slot_released alpha 7 merged'], $this->rig->lines());
    }

    // Within the same second, because MySQL then reports no changed rows.
    public function testALandingJobHandedOutAgainInTheSecondItStartedStillLands(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->slots()->markJobStarted('alpha', 1, $this->rig->clock->now());

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame(['landing_slot_taken alpha 7', 'landing_handed_off alpha 7', 'landing_slot_released alpha 7 merged'], $this->rig->lines());
    }

    public function testALandingJobHandedOutAgainAfterTheNextHeadTookTheSlotLeavesThatHeadHoldingIt(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $job = new Land('alpha', '7', LandingRig::FIRST, 1);
        $this->rig->land()($job);

        $this->rig->land()($job);

        self::assertSame('8', $this->rig->holderOf('alpha'));
        self::assertSame(['landing_slot_taken alpha 7', 'landing_handed_off alpha 7', 'landing_slot_released alpha 7 merged', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    public function testALandingJobOfAHeadAPushReplacedRecordsNothing(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '7', LandingRig::SECOND);

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame(['landing_slot_taken alpha 7', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 7'], $this->rig->lines());
    }

    // An old delivery must leave the later turn alone, even for the same head.
    public function testALandingJobOfAnEarlierTakeOfTheSameHeadLeavesTheLaterTakeHoldingTheSlot(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->clock->sleep(20 * 60);
        $this->rig->check()();
        $this->rig->hand('alpha', '7', LandingRig::FIRST);

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame(['7', 2], [$this->rig->holderOf('alpha'), $this->rig->slots()->holderOf('alpha')?->turn]);
        self::assertSame(['landing_slot_taken alpha 7', 'landing_slot_released alpha 7 wait_ceiling', 'landing_slot_taken alpha 7'], $this->rig->lines());
    }

    public function testTheLandingJobOfTheLaterTakeLandsIt(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->clock->sleep(20 * 60);
        $this->rig->check()();
        $this->rig->hand('alpha', '7', LandingRig::FIRST);

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 2));

        self::assertSame([null, 'landing_slot_released alpha 7 merged'], [$this->rig->holderOf('alpha'), array_last($this->rig->lines())]);
    }

    public function testALandingJobWhileAnotherJobOfTheProjectRunsIsRetriedLater(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $running = new LandingJobLocks($this->rig->lockFactory)->acquireFor('alpha');

        try {
            $this->expectException(LandingJobBusy::class);
            $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));
        } finally {
            $running->release();
        }
    }

    public function testALandingJobGivesItsProjectsLockBackWhenItEnds(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertTrue(new LandingJobLocks($this->rig->lockFactory)->lockOf('alpha')->acquire());
    }

    /**
     * @return iterable<string, array{Closure(LandingWorld): void, string}>
     */
    public static function failedRereads(): iterable
    {
        yield 'a closed task' => [static function (LandingWorld $world): void { $world->taskOpen = false; }, 'task_closed'];
        yield 'a task a person took over' => [static function (LandingWorld $world): void { $world->taskLabels = new Labels('ready', 'hands-off'); }, 'task_hands_off'];
        yield 'a task edited after the hand-off' => [static function (LandingWorld $world): void { $world->taskUpdatedAt = new DateTimeImmutable('2026-12-19T10:00:01+00:00'); }, 'task_edited'];
        yield 'a closed pull request' => [static function (LandingWorld $world): void { $world->pullOpen = false; }, 'pull_request_not_open'];
        yield 'a pull request a person took over' => [static function (LandingWorld $world): void { $world->pullLabels = new Labels('hands-off'); }, 'pull_request_hands_off'];
        yield 'a pull request edited after the hand-off' => [static function (LandingWorld $world): void { $world->pullUpdatedAt = new DateTimeImmutable('2026-12-19T10:00:01+00:00'); }, 'pull_request_edited'];
        yield 'a push to the pull request' => [static function (LandingWorld $world): void { $world->pullHeads['7'] = LandingRig::THIRD; }, 'head_moved'];
        yield 'a pull request retargeted to another branch' => [static function (LandingWorld $world): void { $world->base = 'release'; }, 'base_not_main'];
        yield 'failed CI' => [static function (LandingWorld $world): void { $world->ci = [CiRunState::Failed]; }, 'ci_not_green'];
        yield 'CI still running' => [static function (LandingWorld $world): void { $world->ci = [CiRunState::Unfinished]; }, 'ci_not_green'];
        yield 'CI queued' => [static function (LandingWorld $world): void { $world->ci = [CiRunState::Queued]; }, 'ci_not_green'];
        yield 'cancelled CI' => [static function (LandingWorld $world): void { $world->ci = [CiRunState::Cancelled]; }, 'ci_not_green'];
        yield 'no CI on the head' => [static function (LandingWorld $world): void { $world->ci = []; }, 'ci_not_green'];
        yield 'a failed rerun after green CI' => [static function (LandingWorld $world): void { $world->ci = [CiRunState::Succeeded, CiRunState::Failed]; }, 'ci_not_green'];
        yield 'green CI of another head' => [static function (LandingWorld $world): void { $world->ciHead = LandingRig::THIRD; }, 'ci_not_green'];
        yield 'an unreadable forge answer' => [static function (LandingWorld $world): void { $world->unreachable = true; }, 'unreadable'];
        yield 'a pull request from another repository' => [static function (LandingWorld $world): void { $world->pullBranch = null; }, 'branch_unavailable'];
    }

    /**
     * @return iterable<string, array{Closure(BranchMerge): (PreparedMerge|MainConflicts), string}>
     */
    public static function refusedMerges(): iterable
    {
        yield 'a conflict with main' => [static fn (BranchMerge $merge): MainConflicts => new MainConflicts(new Paths('a.txt')), 'main_conflicts'];
        yield 'a failed preparation' => [static fn (BranchMerge $merge): never => throw BranchNotPushed::because('the remote main is not at the commit the landing read'), 'merge_not_prepared'];
    }

    /**
     * @return iterable<string, array{StartDecision}>
     */
    public static function mergeHolds(): iterable
    {
        yield 'a drain' => [StartDecision::Draining];
        yield 'a halt' => [StartDecision::Halted];
        yield 'a failure back-off' => [StartDecision::FailureBackedOff];
    }

    // Kept because the merge-only reference case requires green CI on exactly the handed head.
    public function testAnApprovedHeadReadAgainUnchangedIsHandedOff(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame(['landing_slot_taken alpha 7', 'landing_handed_off alpha 7', 'landing_slot_released alpha 7 merged'], $this->rig->lines());
    }

    // The merge-only reference case (test_merge_only.py): main first and last, so a push to main while the rest is read is seen.
    public function testTheLandingReadsMainThenCiThenTheTaskAndThePullRequestThenMainAgain(): void
    {
        $main = new TemporaryRepository();

        try {
            $main->commitEmpty('Initial');
            $this->rig->world->mainTip = static fn (): string => $main->objectAt('main');
            $this->rig->hand('alpha', '7', LandingRig::FIRST);

            $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));
        } finally {
            $main->remove();
        }

        self::assertSame(['main', 'ci', 'task 12', 'pull request', 'main'], $this->rig->world->reads);
        self::assertSame(['landing_slot_taken alpha 7', 'landing_handed_off alpha 7', 'landing_slot_released alpha 7 merged'], $this->rig->lines());
    }

    // A rate limit says nothing about the head, so the queue of approved heads must not be refused one after another until the reset.
    public function testARateLimitedReadKeepsTheHeadInTheSlotAndRetriesTheJobAtTheReset(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->rig->world->rateLimitedUntil = $this->rig->clock->now()->modify('+90 seconds');

        try {
            $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));
            self::fail('A rate-limited landing must be retried.');
        } catch (LandingHeld $held) {
            self::assertSame(90_000, $held->getRetryDelay());
        }

        self::assertSame(['7', null, ['landing_slot_taken alpha 7']], [$this->rig->holderOf('alpha'), $this->rig->slots()->holderOf('alpha')?->jobStartedAt, $this->rig->lines()]);
    }

    public function testARateLimitedJobIsNotTakenForADeadOne(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->world->rateLimitedUntil = $this->rig->clock->now()->modify('+90 seconds');

        try {
            $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));
        } catch (LandingHeld) {
        }
        $this->rig->check()();

        self::assertSame(['landing_slot_taken alpha 7'], $this->rig->lines());
    }

    public function testARateLimitedJobRetriedAfterTheResetHandsTheHeadOff(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->world->rateLimitedUntil = $this->rig->clock->now()->modify('+90 seconds');
        $job = new Land('alpha', '7', LandingRig::FIRST, 1);
        try {
            $this->rig->land()($job);
        } catch (LandingHeld) {
        }
        $this->rig->world->rateLimitedUntil = null;

        $this->rig->land()($job);

        self::assertSame(['landing_slot_taken alpha 7', 'landing_handed_off alpha 7', 'landing_slot_released alpha 7 merged'], $this->rig->lines());
    }

    /**
     * @param Closure(LandingWorld): void $change
     */
    #[DataProvider('failedRereads')]
    public function testAHeadThatFailsAReReadGivesTheSlotToTheNextHead(Closure $change, string $cause): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $change($this->rig->world);

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame('8', $this->rig->holderOf('alpha'));
        self::assertSame(['landing_slot_taken alpha 7', 'landing_refused alpha 7 '.$cause, 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    /**
     * @param Closure(LandingWorld): void $change
     */
    #[DataProvider('failedRereads')]
    public function testAHeadThatFailsAReReadNeverHasMainMergedIn(Closure $change, string $cause): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $change($this->rig->world);

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame([], $this->rig->world->prepared);
    }

    public function testAHeadThatPassesTheReReadsHasMainMergedIntoExactlyTheBranchAndCommitsRead(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertEquals([new BranchMerge('alpha', 'task', LandingRig::FIRST, 'main', LandingWorld::MAIN)], $this->rig->world->prepared);
    }

    /**
     * @param Closure(BranchMerge): (PreparedMerge|MainConflicts) $preparing
     */
    #[DataProvider('refusedMerges')]
    public function testAHeadWhoseMergeOfMainIsRefusedGivesTheSlotToTheNextHead(Closure $preparing, string $cause): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->rig->world->preparing = $preparing;

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame('8', $this->rig->holderOf('alpha'));
        self::assertSame(['landing_slot_taken alpha 7', 'landing_refused alpha 7 '.$cause, 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    // Forced while CI is read, because only a turn lost after the re-reads began shows that the merge waits for the turn check.
    public function testATurnThatEndsWhileTheForgeIsReadNeverHasMainMergedIn(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->rig->world->duringCiRead = function (): void {
            $this->rig->clock->sleep(20 * 60);
            $this->rig->check()();
        };

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame([], $this->rig->world->prepared);
    }

    // Because the forge reports whole seconds, an edit in the second of the hand-off cannot be told apart from it.
    public function testATaskAndPullRequestLastEditedWhenTheHeadWasHandedStillLand(): void
    {
        $this->rig->world->taskUpdatedAt = $this->rig->clock->now();
        $this->rig->world->pullUpdatedAt = $this->rig->clock->now();
        $this->rig->hand('alpha', '7', LandingRig::FIRST);

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame('landing_slot_released alpha 7 merged', array_last($this->rig->lines()));
    }

    public function testAPullRequestNoBuildOpenedLandsWithoutATaskRead(): void
    {
        $this->rig->world->issue = null;
        $this->rig->hand('alpha', '7', LandingRig::FIRST);

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame([['main', 'ci', 'pull request', 'main'], 'landing_slot_released alpha 7 merged'], [$this->rig->world->reads, array_last($this->rig->lines())]);
    }

    // Forced between the CI answer and the last read of main, because only that order shows main moving after the checks.
    public function testAPushToMainAfterTheChecksStopsTheHandOff(): void
    {
        $main = new TemporaryRepository();

        try {
            $main->commitEmpty('Initial');
            $this->rig->world->mainTip = static fn (): string => $main->objectAt('main');
            $this->rig->world->duringCiRead = static function () use ($main): void { $main->commitEmpty('A push to main'); };
            $this->rig->hand('alpha', '7', LandingRig::FIRST);

            $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));
        } finally {
            $main->remove();
        }

        self::assertSame(['landing_slot_taken alpha 7', 'landing_refused alpha 7 main_moved', 'landing_slot_released alpha 7 no_longer_ready'], $this->rig->lines());
    }

    // Forced while CI is read, because the task and the pull request are read after it and must show what changed meanwhile.
    public function testAPullRequestRetargetedWhileCiIsReadLosesTheSlot(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->rig->world->duringCiRead = function (): void { $this->rig->world->base = 'release'; };

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame(['landing_slot_taken alpha 7', 'landing_refused alpha 7 base_not_main', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    public function testAPushWhileCiIsReadStopsThePreviouslyGreenHeadFromLanding(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->world->duringCiRead = function (): void { $this->rig->world->pullHeads['7'] = LandingRig::THIRD; };

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame(['landing_slot_taken alpha 7', 'landing_refused alpha 7 head_moved', 'landing_slot_released alpha 7 no_longer_ready'], $this->rig->lines());
    }

    public function testATaskMarkedHandsOffWhileCiIsReadStopsTheHandOffAndPromotesTheNextHead(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->rig->world->duringCiRead = function (): void { $this->rig->world->taskLabels = new Labels('ready', 'hands-off'); };

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame(['landing_slot_taken alpha 7', 'landing_refused alpha 7 task_hands_off', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    // A forge read is slow, so the turn can end while it runs; the job then records nothing.
    public function testATurnThatEndsWhileTheForgeIsReadKeepsTheNextHeadHoldingTheSlot(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->rig->world->duringCiRead = function (): void {
            $this->rig->clock->sleep(20 * 60);
            $this->rig->check()();
        };

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame('8', $this->rig->holderOf('alpha'));
        self::assertSame(['landing_slot_taken alpha 7', 'landing_slot_released alpha 7 wait_ceiling', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    public function testABudgetBackOffStillHandsOffAnApprovedHead(): void
    {
        $container = self::getContainer();
        $holds = $container->get(Holds::class);
        $holds->hold(SharedHold::BudgetBackOff, $container->get(ClockInterface::class)->now()->modify('+1 hour'));
        $this->rig->hand('alpha', '7', LandingRig::FIRST);

        $this->rig->land($container->get(StartGuard::class))(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertContains(SharedHold::BudgetBackOff, $holds->sharedInEffect());
        self::assertSame([1, 'landing_slot_released alpha 7 merged'], [count($this->rig->world->prepared), array_last($this->rig->lines())]);
    }

    public function testABudgetBackOffStillMergesMainIntoAnApprovedHeadBehindMain(): void
    {
        $container = self::getContainer();
        $container->get(Holds::class)->hold(SharedHold::BudgetBackOff, $container->get(ClockInterface::class)->now()->modify('+1 hour'));
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->world->preparing = $this->cleanMerge();

        $this->rig->land($container->get(StartGuard::class))(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame([LandingRig::THIRD, 'landing_merge_prepared alpha 7'], [$this->rig->slots()->holderOf('alpha')?->merged, array_last($this->rig->lines())]);
    }

    // Publishing the merge, CI on it and the fast-forward come with part 4 of #5315, so the turn waits with no running job.
    public function testACleanMergeOfMainKeepsTheTurnWithoutAStartedJob(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->rig->world->preparing = $this->cleanMerge();

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));
        $this->rig->check()();

        $holder = $this->rig->slots()->holderOf('alpha');
        self::assertSame(['7', 1, LandingRig::THIRD, null, ['8']], [$holder?->change, $holder?->turn, $holder?->merged, $holder?->jobStartedAt, $this->rig->waitingIn('alpha')]);
        self::assertSame(['landing_slot_taken alpha 7', 'landing_merge_prepared alpha 7'], $this->rig->lines());
    }

    public function testALandingJobHandedOutAgainAfterItPreparedTheMergeNeitherMergesAgainNorStarts(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->world->preparing = $this->cleanMerge();
        $job = new Land('alpha', '7', LandingRig::FIRST, 1);
        $this->rig->land()($job);

        $this->rig->land()($job);

        self::assertSame([1, null], [count($this->rig->world->prepared), $this->rig->slots()->holderOf('alpha')?->jobStartedAt]);
        self::assertSame(['landing_slot_taken alpha 7', 'landing_merge_prepared alpha 7'], $this->rig->lines());
    }

    public function testATurnWaitingForItsPreparedMergeGivesTheSlotBackAtTheWaitCeiling(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->rig->world->preparing = $this->cleanMerge();
        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));
        $this->rig->clock->sleep(20 * 60);

        $this->rig->check()();

        self::assertSame(['8', null], [$this->rig->holderOf('alpha'), $this->rig->slots()->holderOf('alpha')?->merged]);
        self::assertSame('landing_slot_released alpha 7 wait_ceiling', $this->rig->lines()[2]);
    }

    #[DataProvider('mergeHolds')]
    public function testAHoldOnMergesKeepsTheHeadInTheSlotAndRetriesTheJob(StartDecision $hold): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->world->merges = $hold;

        try {
            $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));
            self::fail('A held merge must be retried.');
        } catch (LandingHeld) {
        }

        self::assertSame([null, [], ['landing_slot_taken alpha 7']], [$this->rig->slots()->holderOf('alpha')?->jobStartedAt, $this->rig->world->reads, $this->rig->lines()]);
    }

    public function testAHeldJobWhoseTurnEndedIsNotRetried(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->clock->sleep(20 * 60);
        $this->rig->check()();
        $this->rig->world->merges = StartDecision::Draining;

        $this->rig->land()(new Land('alpha', '7', LandingRig::FIRST, 1));

        self::assertSame(['landing_slot_taken alpha 7', 'landing_slot_released alpha 7 wait_ceiling'], $this->rig->lines());
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
    }

    /**
     * @return Closure(BranchMerge): PreparedMerge
     */
    private function cleanMerge(): Closure
    {
        return static fn (BranchMerge $merge): PreparedMerge => new PreparedMerge($merge->project, $merge->branch, $merge->head, LandingRig::THIRD);
    }
}
