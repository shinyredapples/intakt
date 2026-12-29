<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\FinishLanding;

use Closure;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Intakt\Core\BranchCleanup\Domain\CleanupPolicy;
use Intakt\Core\BranchCleanup\Infrastructure\CleanupPolicies;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\MirroredHead;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\ArchiveBranch\MirrorBranchArchive;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingAttempt;
use Intakt\Core\Merge\Infrastructure\AttemptRecords;
use Intakt\Core\Merge\Infrastructure\LandingAttempts;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingNotRecorded;
use Intakt\Core\Merge\UseCase\FinishLanding\FinishLanding;
use Intakt\Core\Merge\UseCase\FinishLanding\FinishLandingHandler;
use Intakt\Core\Merge\UseCase\FinishLanding\LandedBranch;
use Intakt\Core\Merge\UseCase\FinishLanding\LandedTask;
use Intakt\Core\Merge\UseCase\FinishLanding\LandingUnfinished;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Review\Contract\CatchUpNotRecorded;
use Intakt\Core\Review\Contract\LandingCatchUps;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\CloseOutcome;
use Intakt\Tests\Core\Git\UseCase\PushBranch\MergeScenario;
use Intakt\Tests\Core\Merge\LandedForge;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Merge\LandingWorld;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

// Main moved to change 7's head and the job queued with that push runs, because each case differs only in what the forge says afterwards.
#[Group('persistence')]
#[CoversClass(FinishLandingHandler::class)]
#[CoversClass(FinishLanding::class)]
#[CoversClass(LandedTask::class)]
#[CoversClass(LandedBranch::class)]
#[CoversClass(LandingUnfinished::class)]
#[CoversClass(LandingAttempts::class)]
#[CoversClass(LandingJobLocks::class)]
#[UsesClass(AttemptRecords::class)]
#[UsesClass(CleanupPolicies::class)]
#[UsesClass(CleanupPolicy::class)]
#[UsesClass(LandingAttempt::class)]
#[UsesClass(MirrorBranchArchive::class)]
final class FinishLandingHandlerTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';

    private const string COMMENT = LandingRig::FIRST.' landed on `main`, but Intakt did not see this pull request reported as merged within 5 minutes. The branch `intakt/task` is kept.';

    private LandingRig $rig;

    private LandedForge $forge;

    public function testALandedChangeClosesItsTaskAndDeletesItsArchivedBranchOnceTheForgeReportsItMerged(): void
    {
        $job = $this->landedChange();
        $this->rig->world->pullState = BranchChangeState::Merged;

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame(['close 12', 'archive intakt/task', 'delete intakt/task'], $this->forge->writes);
        self::assertSame(['12 landed-'.LandingRig::FIRST => self::PULL.' landed on `main` as '.LandingRig::FIRST.', so this task is closed.'], $this->forge->comments);
        self::assertEquals($this->rig->clock->now(), $this->storedAttempt()?->finishedAt);
    }

    public function testTheTaskClosesBeforeTheForgeReportsTheMergeAndTheBranchWaits(): void
    {
        $job = $this->landedChange();

        $unfinished = $this->rig->deliverFinish($job, $this->forge);

        self::assertSame([60_000, ['close 12']], [$unfinished?->getRetryDelay(), $this->forge->writes]);
        self::assertNull($this->storedAttempt()?->finishedAt);
    }

    public function testAMergeReportedWithinTheBoundDeletesTheBranchWithoutAComment(): void
    {
        $job = $this->landedChange();
        $this->rig->deliverFinish($job, $this->forge);
        $this->rig->clock->sleep(5 * 60 - 1);
        self::assertNotNull($this->rig->deliverFinish($job, $this->forge));
        $this->rig->world->pullState = BranchChangeState::Merged;

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame(['close 12', 'archive intakt/task', 'delete intakt/task'], $this->forge->writes);
    }

    /**
     * @return iterable<string, array{?BranchChangeState}>
     */
    public static function statesThatAreNoMerge(): iterable
    {
        yield 'still open' => [null];
        yield 'closed without a merge' => [BranchChangeState::ClosedUnmerged];
    }

    // The late report comes only after the comment, because that order must neither delete the branch the comment calls kept nor post a second comment.
    #[DataProvider('statesThatAreNoMerge')]
    public function testAMergeReportedAfterTheBoundKeepsTheBranchAndLeavesOneCommentNamingTheHead(?BranchChangeState $state): void
    {
        $job = $this->landedChange();
        $this->rig->world->pullState = $state;
        $this->rig->deliverFinish($job, $this->forge);
        $this->rig->clock->sleep(5 * 60);

        self::assertNull($this->rig->deliverFinish($job, $this->forge));
        $this->rig->world->pullState = BranchChangeState::Merged;
        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame(['close 12', 'comment 7'], $this->forge->writes);
        self::assertSame(self::COMMENT, $this->forge->comments['7 landed-'.LandingRig::FIRST]);
        self::assertSame(['intakt/task' => LandingRig::FIRST], $this->forge->heads);
    }

    // Open at the last look before the bound and merged at the first one after it, because only that order lets the late report arrive unseen.
    public function testAMergeReportedAfterTheBoundButBeforeTheNextLookKeepsTheBranch(): void
    {
        $job = $this->landedChange();
        $this->rig->clock->sleep(5 * 60 - 1);
        self::assertNotNull($this->rig->deliverFinish($job, $this->forge));
        $this->rig->clock->sleep(60);
        $this->rig->world->pullState = BranchChangeState::Merged;

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame([['close 12', 'comment 7'], ['intakt/task' => LandingRig::FIRST]], [$this->forge->writes, $this->forge->heads]);
    }

    /**
     * @return iterable<string, array{Closure(LandedForge, Closure(): never): void}>
     */
    public static function momentsAroundTheComment(): iterable
    {
        yield 'before the comment stands' => [static function (LandedForge $forge, Closure $die): void { $forge->before['comment'] = $die; }];
        yield 'after the comment stands' => [static function (LandedForge $forge, Closure $die): void { $forge->after['comment'] = $die; }];
    }

    /**
     * @param Closure(LandedForge, Closure(): never): void $dieAt
     */
    #[DataProvider('momentsAroundTheComment')]
    public function testAJobKilledAroundTheCommentStillKeepsTheBranchWhenTheReportComesLate(Closure $dieAt): void
    {
        $job = $this->landedChange();
        $this->rig->clock->sleep(5 * 60);
        $dieAt($this->forge, static fn (): never => throw new RuntimeException('killed'));
        $this->killedWhileFinishing($job);
        $this->forge->before = [];
        $this->forge->after = [];
        $this->rig->world->pullState = BranchChangeState::Merged;

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame([self::COMMENT, ['intakt/task' => LandingRig::FIRST]], [$this->forge->comments['7 landed-'.LandingRig::FIRST], $this->forge->heads]);
        self::assertNotContains('delete intakt/task', $this->forge->writes);
    }

    // The other side of the bound, because a report seen in time must stay the answer however long the delete itself takes.
    public function testABranchWhoseMergeWasReportedInTimeIsDeletedByARetryAfterTheBound(): void
    {
        $job = $this->landedChange();
        $this->rig->world->pullState = BranchChangeState::Merged;
        $this->forge->before['delete'] = static fn (): never => throw new ForgeWriteFailed('GitHub answered 502 to a write.');
        self::assertNotNull($this->rig->deliverFinish($job, $this->forge));
        $this->forge->before = [];
        $this->rig->clock->sleep(10 * 60);

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame([[], 'delete intakt/task'], [$this->forge->heads, array_last($this->forge->writes)]);
    }

    // Closed by the forge with the merge, so no comment of Intakt's marks the close and only the attempt can tell that this step is done.
    public function testATaskTheForgeClosedAndAPersonReopenedStaysOpenWhenTheBranchStepIsRetried(): void
    {
        $job = $this->landedChange();
        $this->rig->world->pullState = BranchChangeState::Merged;
        $this->rig->world->taskOpen = false;
        $this->forge->before['archive'] = static fn (): never => throw new ForgeWriteFailed('GitHub answered 502 to a write.');
        self::assertNotNull($this->rig->deliverFinish($job, $this->forge));
        $this->forge->before = [];
        $this->rig->world->taskOpen = true;

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame([true, ['archive intakt/task', 'delete intakt/task']], [$this->rig->world->taskOpen, $this->forge->writes]);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function writesAJobCanDieAt(): iterable
    {
        yield 'before the task closes' => ['close', ['close 12', 'archive intakt/task', 'delete intakt/task']];
        yield 'before the branch is archived' => ['archive', ['close 12', 'archive intakt/task', 'delete intakt/task']];
        yield 'before the branch is deleted' => ['delete', ['close 12', 'archive intakt/task', 'archive intakt/task', 'delete intakt/task']];
    }

    // Killed right at each write, because the next delivery must then repeat neither the push to main nor a write already made (test_lanes.py).
    /**
     * @param list<string> $writes
     */
    #[DataProvider('writesAJobCanDieAt')]
    public function testAJobKilledWhileClosingOrCleaningUpGoesOnWhereItStoppedAndNeverPublishesTwice(string $write, array $writes): void
    {
        $job = $this->landedChange();
        $this->rig->world->pullState = BranchChangeState::Merged;
        $this->forge->before[$write] = static fn (): never => throw new RuntimeException('killed');
        $this->killedWhileFinishing($job);
        $this->forge->before = [];

        self::assertNull($this->rig->deliverFinish($job, $this->forge));
        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame([$writes, []], [$this->forge->writes, $this->rig->world->moved]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function stepsMadeButNotRecorded(): iterable
    {
        yield 'the task closed, task_done_at not stored' => ['close'];
        yield 'the branch deleted, finished_at not stored' => ['delete'];
    }

    // The other side of each write, because there the forge and not the attempt has to tell the next delivery that the step is done.
    #[DataProvider('stepsMadeButNotRecorded')]
    public function testAJobKilledBetweenAWriteAndItsRecordRepeatsNeitherTheCloseNorTheDelete(string $write): void
    {
        $job = $this->landedChange();
        $this->rig->world->pullState = BranchChangeState::Merged;
        $this->forge->after[$write] = static fn (): never => throw new RuntimeException('killed');
        $this->killedWhileFinishing($job);
        $this->forge->after = [];

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame(['close 12', 'archive intakt/task', 'delete intakt/task'], $this->forge->writes);
        self::assertNotNull($this->storedAttempt()?->finishedAt);
    }

    // Both jobs of an attempt that a second turn joined, because each of them reaches a landed main.
    public function testTwoJobsOfOneAttemptFinishTheLandingOnce(): void
    {
        $first = $this->changeWithAnOpenAttempt();
        $this->openInTurn(2);
        $this->rig->world->standing = static fn (): MainStanding => MainStanding::Landed;
        $this->rig->world->pullState = BranchChangeState::Merged;
        self::assertCount(2, $this->rig->finishing);

        self::assertNull($this->rig->deliverFinish($first, $this->forge));
        self::assertNull($this->rig->deliverFinish($this->rig->finishing[1], $this->forge));

        self::assertSame(['close 12', 'archive intakt/task', 'delete intakt/task'], $this->forge->writes);
    }

    /**
     * @return iterable<string, array{Closure(LandedForge): void}>
     */
    public static function branchesThatStay(): iterable
    {
        yield 'a branch already gone' => [static function (LandedForge $forge): void { $forge->heads = []; }];
        yield 'a branch with newer commits' => [static function (LandedForge $forge): void { $forge->heads = ['intakt/task' => LandingRig::SECOND]; }];
        yield 'a protected branch' => [static function (LandedForge $forge): void { $forge->isProtected = true; }];
        yield 'a branch with another open pull request' => [static function (LandedForge $forge): void { $forge->branchState = BranchChangeState::Open; }];
    }

    /**
     * @param Closure(LandedForge): void $given
     */
    #[DataProvider('branchesThatStay')]
    public function testABranchThatIsNoLongerOnlyTheLandedHeadIsLeftAlone(Closure $given): void
    {
        $job = $this->landedChange();
        $this->rig->world->pullState = BranchChangeState::Merged;
        $given($this->forge);
        $heads = $this->forge->heads;

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame([['close 12'], $heads], [$this->forge->writes, $this->forge->heads]);
    }

    // Past the bound too, because a person's branch gets neither the delete nor the comment about it.
    public function testABranchWithoutIntaktsPrefixStaysWithoutACommentUnlessTheProjectOptedIn(): void
    {
        $job = $this->landedChange('feature-x');
        $this->rig->clock->sleep(5 * 60);

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame([['close 12'], ['feature-x' => LandingRig::FIRST]], [$this->forge->writes, $this->forge->heads]);
    }

    public function testABranchWithoutIntaktsPrefixIsDeletedInAProjectThatCleansOtherBranches(): void
    {
        $job = $this->landedChange('feature-x');
        $this->rig->cleansOtherBranches = true;
        $this->rig->world->pullState = BranchChangeState::Merged;

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame([['close 12', 'archive feature-x', 'delete feature-x'], []], [$this->forge->writes, $this->forge->heads]);
    }

    /**
     * @return iterable<string, array{Closure(LandingWorld): void}>
     */
    public static function tasksThatNeedNoClose(): iterable
    {
        yield 'a task the forge closed with the pull request' => [static function (LandingWorld $world): void { $world->taskOpen = false; }];
        yield 'a pull request no build opened' => [static function (LandingWorld $world): void { $world->issue = null; }];
    }

    /**
     * @param Closure(LandingWorld): void $given
     */
    #[DataProvider('tasksThatNeedNoClose')]
    public function testAChangeWithoutAnOpenTaskOnlyCleansUpItsBranch(Closure $given): void
    {
        $job = $this->landedChange();
        $this->rig->world->pullState = BranchChangeState::Merged;
        $given($this->rig->world);

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame(['archive intakt/task', 'delete intakt/task'], $this->forge->writes);
    }

    public function testATaskAPersonReopenedIsLeftOpenAndTheLandingIsFinished(): void
    {
        $job = $this->landedChange();
        $this->rig->world->pullState = BranchChangeState::Merged;
        $this->forge->closing = CloseOutcome::Reopened;

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame([true, ['close 12', 'archive intakt/task', 'delete intakt/task']], [$this->rig->world->taskOpen, $this->forge->writes]);
    }

    public function testATaskAnotherRunIsClosingBringsTheJobBackBeforeTheBranchIsTouched(): void
    {
        $job = $this->landedChange();
        $this->rig->world->pullState = BranchChangeState::Merged;
        $this->forge->closing = CloseOutcome::Busy;

        self::assertSame(5_000, $this->rig->deliverFinish($job, $this->forge)?->getRetryDelay());

        self::assertSame(['close 12'], $this->forge->writes);
    }

    public function testASecondFinishingJobOfTheProjectWaitsForTheFirst(): void
    {
        $job = $this->landedChange();
        $running = new LandingJobLocks($this->rig->lockFactory)->finishLockOf('alpha');
        $running->acquire();

        self::assertSame([5_000, []], [$this->rig->deliverFinish($job, $this->forge)?->getRetryDelay(), $this->forge->writes]);
        $running->release();
    }

    // The boundary itself, because the retries must end with a failure a person sees and not one second later or never.
    public function testAFailedWriteIsRetriedForAnHourAndThenFails(): void
    {
        $job = $this->landedChange();
        $this->forge->before['close'] = static fn (): never => throw new ForgeWriteFailed('GitHub answered 410 to a write.');
        $this->rig->clock->sleep(60 * 60 - 1);
        self::assertSame(60_000, $this->rig->deliverFinish($job, $this->forge)?->getRetryDelay());
        $this->rig->clock->sleep(1);

        $this->expectException(ForgeWriteFailed::class);

        $this->rig->deliverFinish($job, $this->forge);
    }

    // After more returns than the transport's max_retries, because a lock that counted against those would end the job at once.
    public function testALockedWriteIsRetriedForAnHourHoweverOftenTheJobCameBackBefore(): void
    {
        $job = $this->landedChange();
        foreach (range(1, 3) as $ignored) {
            self::assertSame(60_000, $this->rig->deliverFinish($job, $this->forge)?->getRetryDelay());
        }
        $this->rig->failingAttempts()->lockedColumn = 'branch_decision';
        $this->rig->clock->sleep(60 * 60 - 1);
        self::assertSame(60_000, $this->rig->deliverFinish($job, $this->forge)?->getRetryDelay());
        $this->rig->clock->sleep(1);

        $this->expectException(LockWaitTimeoutException::class);

        $this->rig->deliverFinish($job, $this->forge);
    }

    // The attempt cannot be read again either, so its age comes from the read the job started with.
    public function testALockThatAlsoStopsTheNextReadIsJudgedByTheAttemptAsLastRead(): void
    {
        $job = $this->landedChange();
        $failing = $this->rig->failingAttempts();
        $failing->lockedColumn = 'task_done_at';
        $failing->refusesReadsAfterTheLock = true;

        self::assertSame(60_000, $this->rig->deliverFinish($job, $this->forge)?->getRetryDelay());
    }

    // Rolled back with its outcome, because an attempt settled without its ledger line would never get one.
    public function testALandingTheLedgerRefusesStaysOpenAndIsRetriedForAnHour(): void
    {
        $job = $this->changeWithAnOpenAttempt();
        $this->rig->world->standing = static fn (): MainStanding => MainStanding::Landed;
        $refusing = self::createStub(Ledger::class);
        $refusing->method('append')->willReturn(AppendResult::failed('the ledger is full'));
        self::assertSame(60_000, $this->rig->deliverFinish($job, $this->forge, $refusing)?->getRetryDelay());
        self::assertSame([[], null], [$this->forge->writes, $this->storedAttempt()?->outcome]);
        $this->rig->clock->sleep(60 * 60);

        $this->expectException(LandingNotRecorded::class);

        $this->rig->deliverFinish($job, $this->forge, $refusing);
    }

    // As the refused landing line above, because the due catch-up is part of the same record.
    public function testALandingWhoseDueCatchUpIsRefusedStaysOpenAndIsRetriedForAnHour(): void
    {
        $job = $this->changeWithAnOpenAttempt();
        $this->rig->world->standing = static fn (): MainStanding => MainStanding::Landed;
        $refusing = self::createStub(LandingCatchUps::class);
        $refusing->method('recordDue')->willThrowException(CatchUpNotRecorded::of(self::PULL, new RuntimeException('the ledger is full')));
        $this->rig->catchUps = $refusing;
        self::assertSame(60_000, $this->rig->deliverFinish($job, $this->forge)?->getRetryDelay());
        self::assertSame([[], null, 0], [$this->forge->writes, $this->storedAttempt()?->outcome, $this->timesLanded()]);
        $this->rig->clock->sleep(60 * 60);

        $this->expectException(CatchUpNotRecorded::class);

        $this->rig->deliverFinish($job, $this->forge);
    }

    public function testARateLimitBringsTheJobBackAtTheReset(): void
    {
        $job = $this->landedChange();
        $this->rig->world->rateLimitedUntil = $this->rig->clock->now()->modify('+90 seconds');

        self::assertSame([90_000, []], [$this->rig->deliverFinish($job, $this->forge)?->getRetryDelay(), $this->forge->writes]);
    }

    public function testAPushMainHasNotAnsweredYetTouchesNeitherTheTaskNorTheBranch(): void
    {
        $job = $this->changeWithAnOpenAttempt();
        $this->rig->clock->sleep(2 * 60 * 60);

        self::assertSame(60_000, $this->rig->deliverFinish($job, $this->forge)?->getRetryDelay());

        self::assertSame([[], null], [$this->forge->writes, $this->storedAttempt()?->outcome]);
    }

    // The boundary again, now of an open attempt, because a main nobody can read must reach a person as every other failure does.
    public function testAFailedReadOfMainIsRetriedForTheFirstHourOfAnOpenAttemptAndThenFails(): void
    {
        $job = $this->changeWithAnOpenAttempt();
        $this->rig->world->standing = static fn (): never => throw BranchNotPushed::because('the remote cannot be reached');
        $this->rig->clock->sleep(60 * 60 - 1);
        self::assertSame(60_000, $this->rig->deliverFinish($job, $this->forge)?->getRetryDelay());
        $this->rig->clock->sleep(1);

        $this->expectException(ForgeWriteFailed::class);

        $this->rig->deliverFinish($job, $this->forge);
    }

    // The case the job exists for: the worker died after its push, so nobody but this job reads that main landed.
    public function testAnOpenAttemptWhoseMainLandedIsSettledAndFinishedInTheSameRun(): void
    {
        $job = $this->changeWithAnOpenAttempt();
        $this->rig->world->standing = static fn (): MainStanding => MainStanding::Landed;
        $this->rig->world->pullState = BranchChangeState::Merged;

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame(['close 12', 'archive intakt/task', 'delete intakt/task'], $this->forge->writes);
        self::assertSame(1, $this->timesLanded());
        self::assertNotNull($this->storedAttempt()?->finishedAt);
    }

    // Settled inside the job's own read of main, because only that order puts the landing job between the read and the write.
    public function testAnAttemptTheLandingJobSettlesFirstIsRecordedOnceAndFinished(): void
    {
        $job = $this->changeWithAnOpenAttempt();
        $this->rig->world->pullState = BranchChangeState::Merged;
        $this->rig->world->standing = function (): MainStanding {
            $this->settleAsLanded();

            return MainStanding::Landed;
        };

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame(['close 12', 'archive intakt/task', 'delete intakt/task'], $this->forge->writes);
        self::assertSame(1, $this->timesLanded());
    }

    public function testAPushThatCanNoLongerArriveClosesItsAttemptWithoutFinishingAnything(): void
    {
        $job = $this->changeWithAnOpenAttempt();
        $this->rig->world->standing = static fn (): MainStanding => MainStanding::Moved;

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame([[], MainStanding::Moved], [$this->forge->writes, $this->storedAttempt()?->outcome]);
        self::assertNotContains('head_landed alpha '.self::PULL, $this->rig->lines());
    }

    public function testAMessageThatNamesNoAttemptDoesNothing(): void
    {
        $this->landedChange();

        self::assertNull($this->rig->deliverFinish(new FinishLanding('alpha', self::PULL, LandingRig::SECOND, LandingWorld::MAIN), $this->forge));

        self::assertSame([], $this->forge->writes);
    }

    // Real git, because the landed merge is a commit no ref of the mirror names and the archive must still hold it.
    public function testAMergeOnlyTheMirrorsObjectsHoldCanBeArchived(): void
    {
        $scenario = new MergeScenario();
        $archives = sys_get_temp_dir().'/intakt-archives-'.bin2hex(random_bytes(6));

        try {
            $head = $scenario->branch('task', 'b.txt', "two\n");
            $scenario->commitOn('main', 'c.txt', "three\n");
            $merged = $scenario->merges()->prepare($scenario->request('task', $head), $scenario->remote)->merged ?? '';
            $archive = new MirrorBranchArchive(new HardenedGit(), new Filesystem(), $scenario->locks, $scenario->clock, $scenario->mirrors(), new Mirrors($archives));

            $archived = $archive->archive(new MirroredHead(MergeScenario::PROJECT, new BranchHead('task', $merged)));

            self::assertSame([$merged, $merged], [$archived->head->commit, $archive->newestOf(MergeScenario::PROJECT, 'task')->head->commit]);
        } finally {
            $scenario->remove();
            new Filesystem()->remove($archives);
        }
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
        $this->forge = new LandedForge(['intakt/task' => LandingRig::FIRST], $this->rig->world);
    }

    private function landedChange(string $branch = 'intakt/task'): FinishLanding
    {
        $job = $this->changeWithAnOpenAttempt($branch);
        $this->settleAsLanded();

        return $job;
    }

    private function changeWithAnOpenAttempt(string $branch = 'intakt/task'): FinishLanding
    {
        $this->forge->heads = [$branch => LandingRig::FIRST];
        $this->rig->hand('alpha', self::PULL, LandingRig::FIRST);
        $this->openInTurn(1, $branch);

        return $this->rig->finishing[0];
    }

    private function openInTurn(int $turn, string $branch = 'intakt/task'): void
    {
        $this->rig->slots()->inTurnOf('alpha', fn (): bool => $this->rig->records()->open(new Land('alpha', self::PULL, LandingRig::FIRST, $turn), new BranchMerge('alpha', $branch, LandingRig::FIRST, 'main', LandingWorld::MAIN)));
    }

    private function settleAsLanded(): void
    {
        $attempt = $this->storedAttempt();
        self::assertNotNull($attempt);
        $this->rig->slots()->inTurnOf('alpha', fn () => $this->rig->records()->settle($attempt, MainStanding::Landed));
    }

    private function timesLanded(): int
    {
        return count(array_keys($this->rig->lines(), 'head_landed alpha '.self::PULL, true));
    }

    private function storedAttempt(): ?LandingAttempt
    {
        return $this->rig->attempts()->of(new ChangeHead('alpha', self::PULL, LandingRig::FIRST), LandingWorld::MAIN);
    }

    // An exception no step expects, because it ends the job on the spot as a killed worker would.
    private function killedWhileFinishing(FinishLanding $job): void
    {
        try {
            $this->rig->deliverFinish($job, $this->forge);
            self::fail('The job must stop at the write.');
        } catch (RuntimeException $killed) {
            self::assertSame('killed', $killed->getMessage());
        }
    }
}
