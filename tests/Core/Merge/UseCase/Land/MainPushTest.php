<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\Land;

use Closure;
use Intakt\Core\Budget\Contract\Holds;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\UseCase\PushBranch\AdvanceMain;
use Intakt\Core\Git\UseCase\PushBranch\MergeMainIntoBranch;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingAttempt;
use Intakt\Core\Merge\Domain\LandingIdentity;
use Intakt\Core\Merge\Infrastructure\AttemptRecords;
use Intakt\Core\Merge\Infrastructure\LandingAttempts;
use Intakt\Core\Merge\UseCase\FinishLanding\FinishLanding;
use Intakt\Core\Merge\UseCase\FinishLanding\FinishLandingHandler;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\LandHandler;
use Intakt\Core\Merge\UseCase\Land\LandingHeld;
use Intakt\Core\Merge\UseCase\Land\MainPush;
use Intakt\Core\Merge\UseCase\Land\MergedHead;
use Intakt\Core\Merge\UseCase\Land\TurnEnd;
use Intakt\Core\Merge\UseCase\Land\TurnPush;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Tests\Core\Git\UseCase\PushBranch\MergeScenario;
use Intakt\Tests\Core\Merge\LandedForge;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Clock\ClockInterface;

// Real git on a bare remote behind recorded forge answers, because only the remote's own main shows whether a landing moved it, to what and how often (test_fixpass_git.py, test_lanes.py).
#[Group('persistence')]
#[CoversClass(MainPush::class)]
#[CoversClass(TurnPush::class)]
#[CoversClass(TurnEnd::class)]
#[CoversClass(AttemptRecords::class)]
#[CoversClass(LandingAttempts::class)]
#[CoversClass(LandingAttempt::class)]
#[CoversClass(LandHandler::class)]
#[CoversClass(FinishLandingHandler::class)]
#[UsesClass(LandingIdentity::class)]
#[UsesClass(LandingHeld::class)]
#[UsesClass(MergedHead::class)]
#[UsesClass(FinishLanding::class)]
#[UsesClass(AdvanceMain::class)]
#[UsesClass(MergeMainIntoBranch::class)]
final class MainPushTest extends KernelTestCase
{
    private const array ATTEMPTED = ['landing_slot_taken alpha 7', 'landing_merge_prepared alpha 7', 'landing_attempted alpha 7'];

    private const array LANDED = [...self::ATTEMPTED, 'head_landed alpha 7', 'landing_slot_released alpha 7 merged'];

    private LandingRig $rig;

    private MergeScenario $scenario;

    private string $approved;

    private string $before;

    public function testGreenCiOnTheMergedHeadMovesMainToThatSignedCommit(): void
    {
        $job = $this->aMergedHeadWithGreenCi();
        $merged = $this->scenario->tipOf('task');

        self::assertNull($this->rig->deliver($job));

        self::assertSame([$merged, [$this->approved, $this->before]], [$this->scenario->tipOf('main'), $this->scenario->parentsOf('main')]);
        self::assertStringContainsString('Good "git" signature for orchestrator', $this->scenario->verifiedSignatureOf('main'));
        self::assertSame(self::LANDED, $this->rig->lines());
    }

    public function testTheAttemptNamesTheHeadTheMainItLeavesAndTheIdentityBeforeThePush(): void
    {
        $job = $this->aMergedHeadWithGreenCi();
        $merged = $this->scenario->tipOf('task');
        $duringThePush = null;
        $moving = $this->rig->world->movingMain;
        $this->rig->world->movingMain = function (BranchMerge $landing) use ($moving, $merged, &$duringThePush): MainStanding {
            $duringThePush = [$this->attemptOn($merged), $this->rig->finishing];

            return $moving($landing);
        };

        $this->rig->deliver($job);

        self::assertEquals([
            new LandingAttempt('alpha', '7', $merged, $this->before, 'task', 'main', LandingIdentity::App, 1, $this->rig->clock->now()),
            [new FinishLanding('alpha', '7', $merged, $this->before)],
        ], $duringThePush);
        self::assertSame(MainStanding::Landed, $this->attemptOn($merged)?->outcome);
    }

    public function testABudgetBackOffStillMovesMainToAnApprovedHead(): void
    {
        $container = self::getContainer();
        $container->get(Holds::class)->hold(SharedHold::BudgetBackOff, $container->get(ClockInterface::class)->now()->modify('+1 hour'));
        $job = $this->aMergedHeadWithGreenCi();

        self::assertNull($this->rig->deliver($job, $container->get(StartGuard::class)));

        self::assertContains(SharedHold::BudgetBackOff, $container->get(Holds::class)->sharedInEffect());
        self::assertSame($this->scenario->tipOf('task'), $this->scenario->tipOf('main'));
    }

    /**
     * @return iterable<string, array{Closure(self): string}>
     */
    public static function pushesToMainAfterTheChecks(): iterable
    {
        yield 'another commit' => [static fn (self $test): string => $test->scenario->branch('other', 'd.txt', "four\n")];
        yield 'an ancestor of the head' => [static fn (self $test): string => $test->approved];
    }

    // Forced between the last look at main and the push, because only that order shows the push itself failing (test_fixpass_git.py).
    /**
     * @param Closure(self): string $pushed
     */
    #[DataProvider('pushesToMainAfterTheChecks')]
    public function testAPushToMainAfterTheChecksFailsTheLandingAndPromotesTheNextHead(Closure $pushed): void
    {
        $job = $this->aMergedHeadWithGreenCi();
        $other = $pushed($this);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->scenario->moveDuringThePush('main', $other);

        self::assertNull($this->rig->deliver($job));

        self::assertSame([$other, '8'], [$this->scenario->tipOf('main'), $this->rig->holderOf('alpha')]);
        self::assertSame([...self::ATTEMPTED, 'landing_refused alpha 7 main_moved', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    public function testAPushTheRemoteRefusesLeavesMainAndNamesTheRefusal(): void
    {
        $job = $this->aMergedHeadWithGreenCi();
        $this->scenario->rejectPushes();

        self::assertNull($this->rig->deliver($job));

        self::assertSame($this->before, $this->scenario->tipOf('main'));
        self::assertContains('landing_refused alpha 7 main_push_refused', $this->rig->lines());
    }

    public function testAHeadWithAnUnsignedCommitLeavesMainWhereItWas(): void
    {
        $this->before = $this->scenario->tipOf('main');
        $this->scenario->branch('task', 'b.txt', "two\n");
        $head = $this->scenario->unsignedCommitOn('task', 'c.txt', "three\n");
        $this->rig->hand('alpha', '7', $head);

        self::assertNull($this->rig->deliver(new Land('alpha', '7', $head, 1)));

        self::assertSame($this->before, $this->scenario->tipOf('main'));
        self::assertContains('landing_refused alpha 7 unsigned_commits', $this->rig->lines());
    }

    public function testAPushWhoseResponseWasLostStillCountsAsThisLanding(): void
    {
        $job = $this->aMergedHeadWithGreenCi();
        $this->scenario->loseTheAnswerOfThePush();

        self::assertNull($this->rig->deliver($job));

        self::assertSame($this->scenario->tipOf('task'), $this->scenario->tipOf('main'));
        self::assertSame(self::LANDED, $this->rig->lines());
    }

    // The pull request shows as closed at the second delivery, because the forge closes it once main holds its head and the landing must not be refused for that.
    public function testAPushNobodyCouldReadBackKeepsTheSlotAndIsSettledByTheNextDeliveryWithoutASecondPush(): void
    {
        $job = $this->aMergedHeadWithGreenCi();
        $this->scenario->failReadsAfterThePush();
        $held = $this->rig->deliver($job);
        self::assertSame([60_000, '7', null, self::ATTEMPTED], [$held?->getRetryDelay(), $this->rig->holderOf('alpha'), $this->rig->slots()->holderOf('alpha')?->jobStartedAt, $this->rig->lines()]);
        $this->scenario->answerAgain();
        $this->rig->world->pullOpen = false;

        self::assertNull($this->rig->deliver($job));

        self::assertSame([1, 2], [count($this->rig->world->moved), $this->scenario->updatesOf('main') - 1]);
        self::assertSame(self::LANDED, $this->rig->lines());
    }

    public function testAPushThatNeverArrivedIsMadeAgainUnderTheSameAttempt(): void
    {
        $job = $this->aMergedHeadWithGreenCi();
        $this->scenario->failThePushWithoutAnAnswer();
        self::assertNotNull($this->rig->deliver($job));
        self::assertSame($this->before, $this->scenario->tipOf('main'));
        $this->scenario->answerAgain();

        self::assertNull($this->rig->deliver($job));

        self::assertSame($this->scenario->tipOf('task'), $this->scenario->tipOf('main'));
        self::assertSame([self::LANDED, 1], [$this->rig->lines(), count($this->rig->finishing)]);
    }

    // Forced between the look at main and the second push, because git then reports a main somebody else seems to have moved.
    public function testAnEarlierPushThatArrivesDuringTheSecondOneIsStillThisLanding(): void
    {
        $job = $this->aMergedHeadWithGreenCi();
        $merged = $this->scenario->tipOf('task');
        $this->scenario->failThePushWithoutAnAnswer();
        self::assertNotNull($this->rig->deliver($job));
        $this->scenario->answerAgain();
        $moving = $this->rig->world->movingMain;
        $this->rig->world->movingMain = function (BranchMerge $landing) use ($moving, $merged): MainStanding {
            $this->scenario->move('main', $merged);
            $standing = $moving($landing);
            self::assertSame(MainStanding::Moved, $standing);

            return $standing;
        };

        self::assertNull($this->rig->deliver($job));

        self::assertSame(self::LANDED, $this->rig->lines());
    }

    // Killed after main moved and before anything recorded it, because only that moment tempts the next delivery to push again (test_lanes.py).
    public function testAJobKilledRightAfterThePushNeverPublishesTwice(): void
    {
        $job = $this->aMergedHeadWithGreenCi();
        $this->dieAfterThePush($job);
        $updates = $this->scenario->updatesOf('main');

        self::assertNull($this->rig->deliver($job));
        self::assertNull($this->rig->deliver($job));

        self::assertSame([$updates, 1, self::LANDED], [$this->scenario->updatesOf('main'), count($this->rig->world->moved), $this->rig->lines()]);
    }

    public function testALandingWhoseTurnEndedWithItsKilledJobIsStillRecordedAsLanded(): void
    {
        $job = $this->aMergedHeadWithGreenCi();
        $this->dieAfterThePush($job);
        $this->rig->check()();
        $this->rig->world->taskOpen = false;

        self::assertNotNull($this->rig->deliverFinish($this->rig->finishing[0], new LandedForge([], $this->rig->world)));
        self::assertNull($this->rig->deliver($job));

        self::assertSame([...self::ATTEMPTED, 'landing_slot_released alpha 7 job_died', 'head_landed alpha 7'], $this->rig->lines());
        self::assertCount(1, $this->rig->world->moved);
    }

    public function testALandingTheFinishingJobSettledFirstEndsItsTurnAsMerged(): void
    {
        $job = $this->aMergedHeadWithGreenCi();
        $this->dieAfterThePush($job);
        $this->rig->world->taskOpen = false;
        self::assertNotNull($this->rig->deliverFinish($this->rig->finishing[0], new LandedForge([], $this->rig->world)));

        self::assertNull($this->rig->deliver($job));

        self::assertSame(self::LANDED, $this->rig->lines());
    }

    // Asked for during the push, because a turn that ended there would send a head back to review that is about to reach main.
    public function testAWaitCeilingReachedDuringThePushToMainDoesNotEndTheTurn(): void
    {
        $job = $this->aMergedHeadWithGreenCi();
        $moving = $this->rig->world->movingMain;
        $this->rig->world->movingMain = function (BranchMerge $landing) use ($moving): MainStanding {
            $this->rig->clock->sleep(20 * 60);
            $this->rig->check()();
            self::assertSame('7', $this->rig->holderOf('alpha'));

            return $moving($landing);
        };

        self::assertNull($this->rig->deliver($job));

        self::assertSame([self::LANDED, []], [$this->rig->lines(), $this->rig->unlanded]);
    }

    public function testAPushThatCouldNotRunKeepsTheSlotForAnotherTry(): void
    {
        $job = $this->aMergedHeadWithGreenCi();
        $this->rig->world->movingMain = static fn (): never => throw BranchNotPushed::because('the remote cannot be reached');

        self::assertNotNull($this->rig->deliver($job));

        self::assertSame(['7', null, self::ATTEMPTED], [$this->rig->holderOf('alpha'), $this->rig->slots()->holderOf('alpha')?->jobStartedAt, $this->rig->lines()]);
    }

    // A second turn of the same head on the same main, because its first attempt ended in a refusal that no late push can undo.
    public function testAHeadRefusedOnceIsPushedAgainWhenItIsHandedOverAgain(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $moving = $this->rig->world->movingMain;
        $this->rig->world->movingMain = static fn (): MainStanding => MainStanding::PushRefused;
        $this->rig->hand('alpha', '7', $head);
        $this->rig->deliver(new Land('alpha', '7', $head, 1));
        $this->rig->world->movingMain = $moving;
        $this->rig->hand('alpha', '7', $head);

        self::assertNull($this->rig->deliver(new Land('alpha', '7', $head, 2)));

        self::assertSame([$head, 2], [$this->scenario->tipOf('main'), count($this->rig->finishing)]);
        self::assertSame('landing_slot_released alpha 7 merged', array_last($this->rig->lines()));
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
        $this->scenario = new MergeScenario();
        $this->rig->world->mainTip = fn (): string => $this->scenario->tipOf('main');
        $this->rig->world->preparing = fn (BranchMerge $merge): PreparedMerge|MainConflicts => $this->scenario->merges()->prepare($merge, $this->scenario->remote);
        $this->rig->world->publishing = fn (PreparedMerge $merge) => $this->scenario->merges()->publish($merge, $this->scenario->remote);
        $this->rig->world->movingMain = fn (BranchMerge $landing): MainStanding => $this->scenario->advances()->advance($landing, $this->scenario->remote);
        $this->rig->world->standing = fn (BranchMerge $landing): MainStanding => $this->scenario->advances()->standingOf($landing, $this->scenario->remote);
    }

    protected function tearDown(): void
    {
        $this->scenario->remove();
        parent::tearDown();
    }

    // Behind main, so its landing carries a merge of main that waited for its own CI.
    private function aMergedHeadWithGreenCi(): Land
    {
        $this->approved = $this->scenario->branch('task', 'b.txt', "two\n");
        $this->before = $this->scenario->commitOn('main', 'c.txt', "three\n");
        $this->rig->hand('alpha', '7', $this->approved);
        $job = new Land('alpha', '7', $this->approved, 1);
        self::assertNotNull($this->rig->deliver($job));
        $this->rig->world->mergedCi = [CiRunState::Succeeded];

        return $job;
    }

    private function attemptOn(string $head): ?LandingAttempt
    {
        return $this->rig->attempts()->of(new ChangeHead('alpha', '7', $head), $this->before);
    }

    // An exception no step expects, because it ends the job right after the push as a killed worker would.
    private function dieAfterThePush(Land $job): void
    {
        $moving = $this->rig->world->movingMain;
        $this->rig->world->movingMain = static function (BranchMerge $landing) use ($moving): never {
            self::assertSame(MainStanding::Landed, $moving($landing));

            throw new RuntimeException('killed');
        };

        try {
            $this->rig->deliver($job);
            self::fail('The job must stop after the push.');
        } catch (RuntimeException $killed) {
            self::assertSame('killed', $killed->getMessage());
        }

        $this->rig->world->movingMain = $moving;
    }
}
