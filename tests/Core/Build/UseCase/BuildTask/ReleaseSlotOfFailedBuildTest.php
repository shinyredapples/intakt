<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Domain\FinishedBuildClaim;
use Intakt\Core\Build\UseCase\BuildTask\BuildClaimedTaskHandler;
use Intakt\Core\Build\UseCase\BuildTask\ClaimedProjectNotConfigured;
use Intakt\Core\Build\UseCase\BuildTask\ClaimedTaskNotBuilt;
use Intakt\Core\Build\UseCase\BuildTask\EndedClaims;
use Intakt\Core\Build\UseCase\BuildTask\FinishedClaims;
use Intakt\Core\Build\UseCase\BuildTask\PushRemoteRefused;
use Intakt\Core\Build\UseCase\BuildTask\ReleaseSlotOfFailedBuild;
use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Kernel;
use Intakt\Tests\Core\Build\ParkedTaskTable;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use ReflectionClass;
use RuntimeException;
use stdClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Throwable;

#[CoversClass(ReleaseSlotOfFailedBuild::class)]
#[CoversClass(EndedClaims::class)]
#[CoversClass(ClaimedProjectNotConfigured::class)]
#[CoversClass(ClaimedTaskNotBuilt::class)]
#[UsesClass(BuildClaimedTask::class)]
#[UsesClass(SlotClaim::class)]
#[CoversClass(FinishedClaims::class)]
#[UsesClass(BuildClaimedTaskHandler::class)]
#[UsesClass(Kernel::class)]
final class ReleaseSlotOfFailedBuildTest extends KernelTestCase
{
    private RecordingEndedBuilds $ended;

    private LockFactory $locks;

    private Connection $database;

    private FinishedClaims $finished;

    private BufferingLogger $log;

    /**
     * @return iterable<string, array{Throwable, BuildEnd}>
     */
    public static function failuresOfAnUnreleasedClaim(): iterable
    {
        $claimed = self::claimed();
        $notQueued = new RuntimeException('The queue is locked.');
        $crash = ClaimedTaskNotBuilt::stopped($claimed, new RuntimeException('The disk is full.'))->withItsSlotKept(BuildEnd::Failed, $notQueued);

        yield 'a crash after a step whose release was not queued' => [$crash, BuildEnd::Failed];
        yield 'a crash whose release was not queued and whose mark was not written' => [ClaimedTaskNotBuilt::unmarked($claimed, new RuntimeException('disk full'), $crash), BuildEnd::Failed];
        yield 'a crash before the first step whose retries ran out' => [new RuntimeException('The ledger is locked.'), BuildEnd::NotStarted];
        yield 'a project without a repository' => [ClaimedProjectNotConfigured::withoutRepository($claimed), BuildEnd::NotStarted];
        yield 'a project without a job image' => [ClaimedProjectNotConfigured::withoutImage($claimed), BuildEnd::NotStarted];
        yield 'a refused push remote whose release was not queued' => [ClaimedTaskNotBuilt::refused($claimed, PushRemoteRefused::because('another repository'))->withItsSlotKept(BuildEnd::NotStarted, $notQueued), BuildEnd::NotStarted];
        yield 'a passed build whose release was not queued' => [ClaimedTaskNotBuilt::keepingItsSlot($claimed, BuildEnd::Pushed, $notQueued), BuildEnd::Pushed];
    }

    #[DataProvider('failuresOfAnUnreleasedClaim')]
    public function testABuildMessageThatFailedForGoodReleasesItsSlotAsItsBuildEndedAndIsMarkedFinished(Throwable $failure, BuildEnd $end): void
    {
        $claimed = self::claimed();

        ($this->listener())($this->failed($claimed, new HandlerFailedException(new Envelope($claimed), [$failure])));

        self::assertEquals([[self::claim(), $end]], $this->ended->releases);
        self::assertTrue($this->finished->finished($claimed));
    }

    // Forced order: a delivery that comes in while the release is decided needs the task's lock, so it comes back later and then finds the mark.
    public function testNoDeliveryCanStartWhileAFailedCopyReleasesTheSlot(): void
    {
        $taken = null;
        $this->ended->duringTheSend = function () use (&$taken): void {
            $taken = $this->taskLock()->acquire(blocking: false);
        };

        ($this->listener())($this->failed(self::claimed(), new RuntimeException('gave up')));

        self::assertFalse($taken);
        self::assertCount(1, $this->ended->releases);
        self::assertTrue($this->taskLock()->acquire(blocking: false));
    }

    // The queue shares the mark's connection, so a row written during the send stands for the queued release.
    public function testAReleaseWhoseMarkIsNotWrittenIsTakenBackAndLogged(): void
    {
        $this->database->executeStatement('CREATE TABLE queue (body VARCHAR(20) NOT NULL)');
        $this->database->executeStatement(sprintf("CREATE TRIGGER refuse_mark BEFORE INSERT ON %s BEGIN SELECT RAISE(FAIL, 'disk full'); END", FinishedBuildClaim::TABLE));
        $this->ended->duringTheSend = fn () => $this->database->insert('queue', ['body' => 'release']);

        ($this->listener())($this->failed(self::claimed(), new RuntimeException('gave up')));

        self::assertSame([], $this->database->fetchAllAssociative('SELECT body FROM queue'));
        self::assertSame(['error'], array_column($this->log->cleanLogs(), 0));
    }

    // Not released, because the delivery that marked the claim released its slot, and this one's end could overtake that release.
    public function testACopyThatFailsForGoodAfterItsClaimsBuildEndedReleasesNothing(): void
    {
        $this->finished->markFinished(self::claimed());

        ($this->listener())($this->failed(self::claimed(), new RuntimeException('gave up')));

        self::assertSame([], $this->ended->releases);
    }

    // Forced order: a late copy holds the task's lock just to find the mark, which must not cost the ended build its release.
    public function testAMarkedBuildWhoseReleaseWasNotQueuedIsReleasedWhileALateCopyHoldsTheLock(): void
    {
        $this->finished->markFinished(self::claimed());
        self::assertTrue($this->taskLock()->acquire(blocking: false));

        ($this->listener())($this->failed(self::claimed(), ClaimedTaskNotBuilt::keepingItsSlot(self::claimed(), BuildEnd::Pushed, new RuntimeException('The queue is locked.'))));

        self::assertEquals([[self::claim(), BuildEnd::Pushed]], $this->ended->releases);
    }

    public function testABuildMessageWhoseFailureCameWithoutAHandlersWrapReleasesItsSlotToo(): void
    {
        ($this->listener())($this->failed(self::claimed(), new RuntimeException('gave up')));

        self::assertEquals([[self::claim(), BuildEnd::NotStarted]], $this->ended->releases);
    }

    public function testABuildMessageThatWillBeRetriedKeepsItsSlot(): void
    {
        $event = $this->failed(self::claimed(), new RuntimeException('again'));
        $event->setForRetry();

        ($this->listener())($event);

        self::assertSame([], $this->ended->releases);
    }

    // Not again, because a second release of a passed build could overtake the first one in a parallel worker and store the task as failed.
    public function testAReleasedBuildWhoseMarkWasNotWrittenIsNotReleasedAgain(): void
    {
        ($this->listener())($this->failed(self::claimed(), ClaimedTaskNotBuilt::unmarked(self::claimed(), new RuntimeException('disk full'), null)));

        self::assertSame([], $this->ended->releases);
    }

    // Forced order: the copy fails for good while the first delivery still builds, so the slot is left to that build's own end.
    public function testACopyThatFailsForGoodWhileItsClaimsBuildRunsKeepsTheSlot(): void
    {
        self::assertTrue($this->taskLock()->acquire(blocking: false));

        ($this->listener())($this->failed(self::claimed(), new RuntimeException('gave up')));

        self::assertSame([], $this->ended->releases);
    }

    public function testAnotherFailedMessageReleasesNothing(): void
    {
        ($this->listener())($this->failed(new stdClass(), new RuntimeException('other')));

        self::assertSame([], $this->ended->releases);
    }

    public function testAReleaseTheQueueRefusesIsLoggedWithoutStoppingTheWorker(): void
    {
        $this->ended->failingSends = 1;

        ($this->listener())($this->failed(self::claimed(), new RuntimeException('gave up')));

        self::assertSame([], $this->ended->releases);
        self::assertSame([['error', 'The slot {slot} of the failed build of issue {issue} of project "{project}" could not be released, so it stays held until the check for stranded claims: {reason}']], array_map(static fn (mixed $entry): array => is_array($entry) ? [$entry[0], $entry[1]] : [], $this->log->cleanLogs()));
    }

    // Built without its constructor, because that is how a body written by a release whose class had another shape decodes.
    public function testABuildMessageWithoutItsClaimIsLoggedWithoutStoppingTheWorker(): void
    {
        ($this->listener())($this->failed(new ReflectionClass(BuildClaimedTask::class)->newInstanceWithoutConstructor(), new RuntimeException('gave up')));

        self::assertSame([], $this->ended->releases);
        self::assertSame(['error'], array_column($this->log->cleanLogs(), 0));
    }

    public function testTheContainerDecidesTheRetryThenReleasesTheSlotThenParksTheMessage(): void
    {
        $events = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $events);
        $expected = [SendFailedMessageForRetryListener::class, ReleaseSlotOfFailedBuild::class, SendFailedMessageToFailureTransportListener::class];

        $order = array_map(static fn (mixed $listener): string => get_debug_type(is_array($listener) ? $listener[0] : $listener), $events->getListeners(WorkerMessageFailedEvent::class));

        self::assertSame($expected, array_values(array_intersect($order, $expected)));
    }

    protected function setUp(): void
    {
        $this->ended = new RecordingEndedBuilds();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->log = new BufferingLogger();
        $this->database = ParkedTaskTable::inMemory();
        $this->database->executeStatement(sprintf('CREATE TABLE %s (claim VARCHAR(64) NOT NULL, finished_at DATETIME NOT NULL, PRIMARY KEY (claim))', FinishedBuildClaim::TABLE));
        $this->finished = new FinishedClaims($this->database, new MockClock());
    }

    private static function claimed(): BuildClaimedTask
    {
        return new BuildClaimedTask('alpha', 7, 2, new DateTimeImmutable('2026-12-07T10:00:00Z'));
    }

    private function listener(): ReleaseSlotOfFailedBuild
    {
        return new ReleaseSlotOfFailedBuild($this->ended, new EndedClaims($this->finished, $this->locks), $this->log);
    }

    // Not released on its own, because a test keeps no reference to a lock another delivery is to hold.
    private function taskLock(): LockInterface
    {
        return $this->locks->createLock(
            BuildClaimedTaskHandler::runLockKeyOf(self::claimed()),
            ttl: null,
            autoRelease: false,
        );
    }

    private function failed(object $message, Throwable $failure): WorkerMessageFailedEvent
    {
        return new WorkerMessageFailedEvent(new Envelope($message), 'async', $failure);
    }

    private static function claim(): SlotClaim
    {
        return new SlotClaim('alpha', 7, 2, new DateTimeImmutable('2026-12-07T10:00:00Z'));
    }
}
