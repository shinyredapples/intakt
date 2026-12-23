<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\FinishLanding;

use Closure;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\MirroredHead;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\ArchiveBranch\MirrorBranchArchive;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingAttempt;
use Intakt\Core\Merge\Infrastructure\AttemptRecords;
use Intakt\Core\Merge\Infrastructure\LandingAttempts;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\UseCase\FinishLanding\FinishLanding;
use Intakt\Core\Merge\UseCase\FinishLanding\FinishLandingHandler;
use Intakt\Core\Merge\UseCase\FinishLanding\LandedBranch;
use Intakt\Core\Merge\UseCase\FinishLanding\LandedTask;
use Intakt\Core\Merge\UseCase\FinishLanding\LandingUnfinished;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\MainPush;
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
#[UsesClass(LandingAttempt::class)]
#[UsesClass(MainPush::class)]
#[UsesClass(MirrorBranchArchive::class)]
final class FinishLandingHandlerTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';

    private const string COMMENT = LandingRig::FIRST.' landed on `main`, but the forge has not reported this pull request as merged. The branch `task` is kept.';

    private LandingRig $rig;

    private LandedForge $forge;

    public function testALandedChangeClosesItsTaskAndDeletesItsArchivedBranchOnceTheForgeReportsItMerged(): void
    {
        $job = $this->landedChange();
        $this->rig->world->pullState = BranchChangeState::Merged;

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame(['close 12', 'archive task', 'delete task'], $this->forge->writes);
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

        self::assertSame(['close 12', 'archive task', 'delete task'], $this->forge->writes);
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
        self::assertSame(['task' => LandingRig::FIRST], $this->forge->heads);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function writesAJobCanDieAt(): iterable
    {
        yield 'before the task closes' => ['close', ['close 12', 'archive task', 'delete task']];
        yield 'before the branch is archived' => ['archive', ['close 12', 'archive task', 'delete task']];
        yield 'before the branch is deleted' => ['delete', ['close 12', 'archive task', 'archive task', 'delete task']];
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
        try {
            $this->rig->deliverFinish($job, $this->forge);
            self::fail('The job must stop at the write.');
        } catch (RuntimeException $killed) {
            self::assertSame('killed', $killed->getMessage());
        }
        $this->forge->before = [];

        self::assertNull($this->rig->deliverFinish($job, $this->forge));
        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame([$writes, 1], [$this->forge->writes, count($this->rig->world->moved)]);
    }

    /**
     * @return iterable<string, array{Closure(LandedForge): void}>
     */
    public static function branchesThatStay(): iterable
    {
        yield 'a branch already gone' => [static function (LandedForge $forge): void { $forge->heads = []; }];
        yield 'a branch with newer commits' => [static function (LandedForge $forge): void { $forge->heads = ['task' => LandingRig::SECOND]; }];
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

        self::assertSame(['archive task', 'delete task'], $this->forge->writes);
    }

    public function testATaskAPersonReopenedIsLeftOpenAndTheLandingIsFinished(): void
    {
        $job = $this->landedChange();
        $this->rig->world->pullState = BranchChangeState::Merged;
        $this->forge->closing = CloseOutcome::Reopened;

        self::assertNull($this->rig->deliverFinish($job, $this->forge));

        self::assertSame([true, ['close 12', 'archive task', 'delete task']], [$this->rig->world->taskOpen, $this->forge->writes]);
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
        $this->forge = new LandedForge(['task' => LandingRig::FIRST], $this->rig->world);
    }

    private function landedChange(): FinishLanding
    {
        $this->rig->hand('alpha', self::PULL, LandingRig::FIRST);
        $this->rig->deliver(new Land('alpha', self::PULL, LandingRig::FIRST, 1));

        return $this->rig->finishing[0];
    }

    private function changeWithAnOpenAttempt(): FinishLanding
    {
        $this->rig->world->movingMain = static fn (): MainStanding => MainStanding::Unsettled;

        return $this->landedChange();
    }

    private function storedAttempt(): ?LandingAttempt
    {
        return $this->rig->attempts()->of(new ChangeHead('alpha', self::PULL, LandingRig::FIRST), LandingWorld::MAIN);
    }
}
