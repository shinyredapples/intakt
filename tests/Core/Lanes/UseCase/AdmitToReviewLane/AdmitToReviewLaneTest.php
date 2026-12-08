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
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\AdmitToReviewLane;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\HandleMissedCiStart;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\DiscardedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Plugin\Forge\Contract\ChangeId;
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
final class AdmitToReviewLaneTest extends KernelTestCase
{
    // The recorded GitHub answers' head, because the mapping keeps only the runs of the head it was asked about; the projects tell the heads apart.
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string PENDING = 'runs_in_progress.json';
    private const string GREEN = 'runs_green.json';

    private MockClock $clock;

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

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-12-06 10:00:00 UTC');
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
        return new AdmitToReviewLane($this->lookingThrough($forge), $this->heads(), new ReviewAdmission(), self::getContainer()->get(LockFactory::class), $this->clock)($freeSlots);
    }

    private function lookingThrough(HeadChecks $forge): LookAtQueuedHead
    {
        return new LookAtQueuedHead($forge, $this->heads(), $this->clock, new NullLogger(), new HandleMissedCiStart(self::createStub(CiStartNudges::class), $this->heads(), self::createStub(Ledger::class), new NullLogger()));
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
        return new AdmitToReviewLane($this->lookingThrough($this->recorded($answers)), $this->heads(), new ReviewAdmission(), self::getContainer()->get(LockFactory::class), $this->clock)($freeSlots);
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
