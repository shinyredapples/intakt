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
use Intakt\Core\Lanes\Contract\AdmittedBy;
use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Core\Lanes\Contract\ReviewLaneAdmission;
use Intakt\Core\Lanes\Domain\AdmittedHead;
use Intakt\Core\Lanes\Domain\AdmittedHeadMustComeFromTheLane;
use Intakt\Core\Lanes\Domain\AdmittedHeadTakenOutsideRoundTransaction;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewCycleLimit;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\AdmitToReviewLane;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\ReviewCycles;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\HandleMissedCiStart;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\SendBackRedCi;
use Intakt\Core\Lanes\UseCase\ReturnHandedOverHead\HandedOverHeadsCommand;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\PublishReviewCyclesHandOver;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\LoopReviewComment;
use Intakt\Core\Review\UseCase\PublishVerdict\PublicationBusy;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishReviewCyclesHandOverHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\RecoverReviewCyclesHandOver;
use Intakt\Core\Review\UseCase\PublishVerdict\ReviewCycleAnswer;
use Intakt\Core\Review\UseCase\PublishVerdict\ReviewCycleClaim;
use Intakt\Core\Review\UseCase\PublishVerdict\ReviewCycleHandOvers;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\DiscardedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoBlockerDetection;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoMainConflicts;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoMainToHold;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoTransientRetries;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\ScriptedBlockerDetection;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\UncountedFailedJobs;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\RecordingCommandBus;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

#[Group('persistence')]
#[CoversClass(AdmitToReviewLane::class)]
#[CoversClass(ReviewCycles::class)]
#[UsesClass(ReviewCycleLimit::class)]
#[UsesClass(LookAtQueuedHead::class)]
#[UsesClass(SendBackRedCi::class)]
#[UsesClass(ReviewAdmission::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(ReviewLaneChoice::class)]
#[UsesClass(LookedHead::class)]
#[UsesClass(HeadLook::class)]
#[UsesClass(HeadWait::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(CiState::class)]
#[UsesClass(GitHubCiRuns::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(HandleMissedCiStart::class)]
#[UsesClass(AdmittedHead::class)]
#[UsesClass(AdmittedHeadMustComeFromTheLane::class)]
#[UsesClass(AdmittedHeadTakenOutsideRoundTransaction::class)]
#[UsesClass(StartedRounds::class)]
#[UsesClass(StartedRound::class)]
#[UsesClass(PendingHeads::class)]
#[UsesClass(DiscardedRounds::class)]
#[UsesClass(QueuedRound::class)]
#[UsesClass(StartRefused::class)]
#[UsesClass(ChangePublications::class)]
#[UsesClass(PublicationBusy::class)]
#[UsesClass(PublishReviewCyclesHandOver::class)]
#[UsesClass(RecoverReviewCyclesHandOver::class)]
#[UsesClass(ReviewCycleAnswer::class)]
#[UsesClass(PublishReviewCyclesHandOverHandler::class)]
#[UsesClass(ReviewCycleHandOvers::class)]
#[UsesClass(ReviewCycleClaim::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(LoopReviewComment::class)]
#[UsesClass(PublishedReviews::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(ConfiguredProjectModes::class)]
#[UsesClass(HandedOverHeadsCommand::class)]
#[UsesClass(PayloadFields::class)]
final class AdmitToReviewLaneTest extends KernelTestCase
{
    // The recorded GitHub answers' head, because the mapping keeps only the runs of the head it was asked about; the projects tell the heads apart.
    public const string HEAD = '1111111111111111111111111111111111111111';
    private const string PENDING = 'runs_in_progress.json';
    private const string GREEN = 'runs_green.json';
    private const string REPLACEMENT = '2222222222222222222222222222222222222222';
    // Not the shipped default, so a test passes only when the configured number is the one applied.
    private const int CYCLE_LIMIT = 2;
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string API = 'https://api.github.com/repos/acme/widgets';
    private QueuedCycleHandOvers $handOvers;

    private MockClock $clock;
    private ChangeRequests $requests;
    private InMemoryLedger $ledger;
    // Kept apart from the in-memory ledger, because one test records into the install's own.
    private Ledger $recordsTo;
    /** @var list<string> */
    private array $asked = [];
    private ?ReviewLaneAdmission $issuer = null;
    private int $completedCycles = 0;
    // The setting the lane runs with, changed by a test that shows a published hand-over keeps the limit it was handed over at.
    private int $cycleLimit = self::CYCLE_LIMIT;
    // None by default, because most tests judge admission without a blocker; when set, the scripted detection confirms that project's head as the advisory case's fix.
    private ?string $blocker = null;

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
        self::assertSame(['project' => 'spent', 'change' => '7', 'head' => self::HEAD, 'cause' => 'review_cycles', 'cycles' => self::CYCLE_LIMIT, 'limit' => self::CYCLE_LIMIT], json_decode((string) $ledger->newestOfKind(LedgerEventKind::ReviewCyclesHandedOver)?->event->payload, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame([], $this->admit(['spent' => self::GREEN], 1), 'A head handed over is no longer due.');
    }

    public function testANewGreenHeadOfAChangeOutOfCyclesIsHandedOverWithOneErrorStatusAndOneCommentOnItsHead(): void
    {
        $this->queueChange('spent', self::PULL, self::HEAD);
        $this->cyclesCompleted(['spent' => self::CYCLE_LIMIT]);
        $github = new ScriptedGitHub();

        $taken = $this->admit(['spent' => self::GREEN], 1);
        $this->deliverHandOversTo($github);

        $marker = sprintf(GitHubForge::VERDICT_MARKER, 'review-cycles-'.hash('sha256', json_encode(['spent', self::PULL, self::HEAD], JSON_THROW_ON_ERROR)));
        self::assertSame([[], [LedgerEventKind::ReviewCyclesHandedOver]], [$taken, $this->ledger->kinds()]);
        self::assertSame([
            ['POST '.self::API.'/issues/7/comments', ['body' => '**Review by Intakt** (head 111111111111) Review cycles used up (2 of 2); handed over to the Maintainer'."\n\n".$marker]],
            ['POST '.self::API.'/statuses/'.self::HEAD, ['state' => 'error', 'context' => 'intakt/review', 'description' => 'Review cycles used up (2 of 2); handed over to the Maintainer']],
        ], $github->writes);
    }

    public function testTwoDeliveriesOfTheSameHandOverLeaveOneCommentAndOneStatus(): void
    {
        $this->queueChange('spent', self::PULL, self::HEAD);
        $this->cyclesCompleted(['spent' => self::CYCLE_LIMIT]);
        $github = new ScriptedGitHub();
        $this->admit(['spent' => self::GREEN], 1);

        $this->deliverHandOversTo($github);
        $first = $this->publicationsOn($github);
        $this->deliverHandOversTo($github);

        self::assertSame([['comments' => 1, 'statuses' => 1], ['comments' => 1, 'statuses' => 1]], [$first, $this->publicationsOn($github)]);
    }

    public function testSixCyclesCompletedUnderALimitOfFourPublishFourOfFourOnceTheSettingChangedToSeven(): void
    {
        $this->queueChange('spent', self::PULL, self::HEAD);
        $this->cyclesCompleted(['spent' => 6]);
        $ledger = self::getContainer()->get(Ledger::class);
        $this->recordsTo = $ledger;
        $this->cycleLimit = 4;
        $this->admit(['spent' => self::GREEN], 1);
        $this->cycleLimit = 7;
        $github = new ScriptedGitHub();

        $this->admit(['spent' => self::GREEN], 1);
        $this->deliverHandOversTo($github);
        $first = $this->publicationsOn($github);
        $this->deliverHandOversTo($github);

        $line = 'Review cycles used up (4 of 4); handed over to the Maintainer';
        self::assertSame([1, ['cycles' => 6, 'limit' => 4]], [count([...$ledger->readOfKind(LedgerEventKind::ReviewCyclesHandedOver)]), array_slice((array) json_decode((string) $ledger->newestOfKind(LedgerEventKind::ReviewCyclesHandedOver)?->event->payload, true, flags: JSON_THROW_ON_ERROR), 4)]);
        self::assertSame([['comments' => 1, 'statuses' => 1], ['comments' => 1, 'statuses' => 1]], [$first, $this->publicationsOn($github)]);
        $marker = sprintf(GitHubForge::VERDICT_MARKER, 'review-cycles-'.hash('sha256', json_encode(['spent', self::PULL, self::HEAD], JSON_THROW_ON_ERROR)));
        self::assertSame([
            ['POST '.self::API.'/issues/7/comments', ['body' => '**Review by Intakt** (head 111111111111) '.$line."\n\n".$marker]],
            ['POST '.self::API.'/statuses/'.self::HEAD, ['state' => 'error', 'context' => 'intakt/review', 'description' => $line]],
        ], $github->writes);
    }

    public function testAHandOverCutOffAfterItsCommentGetsOnlyTheMissingStatusOnTheNextDelivery(): void
    {
        $this->queueChange('spent', self::PULL, self::HEAD);
        $this->cyclesCompleted(['spent' => self::CYCLE_LIMIT]);
        $github = new ScriptedGitHub();
        $this->admit(['spent' => self::GREEN], 1);
        $github->refuseOnce('/statuses/'.self::HEAD, 502);

        try {
            $this->deliverHandOversTo($github);
            self::fail('A refused status must fail the delivery for Messenger to retry.');
        } catch (ForgeWriteFailed) {
        }
        $first = [...$this->publicationsOn($github), 'status attempts' => count(array_filter(array_column($github->writes, 0), static fn (string $write): bool => str_contains($write, '/statuses/')))];
        $this->deliverHandOversTo($github);

        self::assertSame([['comments' => 1, 'statuses' => 0, 'status attempts' => 1], ['comments' => 1, 'statuses' => 1]], [$first, $this->publicationsOn($github)]);
    }

    // Kept as the sequence an outside test ran, because before issue #5293 the comment stayed at 4 while the status and the record said 5.
    public function testAHandOverPublishedAtFourPutBackUnderSevenAndAdmittedAgainUnderFiveLeavesTheCommentTheStatusAndTheRecordAtFive(): void
    {
        $this->queueChange('spent', self::PULL, self::HEAD);
        $this->cyclesCompleted(['spent' => 4]);
        $this->cycleLimit = 4;
        $github = new ScriptedGitHub();
        $this->admit(['spent' => self::GREEN], 1);
        $this->deliverHandOversTo($github);
        $putBack = new HandedOverHeadsCommand($this->heads(), $this->requests, $this->clock, 7)(new SymfonyStyle(new ArrayInput([]), new BufferedOutput()), 'spent', self::PULL);
        $this->cyclesCompleted(['spent' => 5]);
        $this->cycleLimit = 5;
        $this->clock->sleep(60);

        $this->admit(['spent' => self::GREEN], 1);
        $this->deliverHandOversTo($github);
        $first = $this->publicationsOn($github);
        $this->deliverHandOversTo($github);
        $caughtUp = $this->catchUpPassOver($github);

        $line = 'Review cycles used up (5 of 5); handed over to the Maintainer';
        $marker = sprintf(GitHubForge::VERDICT_MARKER, 'review-cycles-'.hash('sha256', json_encode(['spent', self::PULL, self::HEAD], JSON_THROW_ON_ERROR)));
        self::assertSame([Command::SUCCESS, ['comments' => 2, 'statuses' => 2], ['comments' => 2, 'statuses' => 2], []], [$putBack, $first, $this->publicationsOn($github), $caughtUp]);
        self::assertSame([
            ['POST '.self::API.'/issues/7/comments', ['body' => '**Review by Intakt** (head 111111111111) '.$line."\n\n".$marker]],
            ['POST '.self::API.'/statuses/'.self::HEAD, ['state' => 'error', 'context' => 'intakt/review', 'description' => $line]],
        ], array_slice($github->writes, 2));
        self::assertSame([4, 5], array_map(static fn (RecordedEvent $claim): ?int => PayloadFields::of($claim)->number('limit'), [...$this->ledger->readOfKindAbout(LedgerEventKind::ReviewCyclesHandedOver, 'spent')]));
    }

    // Its queued publication is never delivered, as for a head handed over before hand-overs were published, so only the watcher's pass can publish it.
    public function testAHandOverWithNothingPublishedGetsOneCommentAndOneStatusFromTheNextPassAndNothingFromTheOneAfter(): void
    {
        $this->queueChange('spent', self::PULL, self::HEAD);
        $this->cyclesCompleted(['spent' => self::CYCLE_LIMIT]);
        $this->recordsTo = self::getContainer()->get(Ledger::class);
        $github = new ScriptedGitHub();
        $github->pullHead = self::HEAD;
        $this->admit(['spent' => self::GREEN], 1);
        $before = $this->publicationsOn($github);

        $firstPass = $this->catchUpPassOver($github);
        $this->deliverHandOversTo($github, $firstPass);
        $afterFirst = $this->publicationsOn($github);
        $secondPass = $this->catchUpPassOver($github);
        $this->deliverHandOversTo($github, $secondPass);

        self::assertSame(
            [['comments' => 0, 'statuses' => 0], 1, ['comments' => 1, 'statuses' => 1], 0, ['comments' => 1, 'statuses' => 1], 2],
            [$before, count($firstPass), $afterFirst, count($secondPass), $this->publicationsOn($github), count($github->writes)],
        );
    }

    public function testAHeadAtTheLimitQueuesOneHandOverPublicationWithTheConfiguredLimitThoughMoreCyclesWereCompleted(): void
    {
        $this->queue('spent');
        $this->cyclesCompleted(['spent' => self::CYCLE_LIMIT + 1]);

        $this->admit(['spent' => self::GREEN], 1);

        self::assertEquals([new PublishReviewCyclesHandOver('spent', '7', self::HEAD, self::CYCLE_LIMIT)], $this->handOvers->queued);
    }

    public function testAHeadWithCyclesLeftQueuesNoHandOverPublication(): void
    {
        $this->queue('fresh');
        $this->cyclesCompleted(['fresh' => self::CYCLE_LIMIT - 1]);

        $this->admit(['fresh' => self::GREEN], 1);

        self::assertSame([], $this->handOvers->queued);
    }

    public function testAHandOverWhoseRecordTheLedgerRefusedQueuesNoPublication(): void
    {
        $this->queue('spent');
        $this->cyclesCompleted(['spent' => self::CYCLE_LIMIT]);
        $this->recordInMemory(0);

        $this->admit(['spent' => self::GREEN], 1);

        self::assertSame([null, []], [$this->queued('spent')->handedOverAt, $this->handOvers->queued]);
    }

    public function testAReplacementPushedBeforeTheHandOverQueuesNoPublicationForTheOldHead(): void
    {
        $this->queue('spent');
        $requests = self::createStub(ChangeRequests::class);
        $requests->method('completedCycles')->willReturnCallback(function (string $project): int {
            $this->heads()->queue(new PushedHead($project, new ChangeId('7'), new CommitId(self::REPLACEMENT)), $this->clock->now());

            return self::CYCLE_LIMIT;
        });
        $this->requests = $requests;

        $this->admit(['spent' => self::GREEN], 1);

        self::assertSame([], $this->handOvers->queued);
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

    public function testAnAdvisoryBlockerTakesTheOnlyFreeSlotAheadOfAnUrgentHeadWhoseCiFinishedFirst(): void
    {
        $this->queue('urgent');
        self::assertSame([], $this->admit(['urgent' => self::GREEN], 0), 'With no free slot the urgent head is only looked at, so its CI finished first.');
        $this->clock->sleep(60);
        $this->queue('blocker');
        $this->blocker = 'blocker';

        $firstTurn = $this->admit(['urgent' => self::GREEN, 'blocker' => self::GREEN], 1);
        $this->clock->sleep(60);
        $nextTurn = $this->admit(['urgent' => self::GREEN, 'blocker' => self::GREEN], 1);

        self::assertSame([['blocker'], ['blocker'], true, false], [$this->projectsOf($firstTurn), $this->projectsOf($nextTurn), $this->queued('blocker')->blocker, $this->queued('urgent')->blocker]);
    }

    public function testABlockerAtItsReviewCycleLimitIsHandedOverAndTheUrgentHeadTakesItsSlot(): void
    {
        $this->queue('urgent');
        $this->clock->sleep(60);
        $this->queue('blocker');
        $this->blocker = 'blocker';
        $this->cyclesCompleted(['blocker' => self::CYCLE_LIMIT]);

        $chosen = $this->admit(['urgent' => self::GREEN, 'blocker' => self::GREEN], 1);

        self::assertSame([['urgent'], '10:01:00', [LedgerEventKind::ReviewCyclesHandedOver]], [$this->projectsOf($chosen), $this->queued('blocker')->handedOverAt?->format('H:i:s'), $this->ledger->kinds()]);
    }

    public function testAPushThatReplacesAMarkedBlockerStartsUnmarked(): void
    {
        $this->queue('blocker');
        $this->blocker = 'blocker';
        self::assertSame([], $this->admit(['blocker' => self::GREEN], 0));

        $this->queueChange('blocker', '7', self::REPLACEMENT);

        self::assertFalse($this->queued('blocker')->blocker);
    }

    public function testABlockerIsNotAdmittedPastAFullReviewCap(): void
    {
        $this->queue('blocker');
        $this->blocker = 'blocker';

        self::assertSame([[], true], [$this->admit(['blocker' => self::GREEN], 0), $this->queued('blocker')->blocker]);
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

    public function testAProjectAdmissionReadsOnlyThatProjectsCiAndLeavesAnotherProjectsDueHeadUntouched(): void
    {
        $this->queueChange('widgets', '7', self::HEAD);
        $this->queueChange('gadgets', '7', self::REPLACEMENT);

        $admitted = $this->admitIn('widgets', [self::HEAD => self::GREEN, self::REPLACEMENT => self::GREEN]);

        self::assertSame([[['widgets', '7', self::HEAD]], ['widgets'], '10:00:00', 0], [$this->identitiesOf($admitted), $this->asked, $this->queued('gadgets')->lookAgainAt->format('H:i:s'), $this->queued('gadgets')->looks]);
    }

    public function testAnAdmissionOfSomeChangesLeavesTheDueHeadOfAnotherChangeUnreadAndUnchosen(): void
    {
        $this->queueChange('widgets', '7', self::HEAD);
        $this->queueChange('widgets', '8', self::REPLACEMENT);
        $this->issuer = $this->lane($this->recordedPerCommit([self::HEAD => self::GREEN, self::REPLACEMENT => self::GREEN]));

        $admitted = $this->issuer->admit('widgets', [new ChangeId('7')], 2);

        $other = $this->heads()->queued('widgets', new ChangeId('8'));
        self::assertSame([[['widgets', '7', self::HEAD]], '10:00:00', 0], [$this->identitiesOf($admitted), $other?->lookAgainAt->format('H:i:s'), $other?->looks]);
    }

    public function testAProjectAdmissionWithNoFreeReviewSlotAdmitsNoFinishedHeadAndLeavesItDue(): void
    {
        $this->queueChange('widgets', '7', self::HEAD);

        $admitted = $this->admitIn('widgets', [self::HEAD => self::GREEN], 0);

        self::assertSame([[], '10:00:00'], [$admitted, $this->queued('widgets')->lookAgainAt->format('H:i:s')]);
    }

    public function testAProjectAdmissionWithOneFreeReviewSlotAdmitsOneOfTwoFinishedHeads(): void
    {
        $this->queueChange('widgets', '7', self::HEAD);
        $this->queueChange('widgets', '8', self::REPLACEMENT);

        $admitted = $this->admitIn('widgets', [self::HEAD => self::GREEN, self::REPLACEMENT => self::GREEN], 1);

        self::assertCount(1, $admitted);
    }

    public function testAProjectWithoutADueHeadAdmitsNothingAndReadsNoCi(): void
    {
        $this->queueChange('gadgets', '7', self::HEAD);

        self::assertSame([[], []], [$this->admitIn('widgets', [self::HEAD => self::GREEN]), $this->asked]);
    }

    public function testAProjectAdmitsItsFinishedHeadBeforeItsAgedPendingHeadInTheSameCall(): void
    {
        $this->queueChange('widgets', '7', self::HEAD);
        self::assertSame([], $this->admitIn('widgets', [self::HEAD => self::PENDING]));
        $this->clock->sleep(30 * 60);
        $this->queueChange('widgets', '8', self::REPLACEMENT);

        $admitted = $this->admitIn('widgets', [self::HEAD => self::PENDING, self::REPLACEMENT => self::GREEN]);

        self::assertSame([['widgets', '8', self::REPLACEMENT], ['widgets', '7', self::HEAD]], $this->identitiesOf($admitted));
    }

    public function testAnAdmittedHeadStaysQueuedUntilItsGuardedTakeCommits(): void
    {
        $this->queueChange('widgets', '7', self::HEAD);
        [$admitted] = $this->admitIn('widgets', [self::HEAD => self::GREEN]);
        $queuedAfterAdmission = $this->stillQueued();

        self::assertSame([['widgets'], true, []], [$queuedAfterAdmission, $this->takeThroughTheContract($admitted), $this->stillQueued()]);
    }

    public function testAPushThatReplacesAnAdmittedEntryInvalidatesItsTakeAndTheReplacementStaysQueued(): void
    {
        $this->queueChange('widgets', '7', self::HEAD);
        [$admitted] = $this->admitIn('widgets', [self::HEAD => self::GREEN]);
        $this->queueChange('widgets', '7', self::REPLACEMENT);

        self::assertSame([false, self::REPLACEMENT, ['widgets']], [$this->takeThroughTheContract($admitted), $this->queued('widgets')->head, $this->stillQueued()]);
    }

    public function testACycleUsedAfterTheAdmissionHandsTheHeadOverAtTheStartInsteadOfStartingIt(): void
    {
        $admitted = $this->admittedOneCycleBelowTheLimit();
        $this->publications()->whileHeld('widgets', '7', function (): void {
            $this->completedCycles = self::CYCLE_LIMIT;
        });
        $this->clock->sleep(5);

        $started = $this->startThroughTheContract($admitted);

        self::assertSame([false, '10:00:05', ['widgets']], [$started, $this->queued('widgets')->handedOverAt?->format('H:i:s'), $this->stillQueued()]);
        self::assertSame([LedgerEventKind::ReviewCyclesHandedOver], $this->ledger->kinds());
        self::assertSame(['project' => 'widgets', 'change' => '7', 'head' => self::HEAD, 'cause' => 'review_cycles', 'cycles' => self::CYCLE_LIMIT, 'limit' => self::CYCLE_LIMIT], $this->ledger->payloads()[0]);
    }

    public function testACycleUsedAfterTheAdmissionQueuesOneHandOverPublicationAtTheStart(): void
    {
        $admitted = $this->admittedOneCycleBelowTheLimit();
        $this->completedCycles = self::CYCLE_LIMIT;

        $this->startThroughTheContract($admitted);

        self::assertEquals([new PublishReviewCyclesHandOver('widgets', '7', self::HEAD, self::CYCLE_LIMIT)], $this->handOvers->queued);
    }

    public function testAHandOverAtTheStartWhoseRecordTheLedgerRefusedQueuesNoPublication(): void
    {
        $this->recordInMemory(0);
        $admitted = $this->admittedOneCycleBelowTheLimit();
        $this->completedCycles = self::CYCLE_LIMIT;

        $this->startThroughTheContract($admitted);

        self::assertSame([], $this->handOvers->queued);
    }

    public function testAnAdmittedHeadStillBelowTheLimitStartsWhileItsPublicationsAreHeld(): void
    {
        $admitted = $this->admittedOneCycleBelowTheLimit();
        $heldDuringTheStart = null;

        $started = $this->startThroughTheContract($admitted, function () use (&$heldDuringTheStart): void {
            $heldDuringTheStart = !$this->publications()->tryToHold('widgets', '7') instanceof LockInterface;
        });

        self::assertSame([true, true, [], 0], [$started, $heldDuringTheStart, $this->stillQueued(), $this->ledger->count()]);
        self::assertInstanceOf(LockInterface::class, $this->publications()->tryToHold('widgets', '7'), 'The hold ends with the start.');
    }

    public function testAnAdmittedHeadWhosePublicationIsUnderWayIsNeitherStartedNorHandedOver(): void
    {
        $admitted = $this->admittedOneCycleBelowTheLimit();
        $this->completedCycles = self::CYCLE_LIMIT;
        $started = null;

        $this->publications()->whileHeld('widgets', '7', function () use ($admitted, &$started): void {
            $started = $this->startThroughTheContract($admitted);
        });

        self::assertSame([false, null, ['widgets'], 0], [$started, $this->queued('widgets')->handedOverAt, $this->projectsOf($this->heads()->due($this->clock->now())), $this->ledger->count()]);
    }

    public function testARefusedRecordAtTheStartLeavesTheAdmittedHeadQueuedAndNotStarted(): void
    {
        $this->recordInMemory(0);
        $admitted = $this->admittedOneCycleBelowTheLimit();
        $this->completedCycles = self::CYCLE_LIMIT;

        $started = $this->startThroughTheContract($admitted);

        self::assertSame([false, null, ['widgets']], [$started, $this->queued('widgets')->handedOverAt, $this->projectsOf($this->heads()->due($this->clock->now()))]);
    }

    public function testAReplacementPushedAfterTheAdmissionIsNotHandedOverAtTheStart(): void
    {
        $admitted = $this->admittedOneCycleBelowTheLimit();
        $this->queueChange('widgets', '7', self::REPLACEMENT);
        $this->completedCycles = self::CYCLE_LIMIT;

        $started = $this->startThroughTheContract($admitted);

        self::assertSame([false, self::REPLACEMENT, null, 0], [$started, $this->queued('widgets')->head, $this->queued('widgets')->handedOverAt, $this->ledger->count()]);
    }

    public function testAStartForACopyOfAnAdmittedHeadIsRefused(): void
    {
        $admitted = $this->admittedOneCycleBelowTheLimit();

        try {
            $this->startThroughTheContract(clone $admitted);
            self::fail('A copy of an admission must be refused.');
        } catch (AdmittedHeadMustComeFromTheLane) {
            self::assertSame([null, ['widgets']], [$this->queued('widgets')->handedOverAt, $this->stillQueued()]);
        }
    }

    public function testATakeOutsideAnOpenTransactionIsRefusedAndLeavesTheAdmittedHeadQueued(): void
    {
        $this->queueChange('widgets', '7', self::HEAD);
        [$admitted] = $this->admitIn('widgets', [self::HEAD => self::GREEN]);

        try {
            self::assertNotNull($this->issuer);
            (void) $this->issuer->takeAdmitted($admitted);
            self::fail('A take outside a transaction must be refused.');
        } catch (AdmittedHeadTakenOutsideRoundTransaction) {
            self::assertSame(['widgets'], $this->stillQueued());
        }
    }

    public function testACloneOfAnAdmittedHeadIsRefusedInsideATransactionAndLeavesTheHeadQueued(): void
    {
        $this->queueChange('widgets', '7', self::HEAD);
        [$admitted] = $this->admitIn('widgets', [self::HEAD => self::GREEN]);

        try {
            $this->takeThroughTheContract(clone $admitted);
            self::fail('A copy of an admission must be refused.');
        } catch (AdmittedHeadMustComeFromTheLane) {
            self::assertSame(['widgets'], $this->stillQueued());
        }
    }

    public function testAnAdmittedHeadTheLaneDidNotIssueIsRefusedInsideATransaction(): void
    {
        $this->queueChange('widgets', '7', self::HEAD);
        $foreign = new class implements AdmittedReviewHead {
            public function project(): string
            {
                return 'widgets';
            }

            public function change(): ChangeId
            {
                return new ChangeId('7');
            }

            public function commit(): CommitId
            {
                return new CommitId(AdmitToReviewLaneTest::HEAD);
            }

            public function admittedBy(): AdmittedBy
            {
                return AdmittedBy::FinishedCi;
            }
        };

        try {
            $this->takeThroughTheContract($foreign);
            self::fail('An admission the lane did not issue must be refused.');
        } catch (AdmittedHeadMustComeFromTheLane) {
            self::assertSame(['widgets'], $this->stillQueued());
        }
    }

    // Forced order: the boot of the older admission ends after the later one's, because its pull request lock can run out during a long boot.
    public function testAnOlderAdmissionThatEndsLateKeepsTheWaitForMainALaterOneStarted(): void
    {
        [$older, $later] = $this->admittedTwice();
        $this->issuer?->startWaitForMain($later);

        $this->issuer?->endWaitForMain($older);

        self::assertSame([HeadWait::ForMain], $this->heads()->waits());
    }

    public function testAnOlderAdmissionThatEndsLateDoesNotStartAgainTheWaitForMainALaterOneEnded(): void
    {
        [$older, $later] = $this->admittedTwice();
        $this->issuer?->startWaitForMain($later);
        $this->issuer?->endWaitForMain($later);

        $this->issuer?->startWaitForMain($older);

        self::assertSame([HeadWait::ForReviewer], $this->heads()->waits());
    }

    public function testAnAdmissionOfTheSameCommitBeforeItWasPushedAgainStartsNoWaitForMain(): void
    {
        [$older] = $this->admittedTwice(function (): void {
            $this->queueChange('widgets', '7', self::REPLACEMENT);
            $this->queueChange('widgets', '7', self::HEAD);
        });

        $this->issuer?->startWaitForMain($older);

        self::assertSame([HeadWait::ForReviewer], $this->heads()->waits());
    }

    public function testATurnThatLeavesAWaitingHeadOutEndsItsWaitForMainForAnEarlierAdmissionToo(): void
    {
        $this->queueChange('widgets', '7', self::HEAD);
        [$admitted] = $this->admitIn('widgets', [self::HEAD => self::GREEN]);
        $this->issuer?->startWaitForMain($admitted);
        $waiting = $this->heads()->waits();

        self::assertSame([], $this->issuer?->admit('widgets', [new ChangeId('7')], 0));
        $leftOut = $this->heads()->waits();
        $this->issuer->startWaitForMain($admitted);

        self::assertSame([[HeadWait::ForMain], [HeadWait::ForReviewer], [HeadWait::ForReviewer]], [$waiting, $leftOut, $this->heads()->waits()]);
    }

    public function testATurnThatAdmitsAWaitingHeadAgainKeepsItsWaitForMainUntilItsBootEnds(): void
    {
        $this->queueChange('widgets', '7', self::HEAD);
        [$admitted] = $this->admitIn('widgets', [self::HEAD => self::GREEN]);
        $this->issuer?->startWaitForMain($admitted);

        self::assertCount(1, $this->issuer?->admit('widgets', [new ChangeId('7')], 1) ?? []);

        self::assertSame([HeadWait::ForMain], $this->heads()->waits());
    }

    public function testACopyOfAnAdmittedHeadStartsNoWaitForMain(): void
    {
        $this->queueChange('widgets', '7', self::HEAD);
        [$admitted] = $this->admitIn('widgets', [self::HEAD => self::GREEN]);

        $this->expectException(AdmittedHeadMustComeFromTheLane::class);

        $this->issuer?->startWaitForMain(clone $admitted);
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-12-06 10:00:00 UTC');
        $this->recordInMemory(PHP_INT_MAX);
        $this->cyclesCompleted([]);
        $this->handOvers = new QueuedCycleHandOvers();
    }

    // Both from one lane, because it accepts only the admissions it issued.
    /**
     * @param ?Closure(): void $between
     *
     * @return array{AdmittedReviewHead, AdmittedReviewHead}
     */
    private function admittedTwice(?Closure $between = null): array
    {
        $this->queueChange('widgets', '7', self::HEAD);
        [$older] = $this->admitIn('widgets', [self::HEAD => self::GREEN]);
        self::assertNotNull($this->issuer);
        $between?->__invoke();
        [$later] = $this->issuer->admit('widgets', [new ChangeId('7')], 1);

        return [$older, $later];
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
        return new AdmitToReviewLane($this->lookingThrough($forge), $this->heads(), new ReviewAdmission(), $this->cycles(), self::getContainer()->get(LockFactory::class), $this->clock)($freeSlots);
    }

    private function lookingThrough(HeadChecks $forge): LookAtQueuedHead
    {
        return new LookAtQueuedHead($forge, $this->heads(), $this->clock, new NullLogger(), new HandleMissedCiStart(self::createStub(CiStartNudges::class), $this->heads(), self::createStub(Ledger::class), new NullLogger()), new SendBackRedCi(new UncountedFailedJobs(), $this->heads(), self::createStub(Ledger::class), self::createStub(ChangeRequests::class), $this->publications(), StoredSerializerFactory::create(), new NullLogger(), NoTransientRetries::create($this->manager()), NoMainToHold::create()), self::createStub(ChangeHeads::class), null === $this->blocker ? NoBlockerDetection::create() : ScriptedBlockerDetection::confirming($this->blocker), NoBlockerDetection::holding(), NoMainConflicts::create($this->heads()));
    }

    private function cycles(): ReviewCycles
    {
        return new ReviewCycles($this->requests, $this->publications(), $this->heads(), $this->recordsTo, $this->handOvers, new NullLogger(), $this->cycleLimit);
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

    private function queueChange(string $project, string $change, string $head): void
    {
        $this->heads()->queue(new PushedHead($project, new ChangeId($change), new CommitId($head)), $this->clock->now());
    }

    // Delivered after the admission returned, because a worker takes them only once the hand-over committed; reviewer-for-loop, so the publication policy lets them through; read from the ledger the hand-over was recorded in, because the delivery publishes the limit the ledger holds.
    /**
     * @param list<PublishReviewCyclesHandOver>|null $handOvers
     */
    private function deliverHandOversTo(ScriptedGitHub $github, ?array $handOvers = null): void
    {
        $github->pullHead ??= self::HEAD;
        $published = new PublishedReviews(new ConfiguredProjectModes(['spent' => 'reviewer-for-loop']), new HandedOverChanges(new InMemoryLedger()));
        $handler = new PublishReviewCyclesHandOverHandler($published, $github->forge(), $this->publications(), $this->cycleHandOvers(), new ReviewCycleAnswer(), new NullLogger());
        foreach ($handOvers ?? $this->handOvers->queued as $handOver) {
            $handler($handOver);
        }
    }

    // The watcher's pass over the open change at the handed-over head, over the forge the deliveries wrote to; what it queues, because a pass that finds the comment and the status shown schedules nothing.
    /**
     * @return list<PublishReviewCyclesHandOver>
     */
    private function catchUpPassOver(ScriptedGitHub $github): array
    {
        $queue = new QueuedCycleHandOvers();
        $recovery = new RecoverReviewCyclesHandOver(new ConfiguredProjectModes(['spent' => 'reviewer-for-loop']), $this->cycleHandOvers(), new ReviewCycleAnswer(), $github->publishedAnswers(), $queue);
        $recovery->recoverFor('spent', new OpenChange(new ChangeId(self::PULL), new CommitId(self::HEAD), $this->clock->now()));

        return $queue->queued;
    }

    // Over the install's rounds, because a verdict published after the hand-over is read there, and these tests publish none.
    private function cycleHandOvers(): ReviewCycleHandOvers
    {
        return new ReviewCycleHandOvers($this->recordsTo, self::getContainer()->get(ReviewRounds::class), new NullLogger(), []);
    }

    // From the writes GitHub stored and apart for the comment and the status, because a refused write shows nothing on the head and each of the two may be repeated alone.
    /**
     * @return array{comments: int, statuses: int}
     */
    private function publicationsOn(ScriptedGitHub $github): array
    {
        return [
            'comments' => count(array_filter($github->stored, static fn (string $write): bool => $write === 'POST '.self::API.'/issues/7/comments')),
            'statuses' => count(array_filter($github->stored, static fn (string $write): bool => $write === 'POST '.self::API.'/statuses/'.self::HEAD)),
        ];
    }

    /**
     * @param array<string, string> $answers
     *
     * @return list<AdmittedReviewHead>
     */
    private function admitIn(string $project, array $answers, int $freeSlots = 2): array
    {
        $this->issuer = $this->lane($this->recordedPerCommit($answers));

        return $this->issuer->admit($project, [new ChangeId('7'), new ChangeId('8')], $freeSlots);
    }

    // Keyed by commit, because one project's changes differ only by their heads; the recorded runs belong to HEAD, so the answer is mapped for HEAD and handed back as the asked head's. Each read's project is kept, so a test sees which projects' CI was read.
    /**
     * @param array<string, string> $answers
     */
    private function recordedPerCommit(array $answers): HeadChecks
    {
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(function (string $project, CommitId $head) use ($answers): CiState {
            $this->asked[] = $project;

            return new CiState($head, $this->ciOf($answers[$head->hash])->runs);
        });

        return $forge;
    }

    private function lane(HeadChecks $forge): ReviewLaneAdmission
    {
        return new AdmitToReviewLane($this->lookingThrough($forge), $this->heads(), new ReviewAdmission(), $this->cycles(), self::getContainer()->get(LockFactory::class), $this->clock);
    }

    /**
     * @param list<AdmittedReviewHead> $admitted
     *
     * @return list<array{string, string, string}>
     */
    private function identitiesOf(array $admitted): array
    {
        return array_map(static fn (AdmittedReviewHead $head): array => [$head->project(), $head->change()->value, $head->commit()->hash], $admitted);
    }

    private function takeThroughTheContract(AdmittedReviewHead $admitted): bool
    {
        $lane = $this->issuer ?? $this->lane($this->recordedPerCommit([]));

        return $this->manager()->getConnection()->transactional(static fn (): bool => $lane->takeAdmitted($admitted));
    }

    // Counted through a stub that reads the field on every call, so a test can publish a request for changes between the admission and the start.
    private function admittedOneCycleBelowTheLimit(): AdmittedReviewHead
    {
        $this->completedCycles = self::CYCLE_LIMIT - 1;
        $requests = self::createStub(ChangeRequests::class);
        $requests->method('completedCycles')->willReturnCallback(fn (): int => $this->completedCycles);
        $this->requests = $requests;
        $this->queueChange('widgets', '7', self::HEAD);
        [$admitted] = $this->admitIn('widgets', [self::HEAD => self::GREEN]);

        return $admitted;
    }

    // Takes the head in a transaction of its own, because the watcher's round start takes it inside its start transaction; true only when the start ran and its take succeeded.
    /**
     * @param (Closure(): void)|null $during
     */
    private function startThroughTheContract(AdmittedReviewHead $admitted, ?Closure $during = null): bool
    {
        self::assertNotNull($this->issuer);
        $started = false;
        $this->issuer->startWithCyclesLeft($admitted, function () use ($admitted, $during, &$started): void {
            $started = $this->takeThroughTheContract($admitted);
            $during?->__invoke();
        });

        return $started;
    }
}
