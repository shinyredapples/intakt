<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\ReleaseStrandedClaims;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Domain\FinishedBuildClaim;
use Intakt\Core\Build\UseCase\BuildTask\BuildClaimedTaskHandler;
use Intakt\Core\Build\UseCase\BuildTask\EndedClaims;
use Intakt\Core\Build\UseCase\BuildTask\FinishedClaims;
use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Lanes\Contract\ClaimStanding;
use Intakt\Core\Lanes\Contract\CurrentBuildClaims;
use Intakt\Core\Lanes\Contract\HeldClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\SlotCurrentBuildClaims;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlot;
use Intakt\Core\Lanes\UseCase\ReleaseStrandedClaims\ClaimMessagesInQueue;
use Intakt\Core\Lanes\UseCase\ReleaseStrandedClaims\ReleaseStrandedClaims;
use Intakt\Core\Lanes\UseCase\ReleaseStrandedClaims\ReleaseStrandedClaimsHandler;
use Intakt\Core\Lanes\UseCase\ReleaseStrandedClaims\StrandedClaimsSchedule;
use Intakt\Core\Platform\Contract\QueuedMessages;
use Intakt\Core\Platform\Contract\SchedulesAcrossRestarts;
use Intakt\Core\Platform\Infrastructure\AsyncQueuedMessages;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Platform\DoctrineAsyncQueue;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Scheduler\RecurringMessage;

#[Group('persistence')]
#[CoversClass(ReleaseStrandedClaimsHandler::class)]
#[CoversClass(ClaimMessagesInQueue::class)]
#[CoversClass(StrandedClaimsSchedule::class)]
#[CoversClass(EndedClaims::class)]
#[UsesClass(ReleaseStrandedClaims::class)]
#[UsesClass(ReleaseBuildSlot::class)]
#[UsesClass(AsyncQueuedMessages::class)]
#[UsesClass(BuildClaimedTask::class)]
#[UsesClass(BuildClaimedTaskHandler::class)]
#[UsesClass(FinishedClaims::class)]
#[UsesClass(FinishedBuildClaim::class)]
#[UsesClass(SlotClaim::class)]
#[UsesClass(SlotCurrentBuildClaims::class)]
#[UsesClass(BuildSlots::class)]
#[UsesClass(LaneTasks::class)]
#[UsesClass(Branch::class)]
#[UsesClass(SchedulesAcrossRestarts::class)]
final class ReleaseStrandedClaimsHandlerTest extends KernelTestCase
{
    use DoctrineAsyncQueue;

    private LockFactory $locks;

    private MockClock $clock;

    private BufferingLogger $log;

    /** @var array<int, ClaimStanding|DateTimeImmutable|RuntimeException> */
    private array $standings = [];

    /**
     * @return iterable<string, array{object}>
     */
    public static function messagesThatStillSettleTheClaim(): iterable
    {
        yield 'its build' => [new BuildClaimedTask('alpha', 7, 1, self::claimedAt())];
        yield 'its release' => [new ReleaseBuildSlot('alpha', 1, 7, 'the build failed', BuildEnd::Failed, self::claimedAt())];
        yield 'a release of whatever claim the task holds' => [new ReleaseBuildSlot('alpha', 1, 7, 'The image does not build.')];
    }

    /**
     * @return iterable<string, array{object}>
     */
    public static function messagesOfOtherClaims(): iterable
    {
        $earlier = self::claimedAt()->modify('-1 microsecond');

        yield 'a build of an earlier claim' => [new BuildClaimedTask('alpha', 7, 1, $earlier)];
        yield 'a build of another project' => [new BuildClaimedTask('beta', 7, 1, self::claimedAt())];
        yield 'a build in another slot' => [new BuildClaimedTask('alpha', 7, 2, self::claimedAt())];
        yield 'a build of a task whose number holds this one' => [new BuildClaimedTask('alpha', 17, 1, self::claimedAt())];
        yield 'a release of an earlier claim' => [new ReleaseBuildSlot('alpha', 1, 7, 'the build failed', BuildEnd::Failed, $earlier)];
        yield 'a release of another project' => [new ReleaseBuildSlot('beta', 1, 7, 'The image does not build.')];
    }

    public function testAClaimWithNoBuildAnywhereIsReleasedOnceItsGraceEnds(): void
    {
        $claim = $this->claimed(7, 1);
        $this->clock->sleep(299);
        $this->check();
        $within = $this->queuedReleases();

        $this->clock->sleep(1);
        $this->check();

        self::assertSame([], $within);
        self::assertEquals([$this->releaseOf($claim, ReleaseStrandedClaimsHandler::NOT_BUILT)], $this->queuedReleases());
        self::assertTrue($this->builds()->hasEnded($claim));
    }

    public function testAClaimWhoseBuildRunsKeepsItsSlot(): void
    {
        $claim = $this->stranded(7, 1);
        $building = $this->buildLockOf($claim);
        self::assertTrue($building->acquire(blocking: false));

        $this->check();

        self::assertSame([], $this->queuedReleases());
        self::assertFalse($this->builds()->hasEnded($claim));
    }

    #[DataProvider('messagesThatStillSettleTheClaim')]
    public function testAClaimWithAMessageInTheQueueKeepsItsSlotWhileItWaitsIsDelayedOrIsTaken(object $message): void
    {
        $claim = $this->stranded(7, 1);

        $this->async()->send(new Envelope($message));
        $this->check();
        // Taken and never settled, because that is what a killed worker leaves: its row comes back and is handled then.
        self::assertCount(1, [...$this->async()->get()]);
        $this->check();
        $this->connection()->executeStatement('DELETE FROM messenger_messages');
        $this->async()->send(new Envelope($message, [new DelayStamp(600_000)]));
        $this->check();

        self::assertSame(1, $this->rowsInTheQueue());
        self::assertFalse($this->builds()->hasEnded($claim));
    }

    #[DataProvider('messagesOfOtherClaims')]
    public function testAMessageOfAnotherClaimDoesNotKeepTheSlotHeld(object $message): void
    {
        $claim = $this->stranded(7, 1);
        $this->async()->send(new Envelope($message));

        $this->check();

        self::assertTrue($this->builds()->hasEnded($claim));
        self::assertSame(2, $this->rowsInTheQueue());
    }

    public function testAStrandedClaimGetsNoSecondReleaseWhileItsFirstOneWaits(): void
    {
        $this->stranded(7, 1);

        $this->check();
        $this->check();

        self::assertSame(1, $this->rowsInTheQueue());
    }

    // The queue refused the release and the worker was killed before the listener tried again. The work source is not asked, because the pushed change makes the task look like a rework.
    public function testAnEndedClaimWhoseReleaseWasLostIsReleased(): void
    {
        $claim = $this->stranded(7, 1);
        $this->finished()->markFinished(new BuildClaimedTask('alpha', 7, 1, self::claimedAt()));
        $this->standings[7] = ClaimStanding::NoLongerEligible;

        $this->check();

        self::assertEquals([$this->releaseOf($claim, ReleaseStrandedClaimsHandler::NOT_RELEASED)], $this->queuedReleases());
    }

    #[TestWith([ClaimStanding::NoLongerEligible], 'a rework or a task no longer eligible')]
    #[TestWith([ClaimStanding::Unread], 'a short listing')]
    #[TestWith([ClaimStanding::Released], 'a slot released meanwhile')]
    public function testAClaimTheWorkSourceDoesNotVouchForIsLeftAlone(ClaimStanding $standing): void
    {
        $claim = $this->stranded(7, 1);
        $this->standings[7] = $standing;

        $this->check();

        self::assertSame([], $this->queuedReleases());
        self::assertFalse($this->builds()->hasEnded($claim));
    }

    // Forced order, because a second check doubles the release only between this check's read of the queue and its release.
    public function testAClaimIsReleasedOnceWhenASecondCheckRunsDuringTheFirst(): void
    {
        $this->stranded(7, 1);

        $this->checkWith($this->queueReadFollowedBy($this->check(...)), $this->claims());

        self::assertCount(1, $this->queuedReleases());
    }

    // Forced order, because a late build adds its own release only between this check's read of the queue and its release.
    public function testAClaimIsReleasedOnceWhenALateBuildRunsDuringTheCheck(): void
    {
        $claim = $this->stranded(7, 1);

        $this->checkWith($this->queueReadFollowedBy(fn () => $this->buildToItsEnd($claim)), $this->claims());

        self::assertCount(1, $this->queuedReleases());
    }

    // Forced order, because a release settled after the listing leaves no message for the check to find.
    public function testAClaimReleasedSinceTheCheckListedItGetsNoSecondRelease(): void
    {
        $claim = $this->stranded(7, 1);

        $this->checkWith($this->queuedMessages(), $this->claimsReleasedAfterTheirFirstListing($claim));

        self::assertSame([], $this->queuedReleases());
    }

    public function testAClaimThatEndedIsNotEndedWithASecondRelease(): void
    {
        $claim = $this->claimed(7, 1);
        $released = 0;
        $release = static function () use (&$released): void {
            ++$released;
        };

        $this->builds()->endWith($claim, $release);
        $this->builds()->endWith($claim, $release);

        self::assertSame(1, $released);
    }

    public function testAClaimThatCannotBeCheckedIsLoggedAndTheNextOneIsStillReleased(): void
    {
        $this->stranded(7, 1);
        $next = $this->stranded(8, 2);
        $this->standings[7] = new RuntimeException('The forge did not answer.');

        $this->check();

        self::assertEquals([$this->releaseOf($next, ReleaseStrandedClaimsHandler::NOT_BUILT)], $this->queuedReleases());
        self::assertSame(['error', 'warning'], array_column($this->log->cleanLogs(), 0));
    }

    public function testTheCheckRunsEveryFiveMinutesInTheImagesSchedulerProcess(): void
    {
        $messages = new StrandedClaimsSchedule(new SchedulesAcrossRestarts(new ArrayAdapter()))->getSchedule()->getRecurringMessages();

        self::assertEquals([RecurringMessage::every('5 minutes', new ReleaseStrandedClaims())->getTrigger()], array_map(static fn (RecurringMessage $message): object => $message->getTrigger(), $messages));
        self::assertMatchesRegularExpression('/messenger:consume [^\n]*\bscheduler_stranded_claims\b[^\n]* scheduler_watcher\b/', (string) file_get_contents(dirname(__DIR__, 5).'/docker/entrypoint.sh'));
    }

    protected function setUp(): void
    {
        $this->useTheDoctrineQueue();
        EmptyDatabase::in(self::getContainer());
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $this->async()->setup();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->clock = new MockClock(self::claimedAt());
        $this->log = new BufferingLogger();
    }

    protected function tearDown(): void
    {
        $this->log->cleanLogs();
        $this->restoreTheConfiguredQueue();
        parent::tearDown();
    }

    private static function claimedAt(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-07T10:00:00.123456Z');
    }

    private function claimed(int $task, int $slot): SlotClaim
    {
        $claim = new SlotClaim('alpha', $task, $slot, self::claimedAt());
        $slots = new BuildSlots($this->connection());
        new LaneTasks(self::getContainer()->get(EntityManagerInterface::class))->record('alpha', $task);
        $slots->open($slot);
        self::assertTrue($slots->claim(Branch::of('alpha', $task, BuildClaimedTask::freshBranchOf($task)), $claim));

        return $claim;
    }

    private function check(): void
    {
        $this->checkWith($this->queuedMessages(), $this->claims());
    }

    private function claimsReleasedAfterTheirFirstListing(SlotClaim $released): CurrentBuildClaims
    {
        $claims = self::createStub(CurrentBuildClaims::class);
        $claims->method('held')->willReturnCallback(function () use ($released): array {
            $held = $this->claims()->held();
            new BuildSlots($this->connection())->releaseClaim($released);
            $this->finished()->markFinished(new BuildClaimedTask($released->project, $released->task, $released->slot, $released->claimedAt));

            return $held;
        });

        return $claims;
    }

    /**
     * @return list<object>
     */
    private function queuedReleases(): array
    {
        return array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), array_values([...$this->async()->all()]));
    }

    private function releaseOf(SlotClaim $claim, string $reason): ReleaseBuildSlot
    {
        return new ReleaseBuildSlot($claim->project, $claim->slot, $claim->task, $reason, BuildEnd::NotStarted, $claim->claimedAt);
    }

    private function builds(): EndedClaims
    {
        return new EndedClaims($this->finished(), $this->locks);
    }

    private function stranded(int $task, int $slot): SlotClaim
    {
        $claim = $this->claimed($task, $slot);
        $this->clock->modify('2026-12-07T11:00:00Z');

        return $claim;
    }

    private function buildLockOf(SlotClaim $claim): SharedLockInterface
    {
        return $this->locks->createLock(BuildClaimedTaskHandler::runLockKeyOf(new BuildClaimedTask($claim->project, $claim->task, $claim->slot, $claim->claimedAt)));
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }

    private function rowsInTheQueue(): int
    {
        $rows = $this->connection()->fetchOne('SELECT COUNT(*) FROM messenger_messages');
        self::assertIsNumeric($rows);

        return (int) $rows;
    }

    private function finished(): FinishedClaims
    {
        return new FinishedClaims($this->connection(), $this->clock);
    }

    private function queueReadFollowedBy(Closure $next): QueuedMessages
    {
        $queue = self::createStub(QueuedMessages::class);
        $queue->method('holdOneMentioning')->willReturnCallback(function (string $text, Closure $names) use (&$next): bool {
            $held = $this->queuedMessages()->holdOneMentioning($text, $names);
            [$once, $next] = [$next, null];
            $once?->__invoke();

            return $held;
        });

        return $queue;
    }

    private function claims(): SlotCurrentBuildClaims
    {
        return new SlotCurrentBuildClaims($this->connection());
    }

    private function checkWith(QueuedMessages $queue, CurrentBuildClaims $claims): void
    {
        $standings = self::createStub(HeldClaims::class);
        $standings->method('standingOf')->willReturnCallback(function (SlotClaim $claim): ClaimStanding|DateTimeImmutable {
            $standing = $this->standings[$claim->task] ?? new DateTimeImmutable('2026-11-10T10:00:00Z');

            return $standing instanceof RuntimeException ? throw $standing : $standing;
        });

        new ReleaseStrandedClaimsHandler($claims, new ClaimMessagesInQueue($queue), $this->builds(), $standings, $this->bus(), $this->clock, $this->log)();
    }

    // Gives up on a held lock, because the handler's own build would come back later.
    private function buildToItsEnd(SlotClaim $claim): void
    {
        $lock = $this->buildLockOf($claim);
        if (!$lock->acquire(blocking: false)) {
            return;
        }

        $this->bus()->dispatch(new ReleaseBuildSlot($claim->project, $claim->slot, $claim->task, 'the build pushed', BuildEnd::Pushed, $claim->claimedAt));
        $this->finished()->markFinished(new BuildClaimedTask($claim->project, $claim->task, $claim->slot, $claim->claimedAt));
        $lock->release();
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }
}
