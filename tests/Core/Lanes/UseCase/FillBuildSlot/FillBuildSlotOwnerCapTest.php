<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Build\UseCase\ReworkPullRequest\TaskOfChange;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\LedgerOpenPullRequestCounts;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\BuildHolds;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\HeadsInFlightCheck;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\RolledBackClaim;
use Intakt\Core\Review\Contract\HeldPush;
use Intakt\Core\Review\Contract\HeldPushWaits;
use Intakt\Core\Review\Contract\OwnerCapOnBuilds;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\BuildsBeforeTheOwner;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\OwnerPlaces;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Plugin\GitHubForge\Contract\IssueReads;
use Intakt\Plugin\Notifier\Contract\Delivery;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use Intakt\Plugin\Notifier\Infrastructure\LedgerNotices;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Lanes\UnknownExpiringRoom;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\PrioritizedTasks;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Plugin\Notifier\ScriptedNotifier;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// The owner's places scripted except in the one test of the recorded wait, because BuildsBeforeTheOwnerOnSqliteTest covers each kind of record.
#[Group('persistence')]
#[CoversClass(BuildHolds::class)]
#[CoversClass(BuildsBeforeTheOwner::class)]
#[CoversClass(FillBuildSlotHandler::class)]
final class FillBuildSlotOwnerCapTest extends KernelTestCase
{
    private const string WAITS = 'A build that needs the owner waits while the owner\'s places are taken.';

    // The commit that showed the need, by task, for as long as the owner's places are taken.
    /** @var array<int, string> */
    private array $deferred = [];

    private int $limitOfHeadsInFlight = 0;

    private BufferingLogger $log;

    private ScriptedNotifier $phone;

    private LedgerNotices $notices;

    private ?OwnerCapOnBuilds $recordedCap = null;

    // The task's own waiting push is the record that it needs the owner, and the one place is another project's.
    public function testARecordedWaitDefersARealFillUntilAnotherWaitFreesThePlace(): void
    {
        $fixture = new RoundFixture(self::getContainer(), new ConfiguredProjectModes([]));
        $tasks = new PrioritizedTasks();
        $waits = new HeldPushWaits($fixture->ledger());
        $places = new OwnerPlaces($fixture->ledger(), new LockFactory(new InMemoryStore()), $fixture->headsBeforeTheOwner(), $fixture->pushesBeforeTheOwner($tasks), $tasks, $tasks, 1);
        $this->recordedCap = new BuildsBeforeTheOwner($fixture->ledger(), new TaskOfChange($fixture->ledger(), self::createStub(IssueReads::class)), $places);
        $elsewhere = new HeldPush('beta', 90, str_repeat('f', 40));
        $waits->begin($elsewhere);
        $waits->begin(new HeldPush('demo', 7, str_repeat('a', 40)));

        $this->fill($this->fresh(7));
        $waiting = [$this->heldBySlots(), count($this->phone->pushed)];
        $waits->end($elsewhere);
        $this->fill($this->fresh(7));

        self::assertSame([[[], 1], [7]], [$waiting, $this->heldBySlots()]);
    }

    public function testATaskThatNeedsTheOwnerWaitsWithoutASlotAndWithOneNoticeHoweverOftenItIsOffered(): void
    {
        $this->deferred = [7 => 'aaaa'];

        array_map(fn (): null => $this->fill($this->fresh(7)), range(1, 3));

        self::assertSame([[], 0], [$this->heldBySlots(), $this->laneTasks()]);
        self::assertEquals([new Notice(NoticeKind::Owner, 'demo', '#7', 'build waits for a place aaaa', 'The build of task #7 of demo waits: it needs your decision, and your queue is full. It can start once a place frees.')], $this->phone->pushed);
        self::assertSame(array_fill(0, 3, ['info', self::WAITS, ['project' => 'demo', 'task' => 7]]), $this->log->cleanLogs());
    }

    public function testAFailedNoticeIsNotSentAgain(): void
    {
        $this->phone = new ScriptedNotifier(Delivery::failed('scripted', 'the phone is off'));
        $this->notices = new LedgerNotices(new InMemoryLedger(), $this->phone, new LockFactory(new InMemoryStore()), new NullLogger());
        $this->deferred = [7 => 'aaaa'];

        array_map(fn (): null => $this->fill($this->fresh(7)), range(1, 2));

        self::assertCount(1, $this->phone->pushed);
    }

    public function testATaskThatNeedsTheOwnerForAnotherCommitIsANewNotice(): void
    {
        foreach (['aaaa', 'bbbb'] as $commit) {
            $this->deferred = [7 => $commit];
            $this->fill($this->fresh(7));
        }

        self::assertCount(2, $this->phone->pushed);
    }

    public function testTheTaskBehindADeferredOneTakesTheSlot(): void
    {
        $this->deferred = [7 => 'aaaa'];

        $this->fill($this->fresh(7), $this->fresh(8));

        self::assertSame([[8], 1], [$this->heldBySlots(), count($this->phone->pushed)]);
    }

    public function testADeferredUrgentTaskWaitsTooAndLetsNormalWorkStart(): void
    {
        $this->deferred = [7 => 'aaaa'];

        $this->fill(new Task(7, 'Task 7', null, null, TaskPriority::Urgent), $this->fresh(8));

        self::assertSame([8], $this->heldBySlots());
    }

    public function testATasksOwnReworkStartsAtTheCapWithoutANotice(): void
    {
        $this->deferred = [7 => 'aaaa'];

        $this->fill(new Task(7, 'Task 7', 42, 'fix/seven'));

        self::assertSame([[7], []], [$this->heldBySlots(), $this->phone->pushed]);
    }

    public function testADeferredTaskTakesTheSlotOnceAPlaceFrees(): void
    {
        $this->deferred = [7 => 'aaaa'];
        $this->fill($this->fresh(7));
        $waiting = $this->heldBySlots();
        $this->deferred = [];

        $this->fill($this->fresh(7));

        self::assertSame([[], [7]], [$waiting, $this->heldBySlots()]);
    }

    // Because the owner's answer would not start that build either.
    public function testATaskHeldByTheLimitOnHeadsInFlightSendsNoNotice(): void
    {
        $this->deferred = [7 => 'aaaa'];
        $this->limitOfHeadsInFlight = 1;

        $this->fill($this->fresh(7));

        self::assertSame([[], []], [$this->heldBySlots(), $this->phone->pushed]);
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $this->log = new BufferingLogger();
        $this->phone = new ScriptedNotifier();
        $this->notices = new LedgerNotices(new InMemoryLedger(), $this->phone, new LockFactory(new InMemoryStore()), new NullLogger());
    }

    // Emptied, because the logger prints what is left in it when it goes away.
    protected function tearDown(): void
    {
        $this->log->cleanLogs();
        parent::tearDown();
    }

    private function fresh(int $number): Task
    {
        return new Task($number, 'Task '.$number, null, null);
    }

    private function fill(Task ...$tasks): null
    {
        $source = $this->offering(...array_values($tasks));
        $slots = new BuildSlots($this->connection());
        $ledger = new InMemoryLedger();
        $counts = new LedgerOpenPullRequestCounts($ledger, $slots, new NullLogger(), ['demo' => $this->limitOfHeadsInFlight], 1);
        $clock = new MockClock('2026-12-02 10:00:00 UTC');

        new FillBuildSlotHandler(
            $source,
            $slots,
            new LaneTasks($this->manager()),
            new BuildStarts($this->manager()),
            $this->manager(),
            self::getContainer()->get('state_machine.lane_task'),
            1,
            ['demo' => 100],
            $clock,
            new ReviewCapAdmission(new ReviewLaneHeads($this->manager()), 2, new NullLogger()),
            new HeadsInFlightCheck($source, $counts, new NullLogger(), new UnknownExpiringRoom(), $ledger, $slots),
            new QueuedBuilds($this->connection()),
            new RolledBackClaim(self::getContainer()->get(ManagerRegistry::class)),
            new BuildHolds(new DoctrineHolds($this->manager(), $clock), $this->log, $this->recordedCap ?? $this->ownerCap(), $this->notices),
        )(new FillBuildSlot('demo', 1));

        return null;
    }

    private function offering(Task ...$tasks): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('openPullRequestCount')->willReturn(1);
        $source->method('nextWork')->willReturnCallback(static function (string $project, WorkerState $worker, PassedOverTasks $passedOver) use ($tasks): WorkPick {
            $next = array_find($tasks, static fn (Task $task): bool => !$passedOver->contains($task->number));

            return $next instanceof Task ? WorkPick::picked($next) : WorkPick::nothing(NothingPicked::NoTaskReady);
        });

        return $source;
    }

    /**
     * @return list<mixed>
     */
    private function heldBySlots(): array
    {
        return $this->connection()->fetchFirstColumn('SELECT l.task FROM build_slot b JOIN lane_task l ON l.id = b.task ORDER BY b.number');
    }

    private function laneTasks(): int
    {
        return count($this->connection()->fetchFirstColumn('SELECT task FROM lane_task'));
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function ownerCap(): OwnerCapOnBuilds
    {
        $cap = self::createStub(OwnerCapOnBuilds::class);
        $cap->method('commitThatDefers')->willReturnCallback(fn (string $project, int $issue): ?string => $this->deferred[$issue] ?? null);

        return $cap;
    }
}
