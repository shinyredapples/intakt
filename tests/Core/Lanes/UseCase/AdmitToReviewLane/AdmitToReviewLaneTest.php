<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\AdmitToReviewLane;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\ReadHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\AdmitToReviewLane;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Watcher\UseCase\AdmitHeads\RecordedChecks;
use Intakt\Tests\Core\Watcher\UseCase\AdmitHeads\WrongHeadChecks;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;

#[Group('persistence')]
#[CoversClass(AdmitToReviewLane::class)]
#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewAdmission::class)]
#[UsesClass(ReadHead::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(CiState::class)]
final class AdmitToReviewLaneTest extends KernelTestCase
{
    private const string PENDING = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string GREEN = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string RED = 'cccccccccccccccccccccccccccccccccccccccc';

    private MockClock $clock;
    private RecordedChecks $checks;

    public function testAHeadWithPendingCiGoesBackToItsQueueWithALookAgainTimeAndHoldsNoSlotAndNoLock(): void
    {
        $this->queue('1', self::PENDING);

        $taken = $this->lane()();

        self::assertNull($taken);
        self::assertSame([['pending_since' => '2026-12-06 10:30:00', 'look_again_at' => '2026-12-06 10:31:00', 'in_review_since' => null]], $this->rows());
        self::assertSame(0, $this->heads()->inReview());
        $lock = $this->locks()->createLock(LanesServices::REVIEW_LANE_LOCK);
        self::assertTrue($lock->acquire());
        $lock->release();
    }

    public function testAPendingHeadIsNotReadAgainBeforeItsLookAgainTime(): void
    {
        $this->queue('1', self::PENDING);
        $this->lane()();

        $this->clock->sleep(59);
        $this->lane()();
        $this->clock->sleep(1);
        $this->lane()();

        self::assertSame([self::PENDING, self::PENDING], $this->checks->asked);
    }

    public function testAHeadWithFinishedCiIsTakenBeforeAPendingHeadQueuedEarlier(): void
    {
        $this->queue('1', self::PENDING);
        $this->clock->sleep(60);
        $this->queue('2', self::GREEN);

        $taken = $this->lane()();

        self::assertSame('2', $taken?->change);
        self::assertSame(['2'], $this->inReview());
    }

    public function testAHeadWithRedCiCountsAsFinishedAndIsTakenBeforeAPendingOne(): void
    {
        $this->queue('1', self::PENDING);
        $this->queue('3', self::RED);

        self::assertSame('3', $this->lane()()?->change);
    }

    public function testAHeadPendingForThirtyMinutesIsAdmittedByAge(): void
    {
        $this->queue('1', self::PENDING);
        $this->lane()();

        $this->clock->modify('2026-12-06 10:59:00');
        $stillWaiting = $this->lane()();
        $this->clock->modify('2026-12-06 11:00:00');
        $admitted = $this->lane()();

        self::assertNull($stillWaiting);
        self::assertSame('1', $admitted?->change);
        self::assertSame(['1'], $this->inReview());
    }

    // The recorded run was created at 09:30, an hour before the first read: the age counts from the read, because a rerun keeps its first attempt's creation time.
    public function testARunCreatedLongBeforeTheFirstPendingReadDoesNotAdmitTheHeadByAge(): void
    {
        $this->clock->modify('2026-12-06 11:00:00');
        $this->queue('1', self::PENDING);

        self::assertNull($this->lane()());
        self::assertSame([], $this->inReview());
    }

    public function testAHeadWithFinishedCiGoesBeforeAHeadAdmittedByAge(): void
    {
        $this->queue('1', self::PENDING);
        $this->lane()();
        $this->clock->modify('2026-12-06 11:00:00');
        $this->queue('2', self::GREEN);

        self::assertSame('2', $this->lane()()?->change);
        self::assertSame([['pending_since' => '2026-12-06 10:30:00', 'look_again_at' => null, 'in_review_since' => null], ['pending_since' => null, 'look_again_at' => null, 'in_review_since' => '2026-12-06 11:00:00']], $this->rows());
    }

    public function testAHeadPassedOverByAFinishedHeadIsAdmittedByAgeAtTheNextTurnIntoTheSecondSlot(): void
    {
        $this->queue('1', self::PENDING);
        $this->lane(slots: 2)();
        $this->clock->modify('2026-12-06 11:00:00');
        $this->queue('2', self::GREEN);
        $this->lane(slots: 2)();

        $next = $this->lane(slots: 2)();

        self::assertSame('1', $next?->change);
        self::assertSame(['1', '2'], $this->inReview());
    }

    public function testAHeadPastTheAgeStaysDueWhileTheLaneLockIsBusyAndIsTakenOnceItIsFree(): void
    {
        $this->queue('1', self::PENDING);
        $this->lane()();
        $this->clock->modify('2026-12-06 11:00:00');
        $held = $this->locks()->createLock(LanesServices::REVIEW_LANE_LOCK);
        self::assertTrue($held->acquire());

        $whileBusy = $this->lane()();
        $held->release();
        $afterwards = $this->lane()();

        self::assertNull($whileBusy);
        self::assertSame('1', $afterwards?->change);
    }

    public function testAHeadNotYetPastTheAgeStillGoesBackWithALookAgainTime(): void
    {
        $this->queue('1', self::PENDING);
        $this->lane()();
        $this->clock->modify('2026-12-06 10:59:59');

        $this->lane()();

        self::assertSame([['pending_since' => '2026-12-06 10:30:00', 'look_again_at' => '2026-12-06 11:00:59', 'in_review_since' => null]], $this->rows());
    }

    public function testAHeadThatNeverHadACiRunStartsNoWaitAndIsNotAdmittedByAge(): void
    {
        $this->queue('1', self::PENDING);
        $lane = new AdmitToReviewLane($this->heads(), $this->noRuns(), new ReviewAdmission(), $this->locks(), $this->clock, 1);
        $lane();

        $this->clock->modify('2026-12-06 11:00:00');
        $taken = $lane();

        self::assertNull($taken);
        self::assertSame([['pending_since' => null, 'look_again_at' => '2026-12-06 11:01:00', 'in_review_since' => null]], $this->rows());
    }

    public function testANewHeadWithFinishedCiIsTakenAlthoughTheOldHeadOfItsChangeWaitsForCi(): void
    {
        $this->queue('1', self::PENDING);
        $this->lane()();

        $this->queue('1', self::GREEN);

        self::assertSame(self::GREEN, $this->lane()()?->head);
    }

    // In a forced order, because only an inner turn saving the first pending read before the outer turn's read fails shows the race.
    public function testAFailedReadKeepsThePendingMomentAnotherTurnSavedMeanwhile(): void
    {
        $this->queue('1', self::PENDING);
        $inner = $this->lane();
        $failingAfterTheInnerTurn = new readonly class($inner) implements HeadChecks {
            public function __construct(private AdmitToReviewLane $inner)
            {
            }

            public function ciStateOf(string $project, CommitId $head): CiState
            {
                ($this->inner)();

                throw new ForgeReadFailed('The forge did not answer.');
            }
        };

        new AdmitToReviewLane($this->heads(), $failingAfterTheInnerTurn, new ReviewAdmission(), $this->locks(), $this->clock, 1)();

        self::assertSame([['pending_since' => '2026-12-06 10:30:00', 'look_again_at' => '2026-12-06 10:31:00', 'in_review_since' => null]], $this->rows());
    }

    public function testNoHeadIsReadWhileEveryReviewSlotIsTaken(): void
    {
        $this->queue('2', self::GREEN);
        $this->queue('4', self::GREEN);
        $this->lane()();

        self::assertNull($this->lane()());
        self::assertSame([self::GREEN, self::GREEN], $this->checks->asked);
        self::assertSame(['2'], $this->inReview());
    }

    public function testASecondSlotTakesTheNextHeadWithFinishedCi(): void
    {
        $this->queue('2', self::GREEN);
        $this->queue('4', self::GREEN);

        $first = $this->lane(slots: 2)();
        $second = $this->lane(slots: 2)();

        self::assertSame(['2', '4'], [$first?->change, $second?->change]);
    }

    public function testABusyLaneLockTakesNoHeadAndLeavesItDueForTheNextTurn(): void
    {
        $this->queue('2', self::GREEN);
        $held = $this->locks()->createLock(LanesServices::REVIEW_LANE_LOCK);
        self::assertTrue($held->acquire());

        $whileBusy = $this->lane()();
        $held->release();
        $afterwards = $this->lane()();

        self::assertNull($whileBusy);
        self::assertSame('2', $afterwards?->change);
    }

    public function testAnAnswerForAnotherHeadIsLookedAtAgainLaterWithoutStartingItsWait(): void
    {
        $this->queue('1', self::PENDING);

        $taken = new AdmitToReviewLane($this->heads(), new WrongHeadChecks(), new ReviewAdmission(), $this->locks(), $this->clock, 1)();

        self::assertNull($taken);
        self::assertSame([['pending_since' => null, 'look_again_at' => '2026-12-06 10:31:00', 'in_review_since' => null]], $this->rows());
    }

    public function testAFailedReadKeepsTheMomentTheHeadWasFirstSeenPending(): void
    {
        $this->queue('1', self::PENDING);
        $this->lane()();
        $this->clock->sleep(60);
        $failing = new class implements HeadChecks {
            public function ciStateOf(string $project, CommitId $head): CiState
            {
                throw new ForgeReadFailed('The forge did not answer.');
            }
        };

        new AdmitToReviewLane($this->heads(), $failing, new ReviewAdmission(), $this->locks(), $this->clock, 1)();

        self::assertSame([['pending_since' => '2026-12-06 10:30:00', 'look_again_at' => '2026-12-06 10:32:00', 'in_review_since' => null]], $this->rows());
    }

    // A reader may drop a suite that never started, so a head can lose its only run while it waits; its age still counts from the first pending read.
    public function testAHeadWhoseRunsVanishWhileItWaitsIsStillAdmittedByAge(): void
    {
        $this->queue('1', self::PENDING);
        $this->lane()();
        $this->clock->modify('2026-12-06 11:00:00');

        $taken = new AdmitToReviewLane($this->heads(), $this->noRuns(), new ReviewAdmission(), $this->locks(), $this->clock, 1)();

        self::assertSame('1', $taken?->change);
    }

    public function testAHeadQueuedTwiceKeepsItsFirstPlace(): void
    {
        $this->queue('1', self::PENDING);
        $this->clock->sleep(60);
        $this->queue('1', self::PENDING);

        self::assertSame(['2026-12-06 10:30:00'], $this->connection()->fetchFirstColumn('SELECT queued_at FROM review_lane_head'));
    }

    public function testTheSameHeadQueuedAgainKeepsItsWait(): void
    {
        $this->queue('1', self::PENDING);
        $this->lane()();

        $this->queue('1', self::PENDING);

        self::assertSame([['pending_since' => '2026-12-06 10:30:00', 'look_again_at' => '2026-12-06 10:31:00', 'in_review_since' => null]], $this->rows());
    }

    public function testANewHeadPushedToAQueuedChangeReplacesTheOldHeadAndStartsItsWaitAfresh(): void
    {
        $this->queue('1', self::PENDING);
        $this->lane()();
        $this->clock->sleep(300);

        $this->queue('1', self::GREEN);

        self::assertSame([['head' => self::GREEN, 'queued_at' => '2026-12-06 10:30:00', 'pending_since' => null, 'look_again_at' => null, 'in_review_since' => null]], $this->connection()->fetchAllAssociative('SELECT head, queued_at, pending_since, look_again_at, in_review_since FROM review_lane_head'));
    }

    public function testANewHeadPushedToAChangeInReviewWaitsForItsOwnAdmission(): void
    {
        $this->queue('2', self::GREEN);
        $this->lane()();

        $this->queue('2', self::PENDING);

        self::assertSame([], $this->inReview());
        self::assertSame([self::PENDING], $this->connection()->fetchFirstColumn('SELECT head FROM review_lane_head'));
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-12-06 10:30:00 UTC');
        $this->checks = new RecordedChecks([self::PENDING => 'pending', self::GREEN => 'green', self::RED => 'red']);
    }

    private function queue(string $change, string $head): void
    {
        $this->heads()->queue('alpha', new OpenChange(new ChangeId($change), new CommitId($head), $this->clock->now()), $this->clock->now());
    }

    private function lane(int $slots = 1): AdmitToReviewLane
    {
        return new AdmitToReviewLane($this->heads(), $this->checks, new ReviewAdmission(), $this->locks(), $this->clock, $slots);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return $this->connection()->fetchAllAssociative('SELECT pending_since, look_again_at, in_review_since FROM review_lane_head ORDER BY change_ref');
    }

    /**
     * @return list<mixed>
     */
    private function inReview(): array
    {
        return $this->connection()->fetchFirstColumn('SELECT change_ref FROM review_lane_head WHERE in_review_since IS NOT NULL ORDER BY change_ref');
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->connection());
    }

    private function locks(): LockFactory
    {
        return self::getContainer()->get(LockFactory::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function noRuns(): HeadChecks
    {
        return new class implements HeadChecks {
            public function ciStateOf(string $project, CommitId $head): CiState
            {
                return new CiState($head, []);
            }
        };
    }
}
