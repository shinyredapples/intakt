<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\ReleaseBuildSlot;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Domain\FinishedBuildClaim;
use Intakt\Core\Build\UseCase\BuildTask\BuildClaimedTaskHandler;
use Intakt\Core\Build\UseCase\BuildTask\BuildTask;
use Intakt\Core\Build\UseCase\BuildTask\ClaimedBuildStillRunning;
use Intakt\Core\Build\UseCase\BuildTask\ClaimedTaskNotBuilt;
use Intakt\Core\Build\UseCase\BuildTask\ClaimRunLock;
use Intakt\Core\Build\UseCase\BuildTask\EndedClaims;
use Intakt\Core\Build\UseCase\BuildTask\FinishedClaims;
use Intakt\Core\Build\UseCase\BuildTask\ReleaseSlotOfFailedBuild;
use Intakt\Core\Build\UseCase\HandOverTask\NewestBuildStep;
use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Domain\ProjectsWithAShare;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTaskMarkingStore;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\LaneTaskStateMachine;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\Infrastructure\SlotHeldClaims;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\RolledBackClaim;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\QueuedSlotRelease;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlot;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlotHandler;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Build\UseCase\BuildTask\ScriptedBuildTask;
use Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot\HeadsInFlightChecks;
use Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot\NoHolds;
use Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot\QueuedBuilds;
use Intakt\Tests\Core\Watcher\Infrastructure\DeployAdmission;
use Intakt\Tests\Plugin\GitHubWorkSource\Issues;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Throwable;

// From the claim of a real fill, through the build handler, to the next fill, because the build names the claim by the moment its message carries, and only a release that matches the moment the slot stored frees it.
#[Group('persistence')]
#[CoversClass(BuildClaimedTaskHandler::class)]
#[CoversClass(QueuedSlotRelease::class)]
#[CoversClass(ReleaseBuildSlotHandler::class)]
#[CoversClass(ReleaseSlotOfFailedBuild::class)]
#[UsesClass(BuildClaimedTask::class)]
#[UsesClass(BuildTask::class)]
#[UsesClass(ClaimedBuildStillRunning::class)]
#[UsesClass(ClaimedTaskNotBuilt::class)]
#[UsesClass(ClaimRunLock::class)]
#[UsesClass(EndedClaims::class)]
#[UsesClass(FinishedBuildClaim::class)]
#[UsesClass(FinishedClaims::class)]
#[UsesClass(NewestBuildStep::class)]
#[UsesClass(PassedOverTasks::class)]
#[UsesClass(ReleaseBuildSlot::class)]
#[UsesClass(SlotClaim::class)]
#[UsesClass(SlotHeldClaims::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(FillBuildSlotHandler::class)]
#[UsesClass(BuildSlots::class)]
#[UsesClass(LaneTasks::class)]
#[UsesClass(LaneTask::class)]
#[UsesClass(BuildSlot::class)]
#[UsesClass(Branch::class)]
#[UsesClass(LaneTaskState::class)]
#[UsesClass(LaneTaskTransition::class)]
#[UsesClass(LaneTaskStateMachine::class)]
#[UsesClass(LaneTaskMarkingStore::class)]
#[UsesClass(ReviewCapAdmission::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(ProjectsWithAShare::class)]
final class EndedBuildFreesItsSlotOnSqliteTest extends KernelTestCase
{
    use ScriptedBuildTask;

    private QueuedBuilds $queue;

    private MockClock $clock;

    #[TestWith([BuildEnd::Pushed, 'pushed'])]
    #[TestWith([BuildEnd::Failed, 'failed'])]
    #[TestWith([BuildEnd::Asked, 'parked'])]
    #[TestWith([BuildEnd::NotStarted, 'parked'])]
    public function testABuildThatEndedMovesItsTaskOnAndItsSlotTakesTheNextTask(BuildEnd $end, string $place): void
    {
        $this->scriptABuildThatEnds($end);
        $build = $this->buildOfTheFirstTask();

        // True for a refused push alone, because it also fails the message for good, after its release was queued.
        self::assertSame(BuildEnd::NotStarted === $end, $this->stoppedBy($build) instanceof ClaimedTaskNotBuilt);
        $this->workTheQueue();

        self::assertSame([7 => $place, 8 => 'building'], $this->places());
        self::assertSame([1 => 8], $this->heldBySlots());
    }

    public function testABuildMessageThatFailedForGoodParksItsTaskAndItsSlotTakesTheNextTask(): void
    {
        $build = $this->buildOfTheFirstTask();

        $this->failForGood($build, new RuntimeException('The ledger is locked.'));
        $this->workTheQueue();

        self::assertSame([7 => 'parked', 8 => 'building'], $this->places());
        self::assertSame([1 => 8], $this->heldBySlots());
    }

    public function testABuildThatCrashedWithItsReleaseNotQueuedFailsItsTaskAndItsSlotTakesTheNextTask(): void
    {
        $build = $this->buildOfTheFirstTask();
        $crash = ClaimedTaskNotBuilt::stopped($build, new RuntimeException('The disk is full.'))->withItsSlotKept(BuildEnd::Failed, new RuntimeException('The queue is locked.'));

        $this->failForGood($build, $crash);
        $this->workTheQueue();

        self::assertSame([7 => 'failed', 8 => 'building'], $this->places());
        self::assertSame([1 => 8], $this->heldBySlots());
    }

    // Forced order through the build's lock, because a killed worker runs no code of its own: its lock goes free, and only the copy of its message that comes back can end the build.
    public function testABuildWhoseWorkerDiedIsEndedByTheCopyThatComesBackAndItsSlotTakesTheNextTask(): void
    {
        $build = $this->buildOfTheFirstTask();
        $dying = $this->locks->createLock(BuildClaimedTaskHandler::runLockKeyOf($build), ttl: null);
        self::assertTrue($dying->acquire());
        self::assertTrue($this->comesBackLater($build));
        $dying->release();
        self::assertSame([1 => 7], $this->heldBySlots());

        self::assertNull($this->stoppedBy($build));
        $this->workTheQueue();

        self::assertCount(1, $this->clonedInto);
        self::assertSame([7 => 'pushed', 8 => 'building'], $this->places());
        self::assertSame([1 => 8], $this->heldBySlots());
        self::assertSame([['alpha', 7, 1], ['alpha', 8, 1]], $this->queue->claims());
    }

    protected function setUp(): void
    {
        $this->prepareBuildParts();
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->queue = new QueuedBuilds($this->connection());
        // With microseconds, because the slot stores its claim to the microsecond and a rounded moment would free nothing.
        $this->clock = new MockClock('2026-12-07T10:00:00.123456Z');
    }

    protected function tearDown(): void
    {
        $this->removeBuildParts();
        parent::tearDown();
    }

    private function scriptABuildThatEnds(BuildEnd $end): void
    {
        match ($end) {
            BuildEnd::Pushed => null,
            BuildEnd::Failed => $this->cloneFails = true,
            BuildEnd::Asked => $this->issue = Issues::task(7, ['intakt', 'bug']),
            BuildEnd::NotStarted => $this->remoteCheckedAgainst = 'acme/beta',
        };
    }

    private function buildOfTheFirstTask(): BuildClaimedTask
    {
        $this->fill(new FillBuildSlot('alpha', 1));

        self::assertSame([1 => 7], $this->heldBySlots());
        self::assertCount(1, $this->queue->messages);
        // Later than the claim, so a release that names the current moment in place of the claim's frees nothing.
        $this->clock->sleep(3600);

        return $this->queue->messages[0];
    }

    private function fill(FillBuildSlot $fill): void
    {
        $source = $this->workSource();

        new FillBuildSlotHandler($source, $this->slots(), $this->tasks(), new BuildStarts($this->manager()), $this->manager(), self::getContainer()->get('state_machine.lane_task'), 1, ['alpha' => 100], $this->clock, new ReviewCapAdmission(new ReviewLaneHeads($this->manager()), 2, new NullLogger()), HeadsInFlightChecks::off($source, ['alpha' => 100]), $this->queue, new RolledBackClaim(self::getContainer()->get(ManagerRegistry::class)), NoHolds::forBuilds())($fill);
    }

    private function workSource(): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project, WorkerState $worker, PassedOverTasks $passedOver): WorkPick {
            $next = array_find([new Task(7, 'Task 7', null, null), new Task(8, 'Task 8', null, null)], static fn (Task $task): bool => !$passedOver->contains($task->number));

            return $next instanceof Task ? WorkPick::picked($next) : WorkPick::nothing(NothingPicked::NoTaskReady);
        });
        // The revision Issues::task() reads, so the build handler finds the claim still vouched for.
        $source->method('stillLists')->willReturn(new DateTimeImmutable('2026-11-10T10:00:00Z'));

        return $source;
    }

    private function stoppedBy(BuildClaimedTask $build): ?ClaimedTaskNotBuilt
    {
        try {
            $this->handler()($build);
        } catch (ClaimedTaskNotBuilt $stopped) {
            return $stopped;
        }

        return null;
    }

    private function handler(): BuildClaimedTaskHandler
    {
        $repositories = self::createStub(ConfiguredRepositories::class);
        $repositories->method('nameOf')->willReturn('acme/alpha');
        $ledger = new InMemoryLedger();

        return new BuildClaimedTaskHandler($this->buildTask($ledger), $repositories, ['alpha' => 'intakt-job/alpha:review'], $this->folder.'/builds', $this->locks, new NullLogger(), new SlotHeldClaims($this->slots(), $this->workSource()), new FinishedClaims($this->connection(), $this->clock), new NewestBuildStep($ledger), new ClaimRunLock($this->locks), new QueuedSlotRelease($this->queue), new DeployAdmission());
    }

    private function comesBackLater(BuildClaimedTask $build): bool
    {
        try {
            $this->handler()($build);
        } catch (ClaimedBuildStillRunning) {
            return true;
        }

        return false;
    }

    // Handled after the send returned, as a worker does, because the listener queues inside its own transaction.
    private function workTheQueue(): void
    {
        while (null !== $message = array_shift($this->queue->releases)) {
            match (true) {
                $message instanceof ReleaseBuildSlot => $this->release($message),
                $message instanceof FillBuildSlot => $this->fill($message),
            };
        }
    }

    private function release(ReleaseBuildSlot $release): void
    {
        new ReleaseBuildSlotHandler($this->slots(), $this->tasks(), $this->manager(), self::getContainer()->get('state_machine.lane_task'), $this->queue, ['alpha' => 100])($release);
    }

    /**
     * @return array<int, string>
     */
    private function places(): array
    {
        $places = [];
        foreach ($this->connection()->fetchAllKeyValue('SELECT task, state FROM lane_task ORDER BY task') as $task => $place) {
            self::assertIsString($place);
            $places[(int) $task] = $place;
        }

        return $places;
    }

    /**
     * @return array<int, int>
     */
    private function heldBySlots(): array
    {
        $held = [];
        foreach ($this->connection()->fetchAllKeyValue('SELECT b.number, l.task FROM build_slot b JOIN lane_task l ON l.id = b.task ORDER BY b.number') as $slot => $task) {
            self::assertIsNumeric($task);
            $held[(int) $slot] = (int) $task;
        }

        return $held;
    }

    private function failForGood(BuildClaimedTask $build, Throwable $failure): void
    {
        $listener = new ReleaseSlotOfFailedBuild(new QueuedSlotRelease($this->queue), new EndedClaims(new FinishedClaims($this->connection(), $this->clock), $this->locks), new NullLogger());

        $listener(new WorkerMessageFailedEvent(new Envelope($build), 'async', $failure));
    }

    private function slots(): BuildSlots
    {
        return new BuildSlots($this->connection());
    }

    private function tasks(): LaneTasks
    {
        return new LaneTasks($this->manager());
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }
}
