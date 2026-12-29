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
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Contract\MergeLeftUnlanded;
use Intakt\Core\Merge\Contract\PushedCommit;
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\Infrastructure\LandingJobBusy;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Merge\UseCase\HandReadyHead\HandReadyHead;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\LandHandler;
use Intakt\Core\Merge\UseCase\Land\LandingHeld;
use Intakt\Core\Merge\UseCase\Land\LandingReadiness;
use Intakt\Core\Merge\UseCase\Land\LandingTurnEnded;
use Intakt\Core\Merge\UseCase\Land\MergedHead;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Merge\LandingWorld;
use Intakt\Tests\Core\Merge\LockStoreWithAnInterlude;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

// Change 7 is behind main and holds the slot while change 8 waits, because each answer about the merged head decides which of the two the slot belongs to.
#[Group('persistence')]
#[CoversClass(MergedHead::class)]
#[CoversClass(LandHandler::class)]
#[CoversClass(LandingReadiness::class)]
#[CoversClass(LandingHeld::class)]
#[CoversClass(LandingRefusal::class)]
#[CoversClass(LandingTurnEnded::class)]
#[CoversClass(LandingTurns::class)]
#[CoversClass(LandingJobLocks::class)]
#[CoversClass(LandingJobBusy::class)]
#[CoversClass(MergeLeftUnlanded::class)]
#[UsesClass(LandingSlots::class)]
#[UsesClass(HandReadyHead::class)]
#[UsesClass(LandingNotChanged::class)]
#[UsesClass(PushedCommit::class)]
#[UsesClass(Land::class)]
#[UsesClass(BranchMerge::class)]
#[UsesClass(PreparedMerge::class)]
#[UsesClass(BranchNotPushed::class)]
final class MergedHeadTest extends KernelTestCase
{
    private const array WAITING = ['landing_slot_taken alpha 7', 'landing_merge_prepared alpha 7'];

    private LandingRig $rig;

    private Land $job;

    public function testACleanMergeOfMainIsPublishedAsTheApprovedHeadsOwnMerge(): void
    {
        $this->rig->deliver($this->job);

        self::assertEquals([new PreparedMerge('alpha', 'task', LandingRig::FIRST, LandingRig::THIRD)], $this->rig->world->published);
    }

    /**
     * @return iterable<string, array{list<CiRunState>}>
     */
    public static function undecidedCi(): iterable
    {
        yield 'no run yet' => [[]];
        yield 'a queued run' => [[CiRunState::Queued]];
        yield 'a run still going' => [[CiRunState::Unfinished]];
        yield 'one green run and one still going' => [[CiRunState::Succeeded, CiRunState::Unfinished]];
    }

    // CI of the approved head is green all along, so these also show that it never decides for the merged one.
    /**
     * @param list<CiRunState> $ci
     */
    #[DataProvider('undecidedCi')]
    public function testUndecidedCiOnTheMergedHeadKeepsTheSlotAndRetriesTheJobAMinuteLater(array $ci): void
    {
        $this->rig->world->mergedCi = $ci;

        $held = $this->rig->deliver($this->job);

        $holder = $this->rig->slots()->holderOf('alpha');
        self::assertSame(60_000, $held?->getRetryDelay());
        self::assertSame(['7', 1, LandingRig::THIRD, null, ['8']], [$holder?->change, $holder?->turn, $holder?->merged, $holder?->jobStartedAt, $this->rig->waitingIn('alpha')]);
        self::assertSame(self::WAITING, $this->rig->lines());
    }

    public function testGreenCiOfAnotherCommitDoesNotLandTheMergedHead(): void
    {
        $this->rig->world->mergedCi = [CiRunState::Succeeded];
        $this->rig->world->publishing = function (): void { $this->rig->world->ciHead = LandingRig::SECOND; };

        self::assertNotNull($this->rig->deliver($this->job));
        self::assertSame(self::WAITING, $this->rig->lines());
    }

    public function testAJobThatWaitsForCiOnTheMergedHeadIsNotTakenForADeadOne(): void
    {
        $this->rig->deliver($this->job);

        $this->rig->check()();

        self::assertSame('7', $this->rig->holderOf('alpha'));
    }

    public function testGreenCiOnTheMergedHeadHandsItOffAndPromotesTheNextHead(): void
    {
        $this->rig->deliver($this->job);
        $this->rig->world->mergedCi = [CiRunState::Succeeded];

        self::assertNull($this->rig->deliver($this->job));

        self::assertSame([...self::WAITING, 'landing_attempted alpha 7', 'head_landed alpha 7', 'landing_slot_released alpha 7 merged', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    public function testFailedCiOnTheMergedHeadReleasesTheSlotAndPromotesTheNextHead(): void
    {
        $this->rig->deliver($this->job);
        $this->rig->world->mergedCi = [CiRunState::Failed, CiRunState::Unfinished];

        self::assertNull($this->rig->deliver($this->job));

        self::assertSame([...self::WAITING, 'landing_slot_released alpha 7 merged_head_ci_failed', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    public function testCancelledCiOnTheMergedHeadReleasesTheSlotWithoutCallingItFailed(): void
    {
        $this->rig->deliver($this->job);
        $this->rig->world->mergedCi = [CiRunState::Cancelled];

        self::assertNull($this->rig->deliver($this->job));

        self::assertSame([...self::WAITING, 'landing_refused alpha 7 ci_not_green', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    public function testAJobDeliveredAgainWhileCiRunsNeitherMergesNorPushesAgain(): void
    {
        $this->rig->deliver($this->job);

        $this->rig->deliver($this->job);

        self::assertSame([1, 1], [count($this->rig->world->prepared), count($this->rig->world->published)]);
        self::assertSame(self::WAITING, $this->rig->lines());
    }

    public function testAJobStoppedBetweenTheRecordAndThePushPublishesTheSameMergeOnTheNextDelivery(): void
    {
        $this->stopTheJobBeforeThePush();

        self::assertNotNull($this->rig->deliver($this->job));

        self::assertCount(1, $this->rig->world->prepared);
        self::assertEquals([new PreparedMerge('alpha', 'task', LandingRig::FIRST, LandingRig::THIRD)], $this->rig->world->published);
    }

    public function testAJobThatDiesWhileItPublishesGivesTheSlotToTheNextHead(): void
    {
        $this->stopTheJobBeforeThePush();

        $this->rig->check()();

        self::assertSame([...self::WAITING, 'landing_slot_released alpha 7 job_died', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    /**
     * @return iterable<string, array{Closure(LandingWorld): void, string}>
     */
    public static function reasonsNotToPublish(): iterable
    {
        yield 'a task a person took over' => [static function (LandingWorld $world): void { $world->taskLabels = new Labels('ready', 'hands-off'); }, 'task_hands_off'];
        yield 'a pull request a person took over' => [static function (LandingWorld $world): void { $world->pullLabels = new Labels('hands-off'); }, 'pull_request_hands_off'];
        yield 'an edited pull request' => [static function (LandingWorld $world): void { $world->pullUpdatedAt = new DateTimeImmutable('2026-12-19T10:00:01+00:00'); }, 'pull_request_edited'];
        yield 'an edit the forge gave no later update time' => [static function (LandingWorld $world): void { $world->pullContent = 'edited'; }, 'pull_request_edited'];
        yield 'a closed pull request' => [static function (LandingWorld $world): void { $world->pullOpen = false; }, 'pull_request_not_open'];
        yield 'a pull request turned into a draft' => [static function (LandingWorld $world): void { $world->pullDraft = true; }, 'pull_request_draft'];
        yield 'a pull request retargeted to another branch' => [static function (LandingWorld $world): void { $world->base = 'release'; }, 'base_not_main'];
        yield 'a push to the pull request' => [static function (LandingWorld $world): void { $world->pullHeads['7'] = LandingRig::SECOND; }, 'head_moved'];
        yield 'a head whose repository is gone' => [static function (LandingWorld $world): void { $world->pullBranch = null; }, 'branch_unavailable'];
        yield 'a pull request the forge no longer has' => [static function (LandingWorld $world): void { $world->pullMissing = true; }, 'unreadable'];
    }

    /**
     * @param Closure(LandingWorld): void $change
     */
    #[DataProvider('reasonsNotToPublish')]
    public function testARecordedMergeIsNotPublishedOnceThePullRequestOrItsTaskChanged(Closure $change, string $cause): void
    {
        $this->stopTheJobBeforeThePush();
        $change($this->rig->world);

        self::assertNull($this->rig->deliver($this->job));

        self::assertSame([], $this->rig->world->published);
        self::assertSame([...self::WAITING, 'landing_refused alpha 7 '.$cause, 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    /**
     * @return iterable<string, array{DateTimeImmutable}>
     */
    public static function timesThePushGivesThePullRequest(): iterable
    {
        yield 'after the hand-off' => [new DateTimeImmutable('2026-12-19T10:00:01+00:00')];
        yield 'before the hand-off, by a forge clock that runs behind' => [new DateTimeImmutable('2026-12-19T09:59:58+00:00')];
    }

    #[DataProvider('timesThePushGivesThePullRequest')]
    public function testAPullRequestUpdatedByThePushStillLands(DateTimeImmutable $pushedAt): void
    {
        $this->rig->world->publishing = function () use ($pushedAt): void { $this->rig->world->pullUpdatedAt = $pushedAt; };
        $this->rig->deliver($this->job);
        $this->rig->world->mergedCi = [CiRunState::Succeeded];

        $this->rig->deliver($this->job);

        self::assertContains('landing_slot_released alpha 7 merged', $this->rig->lines());
    }

    #[DataProvider('timesThePushGivesThePullRequest')]
    public function testAPullRequestEditedAfterThePushIsNotHandedOff(DateTimeImmutable $pushedAt): void
    {
        $this->rig->world->publishing = function () use ($pushedAt): void { $this->rig->world->pullUpdatedAt = $pushedAt; };
        $this->rig->deliver($this->job);
        $this->rig->world->pullUpdatedAt = new DateTimeImmutable('2026-12-19T10:00:30+00:00');
        $this->rig->world->mergedCi = [CiRunState::Succeeded];

        self::assertNull($this->rig->deliver($this->job));

        self::assertSame([...self::WAITING, 'landing_refused alpha 7 pull_request_edited', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    /**
     * @return iterable<string, array{Closure(self): void}>
     */
    public static function publishedMergesNobodyReadBack(): iterable
    {
        yield 'the read after the push failed' => [static function (self $test): void { $test->failTheReadAfterThePush(); }];
        yield 'the worker died after the push' => [static function (self $test): void { $test->stopTheJobAfterThePush(); }];
    }

    // Edited before any read showed the merge, because the update time that read finds is then the edit's and not the push's.
    /**
     * @param Closure(self): void $given
     */
    #[DataProvider('publishedMergesNobodyReadBack')]
    public function testAnEditBeforeThePublishedMergeIsFirstReadBackIsNotHandedOff(Closure $given): void
    {
        $given($this);
        $this->rig->world->pullContent = 'edited';
        $this->rig->world->pullUpdatedAt = new DateTimeImmutable('2026-12-19T10:00:30+00:00');

        $this->deliverWithCi(CiRunState::Succeeded);

        self::assertSame([...self::WAITING, 'landing_refused alpha 7 pull_request_edited', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    /**
     * @param Closure(self): void $given
     */
    #[DataProvider('publishedMergesNobodyReadBack')]
    public function testAnUneditedMergeThatIsReadBackLateStillLands(Closure $given): void
    {
        $given($this);

        $this->deliverWithCi(CiRunState::Succeeded);

        self::assertContains('landing_slot_released alpha 7 merged', $this->rig->lines());
    }

    public function testAnEditWhileTheMergeIsPushedIsNotHandedOff(): void
    {
        $this->rig->world->publishing = function (): void { $this->rig->world->pullContent = 'edited'; };

        self::assertNull($this->rig->deliver($this->job));

        self::assertContains('landing_refused alpha 7 pull_request_edited', $this->rig->lines());
    }

    // The update time stays, because the forge counts whole seconds and an edit can share the second of the push.
    public function testAnEditInTheSameSecondAsThePushIsNotHandedOff(): void
    {
        $this->rig->deliver($this->job);
        $this->rig->world->pullContent = 'edited';

        $this->deliverWithCi(CiRunState::Succeeded);

        self::assertContains('landing_refused alpha 7 pull_request_edited', $this->rig->lines());
    }

    /**
     * @return iterable<string, array{Closure(self): void}>
     */
    public static function turnsThatDoNotLandTheirMerge(): iterable
    {
        yield 'failed CI' => [static function (self $test): void { $test->deliverWithCi(CiRunState::Failed); }];
        yield 'cancelled CI' => [static function (self $test): void { $test->deliverWithCi(CiRunState::Cancelled); }];
        yield 'the wait ceiling' => [static function (self $test): void { $test->endTheTurnAtTheCeiling(); }];
        yield 'a job that died' => [static function (self $test): void {
            $test->rig->slots()->markJobStarted('alpha', 1, $test->rig->clock->now());
            $test->rig->check()();
        }];
    }

    /**
     * @param Closure(self): void $end
     */
    #[DataProvider('turnsThatDoNotLandTheirMerge')]
    public function testAPublishedMergeWhoseTurnEndsWithoutLandingIsSentBackForReview(Closure $end): void
    {
        $this->rig->deliver($this->job);

        $end($this);

        self::assertSame('8', $this->rig->holderOf('alpha'));
        self::assertEquals([new MergeLeftUnlanded('alpha', '7', LandingRig::THIRD)], $this->rig->unlanded);
    }

    // The check read the slot before the job recorded its merge, because only then does its own copy of the turn know of none.
    public function testAMergeRecordedAfterTheTimedCheckReadTheSlotIsStillSentBackForReview(): void
    {
        $read = $this->rig->slots()->holderOf('alpha');
        self::assertNotNull($read);
        $this->rig->deliver($this->job);

        $this->rig->slots()->inTurnOf('alpha', fn (): bool => $this->rig->turns()->releaseTurn($read, LandingRelease::WaitCeiling));

        self::assertEquals([new MergeLeftUnlanded('alpha', '7', LandingRig::THIRD)], $this->rig->unlanded);
    }

    public function testAHandedOffMergeIsNotSentBackForReview(): void
    {
        $this->rig->deliver($this->job);

        $this->deliverWithCi(CiRunState::Succeeded);

        self::assertSame([], $this->rig->unlanded);
    }

    /**
     * @return iterable<string, array{Closure(LandingWorld): void, string}>
     */
    public static function changesWhileCiIsRead(): iterable
    {
        yield 'a task a person took over' => [static function (LandingWorld $world): void { $world->taskLabels = new Labels('ready', 'hands-off'); }, 'task_hands_off'];
        yield 'a push to the pull request' => [static function (LandingWorld $world): void { $world->pullHeads['7'] = LandingRig::SECOND; }, 'head_moved'];
    }

    // Forced while the green answer is read, because only a second look at the pull request and the task can see it.
    /**
     * @param Closure(LandingWorld): void $change
     */
    #[DataProvider('changesWhileCiIsRead')]
    public function testAChangeWhileGreenCiOfTheMergedHeadIsReadStopsTheHandOff(Closure $change, string $cause): void
    {
        $this->rig->deliver($this->job);
        $this->rig->world->mergedCi = [CiRunState::Succeeded];
        $this->rig->world->duringCiRead = fn () => $change($this->rig->world);

        $this->rig->deliver($this->job);

        self::assertSame([...self::WAITING, 'landing_refused alpha 7 '.$cause, 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    public function testAPullRequestThatStillShowsTheApprovedHeadKeepsWaiting(): void
    {
        $this->rig->deliver($this->job);
        $this->rig->world->mergedCi = [CiRunState::Succeeded];
        $this->rig->world->duringCiRead = function (): void { $this->rig->world->pullHeads['7'] = LandingRig::FIRST; };

        self::assertNotNull($this->rig->deliver($this->job));
        self::assertSame(self::WAITING, $this->rig->lines());
    }

    // The forge's clock runs two seconds behind, because only then is the reset still older than the hand-off.
    public function testABranchPutBackToTheApprovedHeadAfterThePushIsNotPushedAgain(): void
    {
        $this->rig->world->publishing = function (): void { $this->rig->world->pullUpdatedAt = new DateTimeImmutable('2026-12-19T09:59:58+00:00'); };
        $this->rig->deliver($this->job);
        $this->rig->world->pullHeads['7'] = LandingRig::FIRST;
        $this->rig->world->pullUpdatedAt = new DateTimeImmutable('2026-12-19T09:59:59+00:00');

        $this->deliverWithCi(CiRunState::Succeeded);

        self::assertSame(1, $this->rig->world->publications);
        self::assertSame([...self::WAITING, 'landing_refused alpha 7 pull_request_edited', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    // No later update time, so the answer may as well be an old one the forge still serves.
    public function testAnOldAnswerThatShowsTheApprovedHeadAgainWaitsWithoutAnotherPush(): void
    {
        $this->rig->deliver($this->job);
        $this->rig->world->pullHeads['7'] = LandingRig::FIRST;
        $this->rig->world->mergedCi = [CiRunState::Succeeded];

        self::assertNotNull($this->rig->deliver($this->job));

        self::assertSame(1, $this->rig->world->publications);
        self::assertSame(self::WAITING, $this->rig->lines());
    }

    public function testAWaitCeilingReachedDuringThePushEndsTheTurnOnlyAfterThePush(): void
    {
        $holderDuringThePush = null;
        $this->rig->world->publishing = function () use (&$holderDuringThePush): void {
            $this->endTheTurnAtTheCeiling();
            $holderDuringThePush = $this->rig->holderOf('alpha');
        };
        $this->rig->deliver($this->job);

        $this->rig->check()();

        self::assertSame(['7', '8'], [$holderDuringThePush, $this->rig->holderOf('alpha')]);
        self::assertEquals([new MergeLeftUnlanded('alpha', '7', LandingRig::THIRD)], $this->rig->unlanded);
    }

    /**
     * @return iterable<string, array{Closure(HandReadyHead): mixed}>
     */
    public static function releasesOfTheHolder(): iterable
    {
        yield 'by hand' => [static fn (HandReadyHead $queue): bool => $queue->release('alpha', new ChangeId('7'), LandingRelease::NoLongerReady)];
        yield 'by a listing without the pull request' => [static fn (HandReadyHead $queue): array => $queue->releaseClosed('alpha', [])];
        yield 'by another commit' => [static fn (HandReadyHead $queue): bool => $queue->receivePush(new PushedCommit('alpha', new ChangeId('7'), new CommitId(str_repeat('4', 40))), static fn (): null => null)];
    }

    /**
     * @param Closure(HandReadyHead): mixed $release
     */
    #[DataProvider('releasesOfTheHolder')]
    public function testAReleaseDuringThePushFailsSoItsCallerTriesAgain(Closure $release): void
    {
        $refused = null;
        $this->rig->world->publishing = function () use ($release, &$refused): void {
            try {
                $release($this->rig->queue());
            } catch (LandingNotChanged $busy) {
                $refused = $busy;
            }
        };

        self::assertNotNull($this->rig->deliver($this->job));

        self::assertInstanceOf(LandingNotChanged::class, $refused);
        self::assertSame(self::WAITING, $this->rig->lines());
        $release($this->rig->queue());
        self::assertNotSame('7', $this->rig->holderOf('alpha'));
    }

    public function testARefusedPushReleasesTheSlotAndPromotesTheNextHead(): void
    {
        $this->rig->world->publishing = static fn (): never => throw BranchNotPushed::because('the remote branch task moved since the merge was prepared');

        self::assertNull($this->rig->deliver($this->job));

        self::assertSame([...self::WAITING, 'landing_refused alpha 7 merge_not_published', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    public function testAPushWhoseAnswerWasLostCountsOnceThePullRequestShowsTheMerge(): void
    {
        $this->rig->world->publishing = function (PreparedMerge $merge): never {
            $this->rig->world->showOnThePullRequest($merge);

            throw BranchNotPushed::because('the remote cannot be read back');
        };

        self::assertNotNull($this->rig->deliver($this->job));
        self::assertSame(self::WAITING, $this->rig->lines());
    }

    public function testARateLimitWhileTheMergedHeadWaitsRetriesTheJobAtTheReset(): void
    {
        $this->rig->deliver($this->job);
        $this->rig->world->rateLimitedUntil = $this->rig->clock->now()->modify('+90 seconds');

        $held = $this->rig->deliver($this->job);

        self::assertSame([90_000, '7', null], [$held?->getRetryDelay(), $this->rig->holderOf('alpha'), $this->rig->slots()->holderOf('alpha')?->jobStartedAt]);
    }

    // One failed read must not cost a published merge its turn, because the head would then need its reviews again.
    public function testAFailedReadWhileTheMergedHeadWaitsKeepsTheSlot(): void
    {
        $this->rig->deliver($this->job);
        $this->rig->world->unreachable = true;

        self::assertNotNull($this->rig->deliver($this->job));
        self::assertSame(self::WAITING, $this->rig->lines());
    }

    // Its author's branch gets no push either, because the pull request cannot land by moving main and a bot rebases its own branch.
    public function testAPullRequestIntaktDidNotOpenGetsNoPushToItsBranchOrToMain(): void
    {
        $this->rig->world->pullOpenedByIntakt = false;

        self::assertNull($this->rig->deliver($this->job));

        self::assertSame([0, []], [$this->rig->world->publications, $this->rig->world->moved]);
        self::assertSame(['landing_slot_taken alpha 7', 'landing_refused alpha 7 not_opened_by_intakt', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    // Forced while CI is read, because CI tested the merge of the earlier main and says nothing about this one.
    public function testMainThatMovedWhileTheMergedHeadWaitedForCiStopsTheLanding(): void
    {
        $this->rig->deliver($this->job);
        $this->rig->world->mergedCi = [CiRunState::Succeeded];
        $this->rig->world->duringCiRead = function (): void { $this->rig->world->mainTip = static fn (): string => LandingRig::SECOND; };

        self::assertNull($this->rig->deliver($this->job));

        self::assertSame([], $this->rig->world->moved);
        self::assertSame([...self::WAITING, 'landing_refused alpha 7 main_moved', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    /**
     * @return iterable<string, array{ProtectedChanges}>
     */
    public static function protectedMerges(): iterable
    {
        yield 'a path protected since' => [ProtectedChanges::touching(new Paths('bin/check'))];
        yield 'a merge that can no longer be read' => [ProtectedChanges::unreadable('the head is not in the mirror')];
    }

    #[DataProvider('protectedMerges')]
    public function testAGreenMergedHeadThatIsProtectedByThenGivesTheSlotToTheNextHead(ProtectedChanges $changes): void
    {
        $this->rig->deliver($this->job);
        $this->rig->world->protectedChanges = $changes;

        $this->deliverWithCi(CiRunState::Succeeded);

        self::assertSame([], $this->rig->world->moved);
        self::assertSame([...self::WAITING, 'landing_refused alpha 7 protected_paths', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    public function testTheProtectedPathCheckBeforeThePushJudgesTheMergeAgainstTheMainItHolds(): void
    {
        $judged = [];
        $this->rig->deliver($this->job);
        $this->rig->world->protecting = static function (BranchMerge $landing) use (&$judged): ProtectedChanges {
            $judged[] = $landing;

            return ProtectedChanges::touching(new Paths());
        };

        $this->deliverWithCi(CiRunState::Succeeded);

        self::assertEquals([new BranchMerge('alpha', 'task', LandingRig::THIRD, 'main', LandingWorld::MAIN)], $judged);
        self::assertEquals($judged, $this->rig->world->moved);
    }

    // Forced inside the check, because git reads the whole change there and a person can take the item over meanwhile.
    /**
     * @param Closure(LandingWorld): void $change
     */
    #[DataProvider('changesWhileCiIsRead')]
    public function testAChangeDuringTheProtectedPathCheckOfTheMergedHeadStopsTheLanding(Closure $change, string $cause): void
    {
        $this->rig->deliver($this->job);
        $this->rig->world->protecting = function () use ($change): ProtectedChanges {
            $change($this->rig->world);

            return ProtectedChanges::touching(new Paths());
        };

        $this->deliverWithCi(CiRunState::Succeeded);

        self::assertSame([], $this->rig->world->moved);
        self::assertSame([...self::WAITING, 'landing_refused alpha 7 '.$cause, 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    // As the release before leaves it, because an update can come in while a merged head waits for its CI.
    public function testAMergeRecordedWithoutTheMainItHoldsDoesNotLand(): void
    {
        $this->rig->deliver($this->job);
        $this->rig->connection()->executeStatement('UPDATE landing_slot SET merged_main = NULL');

        $this->deliverWithCi(CiRunState::Succeeded);

        self::assertSame([], $this->rig->world->moved);
        self::assertContains('landing_refused alpha 7 main_moved', $this->rig->lines());
    }

    // Forced at the lock of the push, because that is the last moment another worker can still end the turn.
    public function testATurnThatEndsAsTheJobTakesTheLockOfThePushPublishesNothing(): void
    {
        $this->rig->slots()->keepPreparedMerge('alpha', 1, LandingRig::THIRD);
        $mergedHead = $this->rig->mergedHead($this->rig->slots(), new LockFactory(new LockStoreWithAnInterlude($this->endTheTurnAtTheCeiling(...))));

        try {
            $mergedHead->outcomeOf($this->job, $this->rig->clock->now(), LandingRig::THIRD);
            self::fail('The ended turn must stop the job.');
        } catch (LandingTurnEnded) {
            self::assertSame([0, '8'], [$this->rig->world->publications, $this->rig->holderOf('alpha')]);
        }
    }

    // Forced in the last read before the push, because the turn check has to come after it.
    public function testATurnThatEndsRightBeforeThePushPublishesNothing(): void
    {
        $this->stopTheJobBeforeThePush();
        $this->endTheTurnInTheNextReadOfMain();
        $this->rig->world->reads = [];

        self::assertNull($this->rig->deliver($this->job));

        self::assertSame([[], 1, '8'], [$this->rig->world->published, $this->rig->world->publications, $this->rig->holderOf('alpha')]);
        self::assertNotContains('ci', $this->rig->world->reads);
    }

    /**
     * @return iterable<string, array{Closure(self): void}>
     */
    public static function publishedMerges(): iterable
    {
        yield 'published by an earlier delivery' => [static function (self $test): void {
            $test->rig->deliver($test->job);
            $test->endTheTurnInTheNextReadOfMain();
        }];
        yield 'published by this delivery' => [static function (self $test): void {
            $test->rig->world->publishing = static function () use ($test): void { $test->endTheTurnInTheNextReadOfMain(); };
        }];
    }

    // The pull request keeps its old update time, because a later one would already refuse the ended turn as an edit before its CI is read.
    /**
     * @param Closure(self): void $given
     */
    #[DataProvider('publishedMerges')]
    public function testATurnThatEndsWhileThePublishedMergeIsReadBackReadsNoCiOfIt(Closure $given): void
    {
        $given($this);
        $this->rig->world->reads = [];

        self::assertNull($this->rig->deliver($this->job));

        self::assertSame(['8', 1], [$this->rig->holderOf('alpha'), $this->rig->world->publications]);
        self::assertNotSame('ci', array_last($this->rig->world->reads));
    }

    public function testATurnThatEndsWhileGreenCiIsReadLeavesTheNextHeadHoldingTheSlot(): void
    {
        $this->rig->deliver($this->job);
        $this->rig->world->mergedCi = [CiRunState::Succeeded];
        $this->rig->world->duringCiRead = $this->endTheTurnAtTheCeiling(...);

        self::assertNull($this->rig->deliver($this->job));

        self::assertSame(['8', 2], [$this->rig->holderOf('alpha'), $this->rig->slots()->holderOf('alpha')?->turn]);
        self::assertSame([...self::WAITING, 'landing_slot_released alpha 7 wait_ceiling', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    public function testATurnThatEndsWhileUndecidedCiIsReadIsNotRetried(): void
    {
        $this->rig->deliver($this->job);
        $this->rig->world->duringCiRead = $this->endTheTurnAtTheCeiling(...);

        self::assertNull($this->rig->deliver($this->job));

        self::assertSame('8', $this->rig->holderOf('alpha'));
    }

    public function testAMergedHeadWhoseCiNeverEndsGivesTheSlotBackAtTheWaitCeiling(): void
    {
        $this->rig->deliver($this->job);
        $this->endTheTurnAtTheCeiling();

        self::assertNull($this->rig->deliver($this->job));

        self::assertSame([...self::WAITING, 'landing_slot_released alpha 7 wait_ceiling', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    public function testADrainWhileTheMergedHeadWaitsAsksTheForgeNothing(): void
    {
        $this->rig->deliver($this->job);
        $this->rig->world->merges = StartDecision::Draining;
        $this->rig->world->reads = [];

        self::assertNotNull($this->rig->deliver($this->job));
        self::assertSame([[], '7'], [$this->rig->world->reads, $this->rig->holderOf('alpha')]);
    }

    public function testABudgetBackOffStillPublishesTheMergeAndHandsTheMergedHeadOff(): void
    {
        $container = self::getContainer();
        $container->get(Holds::class)->hold(SharedHold::BudgetBackOff, $container->get(ClockInterface::class)->now()->modify('+1 hour'));
        $guard = $container->get(StartGuard::class);
        $this->rig->deliver($this->job, $guard);
        $this->rig->world->mergedCi = [CiRunState::Succeeded];

        $this->rig->deliver($this->job, $guard);

        self::assertContains(SharedHold::BudgetBackOff, $container->get(Holds::class)->sharedInEffect());
        self::assertCount(1, $this->rig->world->published);
        self::assertContains('landing_slot_released alpha 7 merged', $this->rig->lines());
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
        $this->rig->world->preparing = static fn (BranchMerge $merge): PreparedMerge => new PreparedMerge($merge->project, $merge->branch, $merge->head, LandingRig::THIRD);
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->job = new Land('alpha', '7', LandingRig::FIRST, 1);
    }

    private function failTheReadAfterThePush(): void
    {
        $this->rig->world->publishing = function (): void {
            $this->rig->world->pullUpdatedAt = new DateTimeImmutable('2026-12-19T10:00:01+00:00');
            $this->rig->world->unreachable = true;
        };

        self::assertNotNull($this->rig->deliver($this->job));
        self::assertNull($this->rig->slots()->holderOf('alpha')?->mergeShownAt);

        $this->rig->world->unreachable = false;
    }

    private function stopTheJobAfterThePush(): void
    {
        $this->stopTheJobWhilePublishing(function (PreparedMerge $merge): never {
            $this->rig->world->pullUpdatedAt = new DateTimeImmutable('2026-12-19T10:00:01+00:00');
            $this->rig->world->showOnThePullRequest($merge);

            throw new RuntimeException('killed');
        });
    }

    private function stopTheJobBeforeThePush(): void
    {
        $this->stopTheJobWhilePublishing(static fn (): never => throw new RuntimeException('killed'));
    }

    // An exception no step expects, because it ends the job at that exact point as a killed worker would.
    /**
     * @param Closure(PreparedMerge): never $publishing
     */
    private function stopTheJobWhilePublishing(Closure $publishing): void
    {
        $this->rig->world->publishing = $publishing;

        try {
            $this->rig->deliver($this->job);
            self::fail('The job must stop while it publishes.');
        } catch (RuntimeException $killed) {
            self::assertSame('killed', $killed->getMessage());
        }

        $this->rig->world->publishing = null;
    }

    private function endTheTurnInTheNextReadOfMain(): void
    {
        $this->rig->world->mainTip = function (): string {
            if ('7' === $this->rig->holderOf('alpha')) {
                $this->endTheTurnAtTheCeiling();
            }

            return LandingWorld::MAIN;
        };
    }

    private function endTheTurnAtTheCeiling(): void
    {
        $this->rig->clock->sleep(20 * 60);
        $this->rig->check()();
    }

    private function deliverWithCi(CiRunState $state): void
    {
        $this->rig->world->mergedCi = [$state];
        $this->rig->deliver($this->job);
    }
}
