<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Build\Contract\TaskBuildEnd;
use Intakt\Core\Build\Contract\TaskBuildOrder;
use Intakt\Core\Build\Contract\TaskBuilds;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\LaneProject;
use Intakt\Core\Lanes\Domain\PassedOverTask;
use Intakt\Core\Lanes\Domain\PushedTask;
use Intakt\Core\Lanes\Domain\SlotPlace;
use Intakt\Core\Lanes\Domain\SlotTask;
use Intakt\Core\Lanes\Domain\SlotTransition;
use Intakt\Core\Lanes\Infrastructure\BuildSlotStateMachine;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\BuildSlots;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\SlotBuilds;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\WorkflowInterface;

// On the install's own database, because the rule that two slots never hold one branch is the database's unique key, and a resumed slot reads its task from its row.
#[Group('persistence')]
#[CoversClass(FillBuildSlotHandler::class)]
#[CoversClass(FillBuildSlot::class)]
#[CoversClass(BuildSlots::class)]
#[CoversClass(SlotBuilds::class)]
#[CoversClass(BuildSlot::class)]
#[CoversClass(SlotTask::class)]
#[CoversClass(LaneProject::class)]
#[CoversClass(PassedOverTask::class)]
#[CoversClass(PushedTask::class)]
#[UsesClass(SlotPlace::class)]
#[UsesClass(SlotTransition::class)]
#[UsesClass(BuildSlotStateMachine::class)]
#[UsesClass(TaskBuildEnd::class)]
#[UsesClass(TaskBuildOrder::class)]
#[UsesClass(Task::class)]
#[UsesClass(WorkPick::class)]
final class FillBuildSlotHandlerTest extends KernelTestCase
{
    /** @var list<int> */
    private array $ready = [7, 8, 9];

    /** @var list<array{int, int, string, string, string}> */
    private array $built = [];

    /** @var list<int> */
    private array $notStarting = [];

    /** @var array<int, Closure(): void> */
    private array $duringBuildOf = [];

    private ?Closure $duringFirstPick = null;

    /** @var list<int> */
    private array $reworks = [];

    /** @var list<int> */
    private array $unpushed = [];

    private bool $ignoresPassedOver = false;

    private bool $staleReworks = false;

    private LockFactory $locks;

    private string $clones = '';

    public function testTwoSlotsBuildTheFirstTwoTasksOfTheOrderAtOnceEachOnItsOwnBranch(): void
    {
        $this->duringBuildOf[7] = fn () => $this->handler()(new FillBuildSlot(2, $this->lane()));

        $this->handler()(new FillBuildSlot(1, $this->lane()));

        self::assertSame([
            [1, 7, 'intakt/7', 'https://example.test/alpha.git', 'intakt-job/alpha:build'],
            [2, 8, 'intakt/8', 'https://example.test/alpha.git', 'intakt-job/alpha:build'],
        ], $this->built);
    }

    public function testWhileOneSlotBuildsItsRowHoldsTheTaskAsBuilding(): void
    {
        $this->duringBuildOf[7] = fn () => self::assertSame([['number' => 1, 'place' => 'building', 'task' => 7, 'branch' => 'intakt/7']], $this->slotRows());

        $this->handler()(new FillBuildSlot(1, $this->lane()));

        self::assertSame([['number' => 1, 'place' => 'free', 'task' => null, 'branch' => null]], $this->slotRows());
    }

    // The other slot's claim is forced between this slot's read of the held tasks and its own claim, so only the database's unique key can refuse the second claim of the branch.
    public function testASlotWhoseClaimMeetsAnotherSlotsCommittedClaimOnTheSameBranchTakesTheNextTask(): void
    {
        $this->duringFirstPick = function (): void {
            self::assertTrue($this->slots()->take($this->slots()->numbered(1), new SlotTask($this->lane(), 7)));
        };

        $this->handler()(new FillBuildSlot(2, $this->lane()));

        self::assertSame([8], array_column($this->built, 1));
        self::assertSame([
            ['number' => 1, 'place' => 'taken', 'task' => 7, 'branch' => 'intakt/7'],
            ['number' => 2, 'place' => 'free', 'task' => null, 'branch' => null],
        ], $this->slotRows());
    }

    public function testATaskAnotherSlotHoldsIsPassedOverWhenTheWorkSourceIsAsked(): void
    {
        $this->seed(1, 7, SlotTransition::Start);
        $this->duringBuildOf[7] = static fn () => self::fail('the held task was built again');

        $this->handler()(new FillBuildSlot(2, $this->lane()));

        self::assertSame([8], array_column($this->built, 1));
    }

    public function testABuildThatCannotStartReleasesTheSlotWhichTakesTheNextTaskInTheSameFill(): void
    {
        $this->notStarting = [7];
        $logger = new BufferingLogger();

        $this->handlerLoggingTo($logger)(new FillBuildSlot(1, $this->lane()));

        self::assertSame([7, 8], array_column($this->built, 1));
        self::assertSame('Build slot {slot} passed over task #{task} of project {project}: its build could not start: {reason}', $this->firstMessageOf($logger));
    }

    public function testASlotWhoseEveryTaskCannotStartEndsFreeAndQueuesNoNextFill(): void
    {
        $this->notStarting = [7, 8, 9];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        $this->handlerOn($bus)(new FillBuildSlot(1, $this->lane()));

        self::assertSame([7, 8, 9], array_column($this->built, 1));
        self::assertSame([['number' => 1, 'place' => 'free', 'task' => null, 'branch' => null]], $this->slotRows());
    }

    public function testAFinishedBuildQueuesTheNextFillOfItsSlot(): void
    {
        $fill = new FillBuildSlot(1, $this->lane());
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->with($fill)->willReturn(new Envelope($fill));

        $this->handlerOn($bus)($fill);
    }

    public function testASlotWithNoTaskReadyStaysFreeAndQueuesNoNextFill(): void
    {
        $this->ready = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        $this->handlerOn($bus)(new FillBuildSlot(1, $this->lane()));

        self::assertSame([['number' => 1, 'place' => 'free', 'task' => null, 'branch' => null]], $this->slotRows());
    }

    public function testAReworkFirstInTheOrderEndsTheFillWithoutALaterTaskTakingItsPlace(): void
    {
        $this->reworks = [7];
        $logger = new BufferingLogger();

        $this->handlerLoggingTo($logger)(new FillBuildSlot(1, $this->lane()));

        self::assertSame([], $this->built);
        self::assertSame([['number' => 1, 'place' => 'free', 'task' => null, 'branch' => null]], $this->slotRows());
        self::assertStringContainsString('a rework of pull request #{pull}, which the build lane does not build yet, so it takes no later task in its place', $this->firstMessageOf($logger));
    }

    public function testAPushedTaskWhosePullRequestPutsItFirstAsAReworkDoesNotStopTheLane(): void
    {
        $queued = [];
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$queued): Envelope {
            $queued[] = $message;

            return new Envelope($message);
        });
        $handler = $this->handlerOn($bus);

        $handler(new FillBuildSlot(1, $this->lane()));
        $next = array_shift($queued);
        self::assertInstanceOf(FillBuildSlot::class, $next);
        $handler($next);

        self::assertSame([7, 8], array_column($this->built, 1));
        self::assertSame([7, 8], $this->slots()->pushedIn('alpha'));
    }

    // The other slot's build and push of task 7 is forced between this slot's read of the lane's tasks and the work source's answer, because only then does the answer name 7 as a rework this slot did not ask to pass over.
    public function testAReworkOfAPullRequestAnotherSlotOpenedDuringTheIntakeReadIsPassedOverInsteadOfEndingTheFill(): void
    {
        $this->duringFirstPick = fn () => $this->handler()(new FillBuildSlot(1, $this->lane()));

        $this->handler()(new FillBuildSlot(2, $this->lane()));

        self::assertSame([[1, 7], [2, 8]], array_map(static fn (array $built): array => [$built[0], $built[1]], $this->built));
    }

    // The other slot's whole build of task 7 is forced between this slot's read of the passed-over tasks and the work source's answer, which still names 7, so only the check inside the claim can refuse it.
    public function testASlotCannotClaimATaskPassedOverDuringItsIntakeRead(): void
    {
        $this->unpushed = [7, 8];
        $this->duringFirstPick = fn () => $this->handler()(new FillBuildSlot(1, $this->lane()));

        $this->handler()(new FillBuildSlot(2, $this->lane()));

        self::assertSame([[1, 7], [2, 8]], array_map(static fn (array $built): array => [$built[0], $built[1]], $this->built));
        self::assertSame([
            ['number' => 1, 'place' => 'free', 'task' => null, 'branch' => null],
            ['number' => 2, 'place' => 'free', 'task' => null, 'branch' => null],
        ], $this->slotRows());
    }

    // The work source's answer is older than the push, so it still names task 7 as a fresh task.
    public function testASlotCannotClaimATaskAnotherSlotPushedDuringItsIntakeRead(): void
    {
        $this->staleReworks = true;
        $this->duringFirstPick = fn () => $this->handler()(new FillBuildSlot(1, $this->lane()));

        $this->handler()(new FillBuildSlot(2, $this->lane()));

        self::assertSame([[1, 7], [2, 8]], array_map(static fn (array $built): array => [$built[0], $built[1]], $this->built));
    }

    public function testAClaimOfASettledTaskIsRefusedAndLeavesTheSlotFreeWhileAnotherTaskIsClaimed(): void
    {
        $this->seed(1, 7, SlotTransition::Start);
        $this->slots()->finish($this->slots()->numbered(1), new SlotTask($this->lane(), 7), TaskBuildEnd::unpushed('its check failed'));

        self::assertFalse($this->slots()->take($this->slots()->numbered(2), new SlotTask($this->lane(), 7)));
        self::assertSame(['number' => 2, 'place' => 'free', 'task' => null, 'branch' => null], $this->slotRows()[1]);
        self::assertTrue($this->slots()->take($this->slots()->numbered(2), new SlotTask($this->lane(), 8)));
        self::assertSame(['number' => 2, 'place' => 'taken', 'task' => 8, 'branch' => 'intakt/8'], $this->slotRows()[1]);
    }

    public function testAStartedBuildThatEndedWithoutAPushIsNotBuiltAgainByTheSlotsNextFill(): void
    {
        $this->unpushed = [7];
        $queued = [];
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$queued): Envelope {
            $queued[] = $message;

            return new Envelope($message);
        });
        $handler = $this->handlerOn($bus);

        $handler(new FillBuildSlot(1, $this->lane()));
        $next = array_shift($queued);
        self::assertInstanceOf(FillBuildSlot::class, $next);
        $handler($next);

        self::assertSame([7, 8], array_column($this->built, 1));
        self::assertSame([7], $this->slots()->passedOverIn('alpha'));
    }

    public function testAWorkSourceThatAnswersAPassedOverTaskAgainStartsNoBuildOfIt(): void
    {
        $this->unpushed = [7];
        $this->ignoresPassedOver = true;
        $queued = [];
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$queued): Envelope {
            $queued[] = $message;

            return new Envelope($message);
        });
        $handler = $this->handlerOn($bus);
        $handler(new FillBuildSlot(1, $this->lane()));

        for ($fills = 0; $fills < 3 && [] !== $queued; ++$fills) {
            $next = array_shift($queued);
            self::assertInstanceOf(FillBuildSlot::class, $next);
            $handler($next);
        }

        self::assertSame([7], array_column($this->built, 1));
        self::assertSame([], $queued);
    }

    // The queue hands the next fill to another worker at once, played here by running it inside the dispatch, so a fill queued while the lock is held would end at the lock.
    public function testTheNextFillIsQueuedOnlyAfterTheSlotsLockIsReleased(): void
    {
        $handler = null;
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$handler): Envelope {
            self::assertInstanceOf(FillBuildSlotHandler::class, $handler);
            self::assertInstanceOf(FillBuildSlot::class, $message);
            $handler($message);

            return new Envelope($message);
        });
        $handler = $this->handlerOn($bus);

        $handler(new FillBuildSlot(1, $this->lane()));

        self::assertSame([7, 8, 9], array_column($this->built, 1));
    }

    // The row is left as a worker killed in the middle of the build leaves it; the fill names another remote, so only the row can name the one the build uses.
    public function testAFillAfterAKilledWorkerResumesTheBuildingTaskFromItsRowWithoutAskingForWork(): void
    {
        $this->seed(1, 7, SlotTransition::Start);
        $this->duringFirstPick = static fn () => self::fail('the work source was asked although the slot holds a task');

        $this->handler()(new FillBuildSlot(1, new LaneProject('alpha', 'https://example.test/other.git', 'intakt-job/other:build')));

        self::assertSame([[1, 7, 'intakt/7', 'https://example.test/alpha.git', 'intakt-job/alpha:build']], $this->built);
    }

    public function testAFillAfterAWorkerKilledBetweenItsClaimAndItsStartStartsTheTakenTask(): void
    {
        $this->seed(1, 7, null);

        $this->handler()(new FillBuildSlot(1, $this->lane()));

        self::assertSame([7], array_column($this->built, 1));
    }

    public function testResumingOneSlotLeavesTheOtherSlotsRowAsItWas(): void
    {
        $this->seed(1, 7, SlotTransition::Start);
        $this->seed(2, 8, SlotTransition::Start);

        $this->handler()(new FillBuildSlot(1, $this->lane()));

        self::assertSame(['number' => 2, 'place' => 'building', 'task' => 8, 'branch' => 'intakt/8'], $this->slotRows()[1]);
    }

    public function testAFillOfASlotWhoseWorkerIsAliveEndsAtOnceWithoutBuildingOrAskingForWork(): void
    {
        $held = $this->locks->createLock('lanes-build-slot-1', ttl: null);
        self::assertTrue($held->acquire());
        $this->duringFirstPick = static fn () => self::fail('the work source was asked while the slot is held');

        $this->handler()(new FillBuildSlot(1, $this->lane()));

        self::assertSame([], $this->built);
    }

    public function testTheSlotsCloneFolderLeftByAKilledWorkerIsRemovedBeforeTheBuild(): void
    {
        new Filesystem()->dumpFile($this->clones.'/slot-1/left.txt', 'left');
        $this->duringBuildOf[7] = fn () => self::assertDirectoryDoesNotExist($this->clones.'/slot-1');

        $this->handler()(new FillBuildSlot(1, $this->lane()));

        self::assertSame([7], array_column($this->built, 1));
    }

    protected function setUp(): void
    {
        $this->locks = new LockFactory(new InMemoryStore());
        $this->clones = sys_get_temp_dir().'/intakt-lanes-'.bin2hex(random_bytes(4));
        $tool = new SchemaTool($this->manager());
        $tool->dropDatabase();
        $tool->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->clones);
        parent::tearDown();
    }

    private function seed(int $slot, int $task, ?SlotTransition $then): void
    {
        $row = $this->slots()->numbered($slot);
        self::assertTrue($this->slots()->take($row, new SlotTask($this->lane(), $task)));

        if ($then instanceof SlotTransition) {
            $this->slots()->move($row, $then);
        }
    }

    private function handler(): FillBuildSlotHandler
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        return $this->handlerWith($bus, new NullLogger());
    }

    private function handlerOn(MessageBusInterface $bus): FillBuildSlotHandler
    {
        return $this->handlerWith($bus, new NullLogger());
    }

    private function handlerLoggingTo(BufferingLogger $logger): FillBuildSlotHandler
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        return $this->handlerWith($bus, $logger);
    }

    private function handlerWith(MessageBusInterface $bus, NullLogger|BufferingLogger $logger): FillBuildSlotHandler
    {
        return new FillBuildSlotHandler($this->slots(), $this->workSource(), new SlotBuilds($this->builds(), new Filesystem(), $this->clones), $bus, $this->locks, $logger);
    }

    // A plain list stands in for the work source, because the lane takes its order as given and only the passed-over numbers matter here.
    private function workSource(): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(function (string $project, WorkerState $worker, int ...$passedOver): WorkPick {
            $during = $this->duringFirstPick;
            $this->duringFirstPick = null;

            if ($during instanceof Closure) {
                $during();
            }

            return $this->firstReadyBut($this->ignoresPassedOver ? [] : $passedOver);
        });

        return $source;
    }

    /**
     * @param array<int> $passedOver
     */
    private function firstReadyBut(array $passedOver): WorkPick
    {
        // Reworks first, because the work source puts a task with an open pull request before every fresh one.
        $order = [...array_intersect($this->ready, $this->reworks), ...array_diff($this->ready, $this->reworks)];

        foreach (array_diff($order, $passedOver) as $number) {
            return WorkPick::picked(new Task($number, 'Task '.$number, in_array($number, $this->reworks, true) ? 100 + $number : null));
        }

        return WorkPick::nothing(NothingPicked::NoTaskReady);
    }

    private function builds(): TaskBuilds
    {
        $builds = self::createStub(TaskBuilds::class);
        $builds->method('build')->willReturnCallback(function (TaskBuildOrder $order): TaskBuildEnd {
            $this->built[] = [(int) substr($order->directory, strlen($this->clones.'/slot-')), $order->task, $order->branch, $order->remote, $order->image];
            $during = $this->duringBuildOf[$order->task] ?? null;
            unset($this->duringBuildOf[$order->task]);

            if ($during instanceof Closure) {
                $during();
            }

            if (in_array($order->task, $this->notStarting, true)) {
                return TaskBuildEnd::notStarted('task '.$order->task.' cannot start');
            }

            if (in_array($order->task, $this->unpushed, true)) {
                return TaskBuildEnd::unpushed('task '.$order->task.' failed its check');
            }

            // A pushed task has its open pull request, so the work source offers it again, first and as a rework.
            if (!$this->staleReworks) {
                $this->reworks[] = $order->task;
            }

            return TaskBuildEnd::pushed();
        });

        return $builds;
    }

    /**
     * @return list<array{number: int, place: string, task: ?int, branch: ?string}>
     */
    private function slotRows(): array
    {
        $rows = $this->connection()->fetchAllAssociative('SELECT number, place, task, branch FROM lanes_build_slot ORDER BY number');

        return array_map(static fn (array $row): array => [
            'number' => self::whole($row['number']),
            'place' => self::text($row['place']),
            'task' => null === $row['task'] ? null : self::whole($row['task']),
            'branch' => null === $row['branch'] ? null : self::text($row['branch']),
        ], $rows);
    }

    private function firstMessageOf(BufferingLogger $logger): string
    {
        $first = $logger->cleanLogs()[0] ?? null;
        self::assertIsArray($first);

        return self::text($first[1] ?? null);
    }

    private function lane(): LaneProject
    {
        return new LaneProject('alpha', 'https://example.test/alpha.git', 'intakt-job/alpha:build');
    }

    private function slots(): BuildSlots
    {
        $machine = self::getContainer()->get('state_machine.build_slot');
        self::assertInstanceOf(WorkflowInterface::class, $machine);

        return new BuildSlots($this->registry(), $machine);
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }

    private static function whole(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry()->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }

    private function registry(): ManagerRegistry
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);

        return $registry;
    }
}
