<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\AdmitToReviewLane;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\StartRefused;
use Intakt\Core\Lanes\Domain\AdmittedHead;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\RedCiSendBack;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewCycleLimit;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\RedCiSendBacks;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\Infrastructure\UsedReviewCycles;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\AdmitToReviewLane;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\ReviewCycles;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\HandleMissedCiStart;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Core\Lanes\UseCase\SendBackRedHead\SendBackRedHead;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\PublicationBusy;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\DiscardedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\RecordingCommandBus;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;

#[Group('persistence')]
#[CoversClass(AdmitToReviewLane::class)]
#[CoversClass(ReviewCycles::class)]
#[CoversClass(SendBackRedHead::class)]
#[CoversClass(RedCiSendBacks::class)]
#[CoversClass(RedCiSendBack::class)]
#[CoversClass(UsedReviewCycles::class)]
#[UsesClass(CiRun::class)]
#[UsesClass(CiRunOrigin::class)]
#[UsesClass(ReviewCycleLimit::class)]
#[UsesClass(LookAtQueuedHead::class)]
#[UsesClass(ReviewAdmission::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(ReviewLaneChoice::class)]
#[UsesClass(LookedHead::class)]
#[UsesClass(HeadLook::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(CiState::class)]
#[UsesClass(GitHubCiRuns::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(HandleMissedCiStart::class)]
#[UsesClass(AdmittedHead::class)]
#[UsesClass(StartedRounds::class)]
#[UsesClass(StartedRound::class)]
#[UsesClass(PendingHeads::class)]
#[UsesClass(DiscardedRounds::class)]
#[UsesClass(QueuedRound::class)]
#[UsesClass(StartRefused::class)]
#[UsesClass(ChangePublications::class)]
#[UsesClass(PublicationBusy::class)]
final class AdmitToReviewLaneTest extends KernelTestCase
{
    // The recorded GitHub answers' head, because the mapping keeps only the runs of the head it was asked about; the projects tell the heads apart.
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string PENDING = 'runs_in_progress.json';
    private const string GREEN = 'runs_green.json';
    private const string REPLACEMENT = '2222222222222222222222222222222222222222';
    // Not the shipped default, so a test passes only when the configured number is the one applied.
    private const int CYCLE_LIMIT = 2;
    private const string RED_ONE = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
    private const string RED_TWO = 'a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2';
    private const string RED_THREE = 'a3a3a3a3a3a3a3a3a3a3a3a3a3a3a3a3a3a3a3a3';
    private const string RED_FOUR = 'a4a4a4a4a4a4a4a4a4a4a4a4a4a4a4a4a4a4a4a4';
    private const string GREEN_HEAD = 'b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1';

    private MockClock $clock;
    private ChangeRequests $requests;
    private InMemoryLedger $ledger;
    // Kept apart from the in-memory ledger, because one test records into the install's own.
    private Ledger $recordsTo;

    public function testAHeadWhoseCiFinishedIsChosenBeforeAnOlderHeadWhoseCiIsPendingAndStaysQueued(): void
    {
        $this->queue('pending');
        $this->clock->sleep(60);
        $this->queue('finished');

        $chosen = $this->admit(['pending' => self::PENDING, 'finished' => self::GREEN], 1);

        self::assertSame([['finished'], ['finished', 'pending'], '10:00:59'], [$this->projectsOf($chosen), $this->stillQueued(), $this->queued('finished')->lookAgainAt->format('H:i:s')]);
    }

    public function testAChosenFinishedHeadThatNoRoundStartRemovedIsChosenAgainOnTheNextTurn(): void
    {
        $this->queue('finished');
        $this->admit(['finished' => self::GREEN], 1);
        $this->clock->sleep(60);

        self::assertSame(['finished'], $this->projectsOf($this->admit(['finished' => self::GREEN], 1)));
    }

    public function testAHeadPendingForThirtyMinutesIsChosenStaysDueAndIsChosenAgainOnTheNextTurn(): void
    {
        $this->queue('slow');
        $this->admitNothing(['slow' => self::PENDING]);
        $this->clock->sleep(30 * 60);

        $chosen = $this->admit(['slow' => self::PENDING], 1);

        self::assertSame([['slow'], ['slow'], '10:00:59'], [$this->projectsOf($chosen), $this->stillQueued(), $this->queued('slow')->lookAgainAt->format('H:i:s')]);
        self::assertSame(['slow'], $this->projectsOf($this->admit(['slow' => self::PENDING], 1)), 'A round start that never came leaves the head for the next turn.');
    }

    public function testAHeadPendingForTwentyNineMinutesStaysQueuedAndIsLookedAtAgainAMinuteLater(): void
    {
        $this->queue('slow');
        $this->admitNothing(['slow' => self::PENDING]);
        $this->clock->sleep(29 * 60);

        $taken = $this->admit(['slow' => self::PENDING], 1);

        self::assertSame([[], '10:30:00'], [$taken, $this->queued('slow')->lookAgainAt->format('H:i:s')]);
    }

    public function testAFinishedHeadChosenFirstLeavesNoSecondFreeSlotIdleAndBothStayQueued(): void
    {
        $this->queue('slow');
        $this->admitNothing(['slow' => self::PENDING]);
        $this->clock->sleep(30 * 60);
        $this->queue('finished');

        $chosen = $this->admit(['slow' => self::PENDING, 'finished' => self::GREEN], 2);

        self::assertSame([['finished', 'slow'], ['finished', 'slow']], [$this->projectsOf($chosen), $this->stillQueued()]);
    }

    public function testAPendingHeadThatIsChosenKeepsItsDueTimeWhileOneLeftOverIsPostponed(): void
    {
        $this->queue('slow');
        $this->queue('other');
        $this->queue('third');
        $this->admitNothing(['slow' => self::PENDING, 'other' => self::PENDING, 'third' => self::PENDING]);
        $this->clock->sleep(30 * 60);

        $chosen = $this->admit(['slow' => self::PENDING, 'other' => self::PENDING, 'third' => self::PENDING], 1);

        self::assertSame([['slow'], ['other', 'slow', 'third'], '10:00:59', '10:31:00', '10:31:00'], [$this->projectsOf($chosen), $this->stillQueued(), $this->queued('slow')->lookAgainAt->format('H:i:s'), $this->queued('other')->lookAgainAt->format('H:i:s'), $this->queued('third')->lookAgainAt->format('H:i:s')]);
    }

    public function testAHeadThatIsNotDueYetIsNotLookedAt(): void
    {
        $this->queue('finished');
        $this->heads()->lookAgainAt($this->queued('finished'), $this->clock->now()->modify('+1 minute'));

        $taken = $this->admit(['finished' => self::GREEN], 1);

        self::assertSame([[], 0], [$taken, $this->queued('finished')->looks]);
    }

    public function testAChosenHeadStaysQueuedAndDueWhileTheLaneLockIsBusy(): void
    {
        $this->queue('finished');
        $held = self::getContainer()->get(LockFactory::class)->createLock(AdmitToReviewLane::LANE_LOCK);
        self::assertTrue($held->acquire(false));

        try {
            $taken = $this->admit(['finished' => self::GREEN], 1);
        } finally {
            $held->release();
        }

        self::assertSame([[], '10:00:00'], [$taken, $this->queued('finished')->lookAgainAt->format('H:i:s')]);
        self::assertSame(['finished'], $this->projectsOf($this->admit(['finished' => self::GREEN], 1)), 'The next turn chooses the head once the lock is free.');
    }

    public function testNoFreeSlotChoosesNothingAndLeavesAFinishedHeadDue(): void
    {
        $this->queue('finished');

        $taken = $this->admit(['finished' => self::GREEN], 0);

        self::assertSame([[], ['finished'], '10:00:00'], [$taken, $this->stillQueued(), $this->queued('finished')->lookAgainAt->format('H:i:s')]);
    }

    public function testAFailedSecondPostponementPutsBackTheFirstAndLeavesTheChosenHeadDue(): void
    {
        $this->skipUnlessSqlite();
        $this->queue('finished');
        $this->clock->sleep(1);
        $this->queue('first');
        $this->clock->sleep(1);
        $this->queue('second');
        $this->createSqliteTrigger("CREATE TEMP TRIGGER fail_second BEFORE UPDATE OF look_again_at ON review_lane_head WHEN OLD.project = 'second' BEGIN SELECT RAISE(ABORT, 'forced second postponement failure'); END");

        try {
            $this->admit(['finished' => self::GREEN, 'first' => self::PENDING, 'second' => self::PENDING], 1);
            self::fail('Expected the second postponement to fail.');
        } catch (DriverException $failure) {
            self::assertStringContainsString('forced second postponement failure', $failure->getMessage());
        }

        self::assertSame([['finished', 'first', 'second'], '10:00:01'], [$this->projectsOf($this->heads()->due($this->clock->now())), $this->queued('first')->lookAgainAt->format('H:i:s')]);
    }

    public function testAStaleChoiceDoesNotIdleAFreeSlot(): void
    {
        $this->queue('stale');
        $this->clock->sleep(1);
        $this->queue('finished');
        $this->clock->sleep(1);
        $this->queue('aged');
        $aged = $this->queued('aged');
        $this->heads()->recordPending($aged, $this->clock->now(), 1);
        $this->clock->sleep(1800);
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(function (string $project): CiState {
            if ('aged' === $project) {
                $stale = $this->queued('stale');
                $this->heads()->recordFailed($stale, (int) $this->heads()->startLook($stale));

                return $this->ciOf(self::PENDING);
            }

            return $this->ciOf(self::GREEN);
        });

        self::assertSame(['finished', 'aged'], $this->projectsOf($this->admitWith($forge, 2)));
    }

    public function testASecondStaleBackupDoesNotIdleTheSlotEither(): void
    {
        $this->queue('stale');
        $this->clock->sleep(1);
        $this->queue('finished');
        $this->clock->sleep(1);
        $this->queue('backup');
        $this->clock->sleep(1);
        $this->queue('aged');
        $this->heads()->recordPending($this->queued('aged'), $this->clock->now(), 1);
        $this->clock->sleep(1800);
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(function (string $project): CiState {
            if ('aged' === $project) {
                foreach (['stale', 'backup'] as $name) {
                    $stale = $this->queued($name);
                    $this->heads()->recordFailed($stale, (int) $this->heads()->startLook($stale));
                }

                return $this->ciOf(self::PENDING);
            }

            return $this->ciOf(self::GREEN);
        });

        self::assertSame(['finished', 'aged'], $this->projectsOf($this->admitWith($forge, 2)));
    }

    public function testAnUnusedPendingBackupGetsATimeToLookAgain(): void
    {
        $this->queue('finished');
        $this->clock->sleep(1);
        $this->queue('aged');
        $this->heads()->recordPending($this->queued('aged'), $this->clock->now(), 1);
        $this->clock->sleep(1800);

        $taken = $this->admit(['finished' => self::GREEN, 'aged' => self::PENDING], 1);

        self::assertSame([['finished'], ['aged', 'finished'], '10:31:01'], [$this->projectsOf($taken), $this->stillQueued(), $this->queued('aged')->lookAgainAt->format('H:i:s')]);
    }

    public function testAPendingBackupThatFillsAStaleChoicesSlotIsNeverPostponedAndStaysDue(): void
    {
        $this->skipUnlessSqlite();
        $this->queue('stale');
        $this->clock->sleep(1);
        $this->queue('aged');
        $this->heads()->recordPending($this->queued('aged'), $this->clock->now(), 1);
        $this->clock->sleep(1800);
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(function (string $project): CiState {
            if ('aged' === $project) {
                $stale = $this->queued('stale');
                $this->heads()->recordFailed($stale, (int) $this->heads()->startLook($stale));

                return $this->ciOf(self::PENDING);
            }

            return $this->ciOf(self::GREEN);
        });
        $this->createSqliteTrigger("CREATE TEMP TRIGGER fail_deferral BEFORE UPDATE OF look_again_at ON review_lane_head WHEN OLD.project = 'aged' AND NEW.look_again_at > OLD.look_again_at BEGIN SELECT RAISE(ABORT, 'unexpected postponement'); END");

        self::assertSame(['aged'], $this->projectsOf($this->admitWith($forge, 1)));
        self::assertSame([['stale', 'aged'], '10:00:00'], [$this->projectsOf($this->heads()->due($this->clock->now())), $this->queued('aged')->lookAgainAt->format('H:i:s')]);
    }

    public function testAPendingHeadLeftOverWhileTheLaneLockIsBusyGetsATimeToLookAgain(): void
    {
        $this->queue('finished');
        $this->clock->sleep(1);
        $this->queue('pending');
        $held = self::getContainer()->get(LockFactory::class)->createLock(AdmitToReviewLane::LANE_LOCK);
        self::assertTrue($held->acquire(false));

        try {
            $taken = $this->admit(['finished' => self::GREEN, 'pending' => self::PENDING], 1);
        } finally {
            $held->release();
        }

        self::assertSame([[], '10:00:00', '10:01:01'], [$taken, $this->queued('finished')->lookAgainAt->format('H:i:s'), $this->queued('pending')->lookAgainAt->format('H:i:s')]);
    }

    public function testAHeadWhoseCiAnotherLookFoundRedMeanwhileIsNotChosen(): void
    {
        $this->queue('first');
        $this->clock->sleep(1);
        $this->queue('second');
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(function (string $project): CiState {
            if ('second' === $project) {
                $first = $this->queued('first');
                $this->heads()->recordFailed($first, (int) $this->heads()->startLook($first));

                return $this->ciOf(self::PENDING);
            }

            return $this->ciOf(self::GREEN);
        });

        self::assertSame([], $this->admitWith($forge, 1));
        self::assertSame(['first', 'second'], $this->stillQueued());
    }

    public function testAHeadAtTheConfiguredCycleLimitIsHandedOverWithTheReviewCyclesCauseInsteadOfStartingAnotherCycle(): void
    {
        $this->queue('spent');
        $this->cyclesCompleted(['spent' => self::CYCLE_LIMIT]);
        $ledger = self::getContainer()->get(Ledger::class);
        $this->recordsTo = $ledger;
        $this->clock->sleep(5);

        $taken = $this->admit(['spent' => self::GREEN], 1);

        self::assertSame([[], '10:00:05', ['spent']], [$taken, $this->queued('spent')->handedOverAt?->format('H:i:s'), $this->stillQueued()]);
        self::assertSame(['project' => 'spent', 'change' => '7', 'head' => self::HEAD, 'cause' => 'review_cycles', 'cycles' => self::CYCLE_LIMIT], json_decode((string) $ledger->newestOfKind(LedgerEventKind::ReviewCyclesHandedOver)?->event->payload, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame([], $this->admit(['spent' => self::GREEN], 1), 'A head handed over is no longer due.');
    }

    public function testAHeadOneCycleBelowTheConfiguredLimitIsChosenForItsNextCycle(): void
    {
        $this->queue('fresh');
        $this->cyclesCompleted(['fresh' => self::CYCLE_LIMIT - 1]);

        $chosen = $this->admit(['fresh' => self::GREEN], 1);

        self::assertSame([['fresh'], null, 0], [$this->projectsOf($chosen), $this->queued('fresh')->handedOverAt, $this->ledger->count()]);
    }

    public function testAHeadBeyondTheConfiguredLimitIsHandedOverToo(): void
    {
        $this->queue('spent');
        $this->cyclesCompleted(['spent' => self::CYCLE_LIMIT + 1]);

        self::assertSame([[], [LedgerEventKind::ReviewCyclesHandedOver]], [$this->admit(['spent' => self::GREEN], 1), $this->ledger->kinds()]);
    }

    public function testAnEligibleBackupFillsTheSlotOfAHeadThatRanOutOfCycles(): void
    {
        $this->queue('spent');
        $this->clock->sleep(1);
        $this->queue('fresh');
        $this->cyclesCompleted(['spent' => self::CYCLE_LIMIT]);

        $chosen = $this->admit(['spent' => self::GREEN, 'fresh' => self::GREEN], 1);

        self::assertSame([['fresh'], '10:00:01', null], [$this->projectsOf($chosen), $this->queued('spent')->handedOverAt?->format('H:i:s'), $this->queued('fresh')->handedOverAt]);
    }

    public function testAnAgedPendingHeadAtTheLimitIsHandedOverAndNotPostponed(): void
    {
        $this->queue('slow');
        $this->admitNothing(['slow' => self::PENDING]);
        $this->clock->sleep(30 * 60);
        $this->cyclesCompleted(['slow' => self::CYCLE_LIMIT]);

        $taken = $this->admit(['slow' => self::PENDING], 1);

        self::assertSame([[], '10:30:00', '10:01:00'], [$taken, $this->queued('slow')->handedOverAt?->format('H:i:s'), $this->queued('slow')->lookAgainAt->format('H:i:s')]);
    }

    public function testAReplacementPushedBeforeTheHandOverStaysQueuedAndNothingIsRecordedForTheOldHead(): void
    {
        $this->queue('spent');
        $requests = self::createStub(ChangeRequests::class);
        $requests->method('completedCycles')->willReturnCallback(function (string $project): int {
            $this->heads()->queue(new PushedHead($project, new ChangeId('7'), new CommitId(self::REPLACEMENT)), $this->clock->now());

            return self::CYCLE_LIMIT;
        });
        $this->requests = $requests;

        $taken = $this->admit(['spent' => self::GREEN], 1);

        self::assertSame([[], self::REPLACEMENT, null, 0], [$taken, $this->queued('spent')->head, $this->queued('spent')->handedOverAt, $this->ledger->count()]);
    }

    public function testARefusedRecordLeavesTheHeadQueuedUnchosenAndHandsItOverOnTheNextTurn(): void
    {
        $this->queue('spent');
        $this->cyclesCompleted(['spent' => self::CYCLE_LIMIT]);
        $this->recordInMemory(0);

        $taken = $this->admit(['spent' => self::GREEN], 1);

        self::assertSame([[], null, ['spent']], [$taken, $this->queued('spent')->handedOverAt, $this->projectsOf($this->heads()->due($this->clock->now()))]);
        $this->recordInMemory(PHP_INT_MAX);
        $this->clock->sleep(60);
        self::assertSame([[], '10:01:00'], [$this->admit(['spent' => self::GREEN], 1), $this->queued('spent')->handedOverAt?->format('H:i:s')]);
    }

    public function testAVerdictPublishedWhileTheTurnCountsWaitsForTheChoiceAndTheNextTurnHandsTheHeadOver(): void
    {
        $this->queue('spent');
        $this->clock->sleep(1);
        $this->queue('fresh');
        $completed = self::CYCLE_LIMIT - 1;
        $refused = false;
        $publish = function () use (&$completed): void {
            $this->publications()->whileHeld('spent', '7', static function () use (&$completed): void {
                $completed = self::CYCLE_LIMIT;
            });
        };
        $requests = self::createStub(ChangeRequests::class);
        $requests->method('completedCycles')->willReturnCallback(static function (string $project) use (&$completed, &$refused, $publish): int {
            if ('spent' === $project) {
                return $completed;
            }

            try {
                $publish();
            } catch (PublicationBusy) {
                $refused = true;
            }

            return 0;
        });
        $this->requests = $requests;

        $chosen = $this->admit(['spent' => self::GREEN, 'fresh' => self::GREEN], 1);

        self::assertSame([['spent'], true, self::CYCLE_LIMIT - 1], [$this->projectsOf($chosen), $refused, $completed], 'The previous round publishes only after the choice it was counted for.');
        $publish();
        $this->clock->sleep(60);
        self::assertSame([['fresh'], '10:01:01'], [$this->projectsOf($this->admit(['spent' => self::GREEN, 'fresh' => self::GREEN], 1)), $this->queued('spent')->handedOverAt?->format('H:i:s')]);
    }

    public function testAHeadWhoseVerdictIsBeingPublishedStaysDueWhileABackupTakesItsSlot(): void
    {
        $this->queue('publishing');
        $this->clock->sleep(1);
        $this->queue('fresh');
        $chosen = [];

        $this->publications()->whileHeld('publishing', '7', function () use (&$chosen): void {
            $chosen = $this->admit(['publishing' => self::GREEN, 'fresh' => self::GREEN], 1);
        });

        self::assertSame([['fresh'], ['publishing', 'fresh'], null], [$this->projectsOf($chosen), $this->projectsOf($this->heads()->due($this->clock->now())), $this->queued('publishing')->handedOverAt]);
    }

    public function testAHeadAtTheLimitIsLeftAloneWhenNoSlotIsFree(): void
    {
        $this->queue('spent');
        $this->cyclesCompleted(['spent' => self::CYCLE_LIMIT]);

        self::assertSame([[], null, 0], [$this->admit(['spent' => self::GREEN], 0), $this->queued('spent')->handedOverAt, $this->ledger->count()]);
    }

    public function testAnOlderPendingLookNeverPostponesAHeadANewerLookFoundFinished(): void
    {
        $this->queue('first');
        $this->clock->sleep(1);
        $this->queue('second');
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(function (string $project): CiState {
            if ('second' === $project) {
                $first = $this->queued('first');
                $this->heads()->recordFinished($first, $this->clock->now(), (int) $this->heads()->startLook($first));
            }

            return $this->ciOf(self::PENDING);
        });

        self::assertSame([], $this->admitWith($forge, 1));
        self::assertSame(['first'], $this->projectsOf($this->heads()->due($this->clock->now())));
    }

    public function testADeferredRoundStartLeavesTheSameHeadDueAndARetryTakesItWithOneStoredRound(): void
    {
        $this->queue('finished');
        $entry = $this->queued('finished');
        [$admitted] = $this->admit(['finished' => self::GREEN], 1);

        try {
            $this->startRoundFor($admitted, static fn (): QueuedRound => throw new StartRefused(StartDecision::Paused));
            self::fail('Expected the start gate to defer the round.');
        } catch (StartRefused) {
        }

        self::assertSame([true, ['finished'], 0], [$entry->id->equals($this->queued('finished')->id), $this->projectsOf($this->heads()->due($this->clock->now())), $this->storedRounds()]);
        $this->clock->sleep(60);
        [$retried] = $this->admit(['finished' => self::GREEN], 1);
        $this->startRoundFor($retried, static fn (): QueuedRound => RecordingCommandBus::queued(1));
        self::assertSame([true, [], [self::HEAD]], [$entry->id->equals($retried->head->id), $this->stillQueued(), $this->storedRoundHeads()]);
    }

    public function testARoundStartThatFailsAfterTheTakeBeforeItCommitsPutsTheSameHeadBackForARetry(): void
    {
        $this->skipUnlessSqlite();
        $this->queue('slow');
        $this->admitNothing(['slow' => self::PENDING]);
        $this->clock->sleep(30 * 60);
        $entry = $this->queued('slow');
        [$admitted] = $this->admit(['slow' => self::PENDING], 1);
        $this->createSqliteTrigger("CREATE TEMP TRIGGER fail_round BEFORE INSERT ON watcher_started_round BEGIN SELECT RAISE(ABORT, 'forced round record failure'); END");

        try {
            $this->startRoundFor($admitted, static fn (): QueuedRound => RecordingCommandBus::queued(1));
            self::fail('Expected the round record to fail.');
        } catch (DriverException $failure) {
            self::assertStringContainsString('forced round record failure', $failure->getMessage());
        }

        $this->recoverFromTheFailedFlush();
        $kept = $this->queued('slow');
        self::assertSame([true, '10:00:59', '10:00:00', 0], [$entry->id->equals($kept->id), $kept->lookAgainAt->format('H:i:s'), $kept->pendingSince?->format('H:i:s'), $this->storedRounds()]);
        $this->clock->sleep(60);
        [$retried] = $this->admit(['slow' => self::PENDING], 1);
        $this->startRoundFor($retried, static fn (): QueuedRound => RecordingCommandBus::queued(2));
        self::assertSame([[], [self::HEAD]], [$this->stillQueued(), $this->storedRoundHeads()]);
    }

    public function testAnAdmissionWhoseCiANewerLookFoundRedTakesNothing(): void
    {
        $this->queue('finished');
        [$admitted] = $this->admit(['finished' => self::GREEN], 1);
        $entry = $this->queued('finished');
        $this->heads()->recordFailed($entry, (int) $this->heads()->startLook($entry));

        self::assertSame([false, ['finished']], [$this->takeInATransaction($admitted), $this->stillQueued()]);
    }

    public function testAnAdmissionForAnEntryAPushReplacedTakesNothing(): void
    {
        $this->queue('finished');
        [$admitted] = $this->admit(['finished' => self::GREEN], 1);
        $this->heads()->queue(new PushedHead('finished', new ChangeId('7'), new CommitId(str_repeat('2', 40))), $this->clock->now());

        self::assertSame([false, str_repeat('2', 40)], [$this->takeInATransaction($admitted), $this->queued('finished')->head]);
    }

    public function testAnAdmissionThatALaterTurnOvertookTakesNothingWhileTheLaterOneTakesTheHead(): void
    {
        $this->queue('finished');
        [$overtaken] = $this->admit(['finished' => self::GREEN], 1);
        $this->clock->sleep(60);
        [$later] = $this->admit(['finished' => self::GREEN], 1);

        self::assertSame([false, true, []], [$this->takeInATransaction($overtaken), $this->takeInATransaction($later), $this->stillQueued()]);
    }

    public function testARedHeadIsSentBackWithoutAReviewerAndStaysQueuedForAGreenRerun(): void
    {
        $this->push('red', self::RED_ONE);

        $chosen = $this->admitWith($this->runsByHead([self::RED_ONE => CiRunState::Failed]), 1);

        self::assertSame([[], ['red'], [[self::RED_ONE, 0, 1, 'no']], [LedgerEventKind::RedCiSentBack]], [$chosen, $this->stillQueued(), $this->sendBacks(), $this->ledger->kinds()]);
        self::assertSame(['red'], $this->projectsOf($this->admitWith($this->runsByHead([self::RED_ONE => CiRunState::Succeeded]), 1)), 'A rerun that passed is reviewed.');
    }

    public function testAHeadEveryTurnFindsRedIsSentBackOnce(): void
    {
        $this->push('red', self::RED_ONE);
        $red = $this->runsByHead([self::RED_ONE => CiRunState::Failed]);

        $this->admitWith($red, 1);
        $this->clock->sleep(60);
        $this->admitWith($red, 1);

        self::assertSame([[self::RED_ONE, 0, 1, 'no']], $this->sendBacks());
    }

    public function testTwoRedSendBacksInARowUseNoCycleAndTheThirdCounts(): void
    {
        $red = $this->runsByHead([self::RED_ONE => CiRunState::Failed, self::RED_TWO => CiRunState::Failed, self::RED_THREE => CiRunState::Failed, self::RED_FOUR => CiRunState::Failed]);

        foreach ([self::RED_ONE, self::RED_TWO, self::RED_THREE, self::RED_FOUR] as $head) {
            $this->push('red', $head);
            $this->admitWith($red, 1);
        }

        self::assertSame([[self::RED_ONE, 0, 1, 'no'], [self::RED_TWO, 0, 2, 'no'], [self::RED_THREE, 0, 3, 'yes'], [self::RED_FOUR, 1, 1, 'no']], $this->sendBacks());
    }

    public function testACompletedReviewCycleStartsANewRowOfRedSendBacks(): void
    {
        $red = $this->runsByHead([self::RED_ONE => CiRunState::Failed, self::RED_TWO => CiRunState::Failed, self::RED_THREE => CiRunState::Failed]);
        $this->push('red', self::RED_ONE);
        $this->admitWith($red, 1);
        $this->push('red', self::RED_TWO);
        $this->admitWith($red, 1);
        $this->cyclesCompleted(['red' => 1]);

        $this->push('red', self::RED_THREE);
        $this->admitWith($red, 1);

        self::assertSame([[self::RED_ONE, 0, 1, 'no'], [self::RED_TWO, 0, 2, 'no'], [self::RED_THREE, 1, 1, 'no']], $this->sendBacks());
    }

    public function testTheCountedThirdRedSendBackBringsTheChangeToTheCycleLimit(): void
    {
        $runs = $this->runsByHead([self::RED_ONE => CiRunState::Failed, self::RED_TWO => CiRunState::Failed, self::RED_THREE => CiRunState::Failed, self::GREEN_HEAD => CiRunState::Succeeded]);
        $this->cyclesCompleted(['red' => self::CYCLE_LIMIT - 1]);
        foreach ([self::RED_ONE, self::RED_TWO, self::RED_THREE] as $head) {
            $this->push('red', $head);
            $this->admitWith($runs, 1);
        }

        $this->push('red', self::GREEN_HEAD);

        self::assertSame([[], [LedgerEventKind::RedCiSentBack, LedgerEventKind::RedCiSentBack, LedgerEventKind::RedCiSentBack, LedgerEventKind::ReviewCyclesHandedOver]], [$this->admitWith($runs, 1), $this->ledger->kinds()]);
    }

    public function testTwoFreeRedSendBacksLeaveTheNextGreenHeadItsLastCycle(): void
    {
        $runs = $this->runsByHead([self::RED_ONE => CiRunState::Failed, self::RED_TWO => CiRunState::Failed, self::GREEN_HEAD => CiRunState::Succeeded]);
        $this->cyclesCompleted(['red' => self::CYCLE_LIMIT - 1]);
        foreach ([self::RED_ONE, self::RED_TWO] as $head) {
            $this->push('red', $head);
            $this->admitWith($runs, 1);
        }

        $this->push('red', self::GREEN_HEAD);

        self::assertSame(['red'], $this->projectsOf($this->admitWith($runs, 1)));
    }

    public function testARedHeadWhosePublicationIsBusyIsSentBackOnTheNextTurn(): void
    {
        $this->push('red', self::RED_ONE);
        $red = $this->runsByHead([self::RED_ONE => CiRunState::Failed]);
        $hold = $this->publications()->tryToHold('red', '7');

        $this->admitWith($red, 1);
        $hold?->release();
        self::assertSame([], $this->sendBacks());
        $this->clock->sleep(60);
        $this->admitWith($red, 1);

        self::assertSame([[self::RED_ONE, 0, 1, 'no']], $this->sendBacks());
    }

    public function testASendBackTheLedgerRefusedIsRecordedOnTheNextTurn(): void
    {
        $this->push('red', self::RED_ONE);
        $red = $this->runsByHead([self::RED_ONE => CiRunState::Failed]);
        $this->recordInMemory(0);

        $this->admitWith($red, 1);
        self::assertSame(0, $this->ledger->count());
        $this->recordInMemory(PHP_INT_MAX);
        $this->clock->sleep(60);
        $this->admitWith($red, 1);

        self::assertSame([[self::RED_ONE, 0, 1, 'no']], $this->sendBacks());
    }

    public function testARedHeadAfterTheSendBackThatUsedTheLastCycleIsHandedOverInsteadOfSentBack(): void
    {
        $red = $this->runsByHead([self::RED_ONE => CiRunState::Failed, self::RED_TWO => CiRunState::Failed, self::RED_THREE => CiRunState::Failed, self::RED_FOUR => CiRunState::Failed]);
        $this->cyclesCompleted(['red' => self::CYCLE_LIMIT - 1]);
        foreach ([self::RED_ONE, self::RED_TWO, self::RED_THREE, self::RED_FOUR] as $head) {
            $this->push('red', $head);
            $this->admitWith($red, 1);
        }

        self::assertSame([[self::RED_ONE, 1, 1, 'no'], [self::RED_TWO, 1, 2, 'no'], [self::RED_THREE, 1, 3, 'yes']], $this->sendBacks());
        self::assertSame([LedgerEventKind::RedCiSentBack, LedgerEventKind::RedCiSentBack, LedgerEventKind::RedCiSentBack, LedgerEventKind::ReviewCyclesHandedOver], $this->ledger->kinds());
        self::assertSame([self::RED_FOUR], array_map(static fn (ReviewLaneHead $head): string => $head->head, $this->heads()->handedOver()));
    }

    public function testARedLookOlderThanAGreenLookSendsNothingBack(): void
    {
        $this->push('red', self::RED_ONE);
        $read = $this->queued('red');
        $older = (int) $this->heads()->startLook($read);
        $newer = (int) $this->heads()->startLook($read);
        $this->heads()->recordFinished($read, $this->clock->now(), $newer);
        $this->heads()->recordFailed($read, $older);

        $this->sendBack()($read);

        self::assertSame([], $this->sendBacks());
    }

    public function testARedLookOlderThanALookThatFoundARerunPendingSendsNothingBack(): void
    {
        $this->push('red', self::RED_ONE);
        $read = $this->queued('red');
        $older = (int) $this->heads()->startLook($read);
        $this->heads()->recordFailed($read, $older);
        $newer = (int) $this->heads()->startLook($read);
        $this->heads()->recordPending($read, $this->clock->now(), $newer);

        $this->sendBack()($read);

        self::assertSame([], $this->sendBacks());
    }

    public function testAHandedOverRedHeadIsNotSentBack(): void
    {
        $this->push('red', self::RED_ONE);
        $entry = $this->queued('red');
        self::assertTrue($this->heads()->handOver($entry, $entry->looks, $this->clock->now()));

        $this->sendBack()($entry);

        self::assertSame([], $this->sendBacks());
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-12-06 10:00:00 UTC');
        $this->recordInMemory(PHP_INT_MAX);
        $this->cyclesCompleted([]);
    }

    private function recordInMemory(int $accepted): void
    {
        $this->ledger = new InMemoryLedger($accepted);
        $this->recordsTo = $this->ledger;
    }

    /**
     * @param array<string, int> $cycles
     */
    private function cyclesCompleted(array $cycles): void
    {
        $requests = self::createStub(ChangeRequests::class);
        $requests->method('completedCycles')->willReturnCallback(static fn (string $project): int => $cycles[$project] ?? 0);
        $this->requests = $requests;
    }

    private function ciOf(string $fixture): CiState
    {
        $head = new CommitId(self::HEAD);

        return new CiState($head, new GitHubCiRuns(new GitHubMoments(), new MockClock('2026-11-25 10:00:00 UTC'))->ofHead(new RepositoryAddress('acme', 'widgets'), $head, ['workflow_runs' => $this->fixture($fixture), 'check_suites' => $this->fixture('suites_none.json')]));
    }

    /**
     * @return list<AdmittedHead>
     */
    private function admitWith(HeadChecks $forge, int $freeSlots): array
    {
        return new AdmitToReviewLane($this->lookingThrough($forge), $this->heads(), new ReviewAdmission(), $this->cycles(), self::getContainer()->get(LockFactory::class), $this->clock, $this->sendBack())($freeSlots);
    }

    private function sendBack(): SendBackRedHead
    {
        return new SendBackRedHead(new RedCiSendBacks($this->recordsTo), $this->usedCycles(), $this->cycles(), $this->publications(), $this->heads(), $this->clock, new NullLogger());
    }

    private function usedCycles(): UsedReviewCycles
    {
        return new UsedReviewCycles($this->requests, new RedCiSendBacks($this->recordsTo));
    }

    private function push(string $project, string $head): void
    {
        $this->heads()->queue(new PushedHead($project, new ChangeId('7'), new CommitId($head)), $this->clock->now());
    }

    // Built from runs directly, because the recorded GitHub answers name one head only, and a change sent back pushes new ones.
    /**
     * @param array<string, CiRunState> $states
     */
    private function runsByHead(array $states): HeadChecks
    {
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(static fn (string $project, CommitId $head): CiState => new CiState($head, [new CiRun(new CiRunOrigin('ci', 'push', null), $states[$head->hash], new DateTimeImmutable('2026-12-06T09:00:00Z'))]));

        return $forge;
    }

    /**
     * @return list<array{string, int, int, string}>
     */
    private function sendBacks(): array
    {
        return array_map(
            static fn (array $payload): array => [is_string($payload['head']) ? $payload['head'] : '', is_int($payload['cycles']) ? $payload['cycles'] : -1, is_int($payload['in_a_row']) ? $payload['in_a_row'] : -1, is_string($payload['counts_as_cycle']) ? $payload['counts_as_cycle'] : ''],
            array_values(array_filter($this->ledger->payloads(), static fn (array $payload): bool => array_key_exists('in_a_row', $payload))),
        );
    }

    private function lookingThrough(HeadChecks $forge): LookAtQueuedHead
    {
        return new LookAtQueuedHead($forge, $this->heads(), $this->clock, new NullLogger(), new HandleMissedCiStart(self::createStub(CiStartNudges::class), $this->heads(), self::createStub(Ledger::class), new NullLogger()));
    }

    private function cycles(): ReviewCycles
    {
        return new ReviewCycles($this->usedCycles(), $this->publications(), $this->heads(), $this->recordsTo, new NullLogger(), self::CYCLE_LIMIT);
    }

    private function publications(): ChangePublications
    {
        return new ChangePublications(self::getContainer()->get(LockFactory::class));
    }

    private function queue(string $project): void
    {
        $this->heads()->queue(new PushedHead($project, new ChangeId('7'), new CommitId(self::HEAD)), $this->clock->now());
    }

    /**
     * @param array<string, string> $answers
     *
     * @return list<AdmittedHead>
     */
    private function admit(array $answers, int $freeSlots): array
    {
        return $this->admitWith($this->recorded($answers), $freeSlots);
    }

    /**
     * @param array<string, string> $answers
     */
    private function admitNothing(array $answers): void
    {
        self::assertSame([], $this->admit($answers, 1));
    }

    // Replays what GitHub answered through the real mapping, so the fold sees the runs a live read would give.
    /**
     * @param array<string, string> $answers
     */
    private function recorded(array $answers): HeadChecks
    {
        $head = new CommitId(self::HEAD);
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(fn (string $project): CiState => new CiState(
            $head,
            new GitHubCiRuns(new GitHubMoments(), new MockClock('2026-11-25 10:00:00 UTC'))->ofHead(new RepositoryAddress('acme', 'widgets'), $head, ['workflow_runs' => $this->fixture($answers[$project]), 'check_suites' => $this->fixture('suites_none.json')]),
        ));

        return $forge;
    }

    /**
     * @return array<mixed>
     */
    private function fixture(string $name): array
    {
        $content = file_get_contents(dirname(__DIR__, 4).'/Plugin/GitHubForge/Fixtures/'.$name);
        self::assertIsString($content);
        $answer = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        return $answer;
    }

    /**
     * @param list<AdmittedHead|ReviewLaneHead> $heads
     *
     * @return list<string>
     */
    private function projectsOf(array $heads): array
    {
        return array_map(static fn (AdmittedHead|ReviewLaneHead $head): string => $head instanceof AdmittedHead ? $head->head->project : $head->project, $heads);
    }

    /**
     * @return list<string>
     */
    private function stillQueued(): array
    {
        return array_map(static fn (mixed $project): string => is_string($project) ? $project : '', $this->manager()->getConnection()->fetchFirstColumn('SELECT project FROM review_lane_head ORDER BY project'));
    }

    private function queued(string $project): ReviewLaneHead
    {
        $queued = $this->heads()->queued($project, new ChangeId('7'));
        self::assertInstanceOf(ReviewLaneHead::class, $queued);

        return $queued;
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->manager());
    }

    // Skipped before the test writes anything, so a skip on another engine leaves no queued head behind for the next test.
    private function skipUnlessSqlite(): void
    {
        if (!$this->manager()->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('The trigger that forces the failure is written in SQLite.');
        }
    }

    private function createSqliteTrigger(string $statement): void
    {
        $this->manager()->getConnection()->executeStatement($statement);
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    // The watcher's own round start, so the head is taken in the transaction that records the round and a failed start rolls the take back.
    /**
     * @param Closure(): QueuedRound $start
     */
    private function startRoundFor(AdmittedHead $admitted, Closure $start): void
    {
        $manager = $this->manager();
        $rounds = new StartedRounds($manager, new PendingHeads($manager, $this->clock), new DiscardedRounds(new RecordingCommandBus(), new NullLogger()));
        $change = new OpenChange(new ChangeId($admitted->head->change), $admitted->head->commitId(), new DateTimeImmutable('2026-12-06T09:00:00Z'));

        $rounds->takingAfterStart(function () use ($admitted): void {
            if (!$this->heads()->takeAdmitted($admitted)) {
                throw new LogicException('The admitted head was not taken.');
            }
        })->startOnce($admitted->head->project, $change, $start);
    }

    private function storedRounds(): int
    {
        return count($this->storedRoundHeads());
    }

    /**
     * @return list<string>
     */
    private function storedRoundHeads(): array
    {
        $this->manager()->clear();

        return array_map(static fn (StartedRound $round): string => $round->head(), $this->manager()->getRepository(StartedRound::class)->findAll());
    }

    // Reset, because a failed flush closes the entity manager and a worker resets it before its next message.
    private function recoverFromTheFailedFlush(): void
    {
        $this->manager()->getConnection()->executeStatement('DROP TRIGGER fail_round');
        self::getContainer()->get('doctrine')->resetManager();
    }

    private function takeInATransaction(AdmittedHead $admitted): bool
    {
        return $this->manager()->getConnection()->transactional(fn (): bool => $this->heads()->takeAdmitted($admitted));
    }
}
