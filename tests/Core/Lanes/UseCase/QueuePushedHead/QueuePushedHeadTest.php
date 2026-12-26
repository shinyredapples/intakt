<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\QueuePushedHead;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\Infrastructure\StartingEntry;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\QueuePushedHead;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Core\Merge\Contract\LandingQueue;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Contract\PushedCommit;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Merge\UseCase\HandReadyHead\HandReadyHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Merge\NothingLands;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(QueuePushedHead::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(StartingEntry::class)]
#[UsesClass(LandingNotChanged::class)]
#[UsesClass(HandReadyHead::class)]
#[UsesClass(LandingSlots::class)]
#[UsesClass(LandingJobLocks::class)]
#[UsesClass(LandingTurns::class)]
#[UsesClass(LandingSlot::class)]
#[UsesClass(ReadyHead::class)]
#[UsesClass(ChangeHead::class)]
#[UsesClass(LandingRelease::class)]
#[UsesClass(PushedCommit::class)]
final class QueuePushedHeadTest extends KernelTestCase
{
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string NEXT = '2222222222222222222222222222222222222222';
    private const string OTHER = '3333333333333333333333333333333333333333';
    private const string REASON = 'The kernel does not boot: broken-kernel.php has a syntax error.';

    private MockClock $clock;

    public function testAPushedHeadIsQueuedDueAtTheClocksNow(): void
    {
        $this->pushedHeads()->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        $queued = $this->heads()->queued('alpha', new ChangeId('7'));

        self::assertSame([self::HEAD, '2026-12-07 10:00:00', null], [$queued?->head, $queued?->lookAgainAt->format('Y-m-d H:i:s'), $queued?->pendingSince]);
    }

    public function testALaterPushOfTheSameChangeReplacesTheQueuedHeadAndIsDueAtItsOwnTime(): void
    {
        $queue = $this->pushedHeads();
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $this->clock->sleep(90);

        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::NEXT));

        $queued = $this->heads()->queued('alpha', new ChangeId('7'));
        self::assertSame([self::NEXT, '10:01:30'], [$queued?->head, $queued?->lookAgainAt->format('H:i:s')]);
    }

    public function testAPushedHeadTakesItsChangeOutOfTheLandingQueueAsNoLongerReady(): void
    {
        $landing = $this->createMock(LandingQueue::class);
        $landing->expects($this->once())->method('receivePush')->with(new PushedCommit('alpha', new ChangeId('7'), new CommitId(self::NEXT)), self::isInstanceOf(Closure::class))->willReturnCallback(static function (PushedCommit $pushed, Closure $review): bool {
            $review();

            return true;
        });

        new QueuePushedHead($this->heads(), $this->clock, new NullLogger(), $landing)->queue('alpha', new ChangeId('7'), new CommitId(self::NEXT));

        self::assertSame(self::NEXT, $this->heads()->queued('alpha', new ChangeId('7'))?->head);
    }

    public function testALandingTurnsPreparedMergeLandingDoesNotHandToReviewIsNotQueued(): void
    {
        $landing = self::createStub(LandingQueue::class);
        $landing->method('receivePush')->willReturn(false);

        new QueuePushedHead($this->heads(), $this->clock, new NullLogger(), $landing)->queue('alpha', new ChangeId('7'), new CommitId(self::NEXT));

        self::assertNull($this->heads()->queued('alpha', new ChangeId('7')));
    }

    // Forced order on two connections to one SQLite file of its own: the landing job records the pushed commit as its merge while landing decides the push. No busy timeout, so the record is refused at once instead of waiting; its retry then finds the turn released, so the commit is reviewed and never also kept.
    public function testALandingRecordOfThePushedCommitDuringThePushWaitsForItAndThenFindsTheTurnGone(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'landing');
        $pusher = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        $lander = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);

        try {
            $pusher->executeStatement('PRAGMA busy_timeout=0');
            $lander->executeStatement('PRAGMA busy_timeout=0');
            $manager = $this->managerOn($pusher);
            new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
            $rig = new LandingRig(self::getContainer());
            $landing = new HandReadyHead(new LandingSlots($pusher), new LandingTurns(new LandingSlots($pusher), $rig->order(), $rig->ledger, $rig, $rig->clock, new LandingJobLocks($rig->lockFactory)), $rig->clock);
            $landing->handReadyHead('alpha', new ChangeId('7'), new CommitId(self::HEAD));
            $landing->handReadyHead('alpha', new ChangeId('8'), new CommitId(self::OTHER));
            $slots = new LandingSlots($lander);
            $refused = null;
            $record = static function () use ($slots, &$refused): void {
                try {
                    $slots->inTurnOf('alpha', static fn (): bool => $slots->keepPreparedMerge('alpha', 1, self::NEXT));
                } catch (LockWaitTimeoutException $busy) {
                    $refused = $busy;
                }
            };

            new QueuePushedHead(new ReviewLaneHeads($manager), $this->clock, new NullLogger(), new AnotherWorkerDuringReview($landing, $record))->queue('alpha', new ChangeId('7'), new CommitId(self::NEXT));

            self::assertInstanceOf(LockWaitTimeoutException::class, $refused);
            self::assertSame(
                [false, '8', self::NEXT],
                [$slots->inTurnOf('alpha', static fn (): bool => $slots->keepPreparedMerge('alpha', 1, self::NEXT)), $slots->holderOf('alpha')?->change, new ReviewLaneHeads($this->managerOn($lander))->queued('alpha', new ChangeId('7'))?->head],
            );
        } finally {
            $lander->close();
            $pusher->close();
            array_map(unlink(...), array_filter([$file, $file.'-journal', $file.'-wal', $file.'-shm'], is_file(...)));
        }
    }

    public function testAListingPassesOnTheHeadsLandingKeptAsPreparedMerges(): void
    {
        $merge = new OpenChange(new ChangeId('7'), new CommitId(self::NEXT), $this->clock->now());
        $landing = self::createStub(LandingQueue::class);
        $landing->method('releaseClosed')->willReturn([$merge]);

        self::assertSame([$merge], new QueuePushedHead($this->heads(), $this->clock, new NullLogger(), $landing)->releaseClosed('alpha', [$merge]));
    }

    public function testALandingReleaseThatFailsIsLoggedWithTheHeadAndFailsTheCallerSoItCanTryAgain(): void
    {
        $failure = LandingNotChanged::of('alpha', new RuntimeException('the ledger is full'));
        $landing = self::createStub(LandingQueue::class);
        $landing->method('receivePush')->willThrowException($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'Could not queue a pushed head in the review lane.',
            self::callback(static fn (array $context): bool => '7' === $context['change'] && self::HEAD === $context['head'] && $failure === $context['exception']),
        );

        $this->expectExceptionObject($failure);

        new QueuePushedHead($this->heads(), $this->clock, $logger, $landing)->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
    }

    public function testAStaleRoundsHeadRequeuedIntoAnEmptyQueueIsDueAtTheClocksNow(): void
    {
        $this->pushedHeads()->requeueUnlessSuperseded('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        $queued = $this->heads()->queued('alpha', new ChangeId('7'));

        self::assertSame([self::HEAD, '2026-12-07 10:00:00'], [$queued?->head, $queued?->lookAgainAt->format('Y-m-d H:i:s')]);
    }

    public function testAStaleRoundsHeadRequeuedWhileTheSameCommitIsQueuedKeepsTheEntryAsItIs(): void
    {
        $queue = $this->pushedHeads();
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $before = $this->heads()->queued('alpha', new ChangeId('7'));
        $this->heads()->recordPending($before ?? self::fail('queued'), $this->clock->now(), 1);
        $before = $this->heads()->queued('alpha', new ChangeId('7'));
        $this->clock->sleep(90);

        $queue->requeueUnlessSuperseded('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertEquals($before, $this->heads()->queued('alpha', new ChangeId('7')));
    }

    public function testAHeadRequeuedWhileASendBackParksTheSameCommitIsDueAtTheClocksNow(): void
    {
        $queue = $this->pushedHeads();
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $queue->handBackFailedBoot('alpha', $this->change(self::HEAD), self::REASON);
        $this->clock->sleep(90);

        $queue->requeueUnlessSuperseded('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame('10:01:30', $this->heads()->queued('alpha', new ChangeId('7'))?->lookAgainAt->format('H:i:s'));
    }

    public function testARedHeadThatIsDueKeepsItsDueTime(): void
    {
        $queue = $this->pushedHeads();
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $this->clock->sleep(90);

        $queue->clearFinishedMarkOfRedHead('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame('10:00:00', $this->heads()->queued('alpha', new ChangeId('7'))?->lookAgainAt->format('H:i:s'));
    }

    public function testAFailedBootHandedBackParksTheHeadForAYearWithItsReasonAndNoFinishedMark(): void
    {
        $queue = $this->pushedHeads();
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $this->markFinished();

        $queue->handBackFailedBoot('alpha', $this->change(self::HEAD), self::REASON);

        $queued = $this->heads()->queued('alpha', new ChangeId('7'));
        self::assertSame([self::REASON, '2027-12-07 10:00:00', null], [$queued?->bootFailure, $queued?->lookAgainAt->format('Y-m-d H:i:s'), $queued?->ciFinishedAt]);
        self::assertSame([self::HEAD], array_map(static fn (ReviewLaneHead $head): string => $head->head, $this->heads()->handedBackAfterFailedBoot()));
    }

    public function testAFailedBootOfAHeadWithoutALaneEntryIsParkedForAYearWithItsReason(): void
    {
        $this->pushedHeads()->handBackFailedBoot('alpha', $this->change(self::HEAD), self::REASON);

        $queued = $this->heads()->queued('alpha', new ChangeId('7'));
        self::assertSame([self::HEAD, self::REASON, '2027-12-07 10:00:00', null], [$queued?->head, $queued?->bootFailure, $queued?->lookAgainAt->format('Y-m-d H:i:s'), $queued?->ciFinishedAt]);
    }

    public function testAFailedBootHandedBackTwiceWithoutALaneEntryIsListedOnce(): void
    {
        $queue = $this->pushedHeads();
        $queue->handBackFailedBoot('alpha', $this->change(self::HEAD), self::REASON);

        $queue->handBackFailedBoot('alpha', $this->change(self::HEAD), self::REASON);

        self::assertSame([self::HEAD], array_map(static fn (ReviewLaneHead $head): string => $head->head, $this->heads()->handedBackAfterFailedBoot()));
    }

    public function testAHandBackOfAHeadTheLaneHandedOverLeavesItsEntryHandedOverWithoutAReason(): void
    {
        $queue = $this->pushedHeads();
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $queued = $this->heads()->queued('alpha', new ChangeId('7')) ?? self::fail('queued');
        self::assertTrue($this->heads()->handOver($queued, $queued->looks, $this->clock->now()));
        $before = $this->heads()->queued('alpha', new ChangeId('7'));

        $queue->handBackFailedBoot('alpha', $this->change(self::HEAD), self::REASON);

        self::assertEquals($before, $this->heads()->queued('alpha', new ChangeId('7')));
    }

    public function testAHandBackOfAnOlderCommitLeavesTheHeadPushedSinceDueWithoutAReason(): void
    {
        $queue = $this->pushedHeads();
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::NEXT));

        $queue->handBackFailedBoot('alpha', $this->change(self::HEAD), self::REASON);

        $queued = $this->heads()->queued('alpha', new ChangeId('7'));
        self::assertSame([null, '2026-12-07 10:00:00'], [$queued?->bootFailure, $queued?->lookAgainAt->format('Y-m-d H:i:s')]);
        self::assertSame([], $this->heads()->handedBackAfterFailedBoot());
    }

    public function testAPushAfterAFailedBootsHandBackReplacesTheHeadAndItsReason(): void
    {
        $queue = $this->pushedHeads();
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $queue->handBackFailedBoot('alpha', $this->change(self::HEAD), self::REASON);
        $this->clock->sleep(90);

        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::NEXT));

        $queued = $this->heads()->queued('alpha', new ChangeId('7'));
        self::assertSame([self::NEXT, null, '10:01:30'], [$queued?->head, $queued?->bootFailure, $queued?->lookAgainAt->format('H:i:s')]);
    }

    public function testARedHeadAFailedBootHandedBackLosesItsReasonAndIsDueAtTheClocksNow(): void
    {
        $queue = $this->pushedHeads();
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $queue->handBackFailedBoot('alpha', $this->change(self::HEAD), self::REASON);
        $this->clock->sleep(90);

        $queue->clearFinishedMarkOfRedHead('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        $queued = $this->heads()->queued('alpha', new ChangeId('7'));
        self::assertSame([null, '10:01:30'], [$queued?->bootFailure, $queued?->lookAgainAt->format('H:i:s')]);
    }

    public function testAHandBackTheQueueCannotWriteFailsTheCallerSoItCanTryAgain(): void
    {
        $unwritable = self::createStub(EntityManagerInterface::class);
        $unwritable->method('getConnection')->willReturn(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));

        $this->expectException(TableNotFoundException::class);

        new QueuePushedHead(new ReviewLaneHeads($unwritable), $this->clock, new NullLogger(), new NothingLands())->handBackFailedBoot('alpha', $this->change(self::HEAD), self::REASON);
    }

    public function testAHeadRequeuedWhileItsEntryIsHandedOverStaysHandedOverAndParked(): void
    {
        $queue = $this->pushedHeads();
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $queue->handBackFailedBoot('alpha', $this->change(self::HEAD), self::REASON);
        $parked = $this->heads()->queued('alpha', new ChangeId('7')) ?? self::fail('queued');
        self::assertTrue($this->heads()->handOver($parked, $parked->looks, $this->clock->now()));
        $before = $this->heads()->queued('alpha', new ChangeId('7'));

        $queue->requeueUnlessSuperseded('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertEquals($before, $this->heads()->queued('alpha', new ChangeId('7')));
    }

    public function testAStaleRoundsHeadRequeuedAfterANewerHeadWasQueuedLeavesTheNewerHead(): void
    {
        $queue = $this->pushedHeads();
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::NEXT));
        $newer = $this->heads()->queued('alpha', new ChangeId('7'));
        self::assertSame(self::NEXT, ($newer ?? self::fail('the newer head is queued'))->head);
        $this->clock->sleep(90);

        $queue->requeueUnlessSuperseded('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertEquals($newer, $this->heads()->queued('alpha', new ChangeId('7')));
    }

    public function testAStaleRoundsHeadRequeuedForTheSameChangeNumberInAnotherProjectInsertsAndLeavesTheFirstProjectsEntry(): void
    {
        $queue = $this->pushedHeads();
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $first = $this->heads()->queued('alpha', new ChangeId('7'));
        $this->clock->sleep(90);

        $queue->requeueUnlessSuperseded('beta', new ChangeId('7'), new CommitId(self::NEXT));

        $second = $this->heads()->queued('beta', new ChangeId('7'));
        self::assertSame([self::NEXT, '10:01:30'], [$second?->head, $second?->lookAgainAt->format('H:i:s')]);
        self::assertEquals($first, $this->heads()->queued('alpha', new ChangeId('7')));
    }

    // Forced order on two connections to one SQLite file of its own, on every engine CI runs: the newer head's insert is held open while the stale round's re-queue runs. No busy timeout, so the refusal an install waits out is reported at once: one process cannot wait for itself.
    public function testAStaleRoundsHeadRequeuedWhileANewerHeadsInsertIsOpenFailsIsLoggedAndItsRetryLeavesTheNewerHead(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'lane');
        $winner = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        $loser = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);

        try {
            $winner->executeStatement('PRAGMA busy_timeout=0');
            $loser->executeStatement('PRAGMA busy_timeout=0');
            $manager = $this->managerOn($winner);
            new SchemaTool($manager)->createSchema([$manager->getClassMetadata(ReviewLaneHead::class)]);
            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects($this->once())->method('error')->with(
                'Could not queue a stale round\'s head again in the review lane.',
                self::callback(static fn (array $context): bool => self::HEAD === $context['head'] && $context['exception'] instanceof LockWaitTimeoutException),
            );
            $stale = new QueuePushedHead(new ReviewLaneHeads($this->managerOn($loser)), $this->clock, $logger, new NothingLands());

            $winner->beginTransaction();
            new QueuePushedHead(new ReviewLaneHeads($manager), $this->clock, new NullLogger(), new NothingLands())->queue('alpha', new ChangeId('7'), new CommitId(self::NEXT));
            $refused = $this->refusalOf($stale);
            $winner->commit();
            $newer = new ReviewLaneHeads($manager)->queued('alpha', new ChangeId('7'));
            $this->clock->sleep(90);
            $stale->requeueUnlessSuperseded('alpha', new ChangeId('7'), new CommitId(self::HEAD));

            self::assertInstanceOf(LockWaitTimeoutException::class, $refused);
            self::assertSame([1, self::NEXT], [count($loser->fetchFirstColumn('SELECT id FROM review_lane_head')), $newer?->head]);
            self::assertEquals($newer, new ReviewLaneHeads($this->managerOn($loser))->queued('alpha', new ChangeId('7')));
        } finally {
            $loser->close();
            $winner->close();
            array_map(unlink(...), array_filter([$file, $file.'-journal', $file.'-wal', $file.'-shm'], is_file(...)));
        }
    }

    public function testAHeadTheQueueCannotWriteIsLoggedAsAnErrorAndFailsTheCallerSoItCanTryAgain(): void
    {
        $unwritable = self::createStub(EntityManagerInterface::class);
        $unwritable->method('getConnection')->willReturn(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'Could not queue a pushed head in the review lane.',
            self::callback(static fn (array $context): bool => 'alpha' === $context['project'] && '7' === $context['change'] && self::HEAD === $context['head'] && $context['exception'] instanceof LandingNotChanged && $context['exception']->getPrevious() instanceof TableNotFoundException),
        );

        $this->expectException(LandingNotChanged::class);

        new QueuePushedHead(new ReviewLaneHeads($unwritable), $this->clock, $logger, new NothingLands())->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
    }

    public function testAStaleRoundsHeadTheQueueCannotWriteIsLoggedAsAnErrorAndFailsTheCallerSoItCanTryAgain(): void
    {
        $unwritable = self::createStub(EntityManagerInterface::class);
        $unwritable->method('getConnection')->willReturn(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'Could not queue a stale round\'s head again in the review lane.',
            self::callback(static fn (array $context): bool => 'alpha' === $context['project'] && '7' === $context['change'] && self::HEAD === $context['head'] && $context['exception'] instanceof TableNotFoundException),
        );

        $this->expectException(TableNotFoundException::class);

        new QueuePushedHead(new ReviewLaneHeads($unwritable), $this->clock, $logger, new NothingLands())->requeueUnlessSuperseded('alpha', new ChangeId('7'), new CommitId(self::HEAD));
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock('2026-12-07 10:00:00 UTC');
    }

    private function pushedHeads(): QueuePushedHead
    {
        return new QueuePushedHead($this->heads(), $this->clock, new NullLogger(), new NothingLands());
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
    }

    private function markFinished(): void
    {
        $queued = $this->heads()->queued('alpha', new ChangeId('7')) ?? self::fail('queued');
        $look = $this->heads()->startLook($queued) ?? self::fail('look');
        self::assertTrue($this->heads()->recordFinished($queued, $this->clock->now(), $look));
    }

    private function change(string $head): OpenChange
    {
        return new OpenChange(new ChangeId('7'), new CommitId($head), $this->clock->now());
    }

    private function managerOn(Connection $connection): EntityManagerInterface
    {
        $shared = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $shared);

        return new EntityManager($connection, $shared->getConfiguration());
    }

    private function refusalOf(QueuePushedHead $stale): ?LockWaitTimeoutException
    {
        try {
            $stale->requeueUnlessSuperseded('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        } catch (LockWaitTimeoutException $failure) {
            return $failure;
        }

        return null;
    }
}
