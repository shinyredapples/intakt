<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\ReleaseStrandedClaims;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Domain\FinishedBuildClaim;
use Intakt\Core\Build\UseCase\BuildTask\BuildClaimedTaskHandler;
use Intakt\Core\Build\UseCase\BuildTask\ClaimRunLock;
use Intakt\Core\Build\UseCase\BuildTask\EndedClaims;
use Intakt\Core\Build\UseCase\BuildTask\FinishedClaims;
use Intakt\Core\Build\UseCase\HandOverTask\NewestBuildStep;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\ProjectsWithAShare;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTaskMarkingStore;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\LaneTaskStateMachine;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\Infrastructure\SlotCurrentBuildClaims;
use Intakt\Core\Lanes\Infrastructure\SlotHeldClaims;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ClaimedBuildQueue;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\RolledBackClaim;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\QueuedSlotRelease;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlot;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\ReleaseStrandedClaims\ClaimMessagesInQueue;
use Intakt\Core\Lanes\UseCase\ReleaseStrandedClaims\ReleaseStrandedClaimsHandler;
use Intakt\Core\Platform\Infrastructure\AsyncQueuedMessages;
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
use Intakt\Tests\Core\Platform\DoctrineAsyncQueue;
use Intakt\Tests\Core\Watcher\Infrastructure\DeployAdmission;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;

// Forced order: the claim of a real fill commits, the transport refuses its build and its release, so nothing is left that would free the slot. The recovery and what follows it go through the real Doctrine queue, because the check reads its rows.
#[Group('persistence')]
#[CoversClass(ReleaseStrandedClaimsHandler::class)]
#[CoversClass(ClaimedBuildQueue::class)]
#[UsesClass(ClaimMessagesInQueue::class)]
#[UsesClass(AsyncQueuedMessages::class)]
#[UsesClass(BuildClaimedTask::class)]
#[UsesClass(BuildClaimedTaskHandler::class)]
#[UsesClass(ClaimRunLock::class)]
#[UsesClass(EndedClaims::class)]
#[UsesClass(FinishedClaims::class)]
#[UsesClass(FinishedBuildClaim::class)]
#[UsesClass(NewestBuildStep::class)]
#[UsesClass(SlotClaim::class)]
#[UsesClass(SlotHeldClaims::class)]
#[UsesClass(SlotCurrentBuildClaims::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(FillBuildSlotHandler::class)]
#[UsesClass(ReleaseBuildSlot::class)]
#[UsesClass(ReleaseBuildSlotHandler::class)]
#[UsesClass(QueuedSlotRelease::class)]
#[UsesClass(BuildSlots::class)]
#[UsesClass(LaneTasks::class)]
#[UsesClass(LaneTask::class)]
#[UsesClass(LaneTaskStateMachine::class)]
#[UsesClass(LaneTaskMarkingStore::class)]
#[UsesClass(Branch::class)]
#[UsesClass(PassedOverTasks::class)]
#[UsesClass(ProjectsWithAShare::class)]
final class StrandedClaimFreesItsSlotOnSqliteTest extends KernelTestCase
{
    use DoctrineAsyncQueue;
    use ScriptedBuildTask;

    private MockClock $clock;

    public function testAClaimCommittedWithNothingQueuedIsReleasedAndTheNextFillQueuesOneBuild(): void
    {
        $this->strandTheFirstTask();

        $this->checkForStrandedClaims();
        $builds = $this->workTheQueue();

        self::assertSame([7 => 'parked', 8 => 'building'], $this->places());
        self::assertSame(ReleaseStrandedClaimsHandler::NOT_BUILT, $this->manager()->getRepository(LaneTask::class)->findOneBy(['project' => 'alpha', 'task' => 7])?->whyItWaits());
        self::assertSame([[8, 1]], $builds);
        self::assertSame([[8, 1]], $this->heldClaims());
    }

    // Before the release is handled, because the slot still holds the claim then and only the ended mark stops the build.
    public function testABuildMessageThatArrivesAfterTheRecoveryBuildsNothing(): void
    {
        $this->strandTheFirstTask();
        $claim = new SlotCurrentBuildClaims($this->connection())->held()[0];
        $this->checkForStrandedClaims();
        $ledger = new InMemoryLedger();

        $this->buildHandler($ledger)(new BuildClaimedTask($claim->project, $claim->task, $claim->slot, $claim->claimedAt));

        self::assertNull(new NewestBuildStep($ledger)->of('alpha', 7));
        self::assertSame([[7, 1]], $this->heldClaims());
    }

    protected function setUp(): void
    {
        $this->useTheDoctrineQueue();
        $this->prepareBuildParts();
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->async()->setup();
        $this->clock = new MockClock('2026-12-07T10:00:00.123456Z');
    }

    protected function tearDown(): void
    {
        $this->removeBuildParts();
        $this->restoreTheConfiguredQueue();
        parent::tearDown();
    }

    private function strandTheFirstTask(): void
    {
        $refusing = self::createStub(MessageBusInterface::class);
        $refusing->method('dispatch')->willThrowException(new TransportException('The transport refused the send.'));

        try {
            $this->fill(new FillBuildSlot('alpha', 1), $refusing);
            self::fail('The transport took the build.');
        } catch (TransportException) {
            self::assertSame([[7, 1]], $this->heldClaims());
            self::assertSame([], [...$this->async()->all()]);
        }

        $this->clock->sleep(300);
    }

    private function checkForStrandedClaims(): void
    {
        new ReleaseStrandedClaimsHandler(new SlotCurrentBuildClaims($this->connection()), new ClaimMessagesInQueue($this->queuedMessages()), new EndedClaims($this->finished(), $this->locks), $this->standings(), $this->bus(), $this->clock, new NullLogger())();
    }

    /**
     * @return list<array{int, int}>
     */
    private function workTheQueue(): array
    {
        $builds = [];

        while ([] !== $taken = [...$this->async()->get()]) {
            foreach ($taken as $envelope) {
                $builds = [...$builds, ...$this->buildsAfterHandling($envelope->getMessage())];
                $this->async()->ack($envelope);
            }
        }

        return $builds;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function places(): array
    {
        return $this->connection()->fetchAllKeyValue('SELECT task, state FROM lane_task ORDER BY task');
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return list<array{int, int}>
     */
    private function heldClaims(): array
    {
        return array_map(static fn (SlotClaim $claim): array => [$claim->task, $claim->slot], new SlotCurrentBuildClaims($this->connection())->held());
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }

    private function buildHandler(InMemoryLedger $ledger): BuildClaimedTaskHandler
    {
        $repositories = self::createStub(ConfiguredRepositories::class);
        $repositories->method('nameOf')->willReturn('acme/alpha');

        return new BuildClaimedTaskHandler($this->buildTask($ledger), $repositories, ['alpha' => 'intakt-job/alpha:review'], $this->folder.'/builds', $this->locks, new NullLogger(), $this->standings(), $this->finished(), new NewestBuildStep($ledger), new ClaimRunLock($this->locks), new QueuedSlotRelease($this->bus()), new DeployAdmission());
    }

    private function fill(FillBuildSlot $fill, MessageBusInterface $bus): void
    {
        $source = $this->workSource();

        new FillBuildSlotHandler($source, $this->slots(), $this->tasks(), new BuildStarts($this->manager()), $this->manager(), self::getContainer()->get('state_machine.lane_task'), 1, ['alpha' => 100], $this->clock, new ReviewCapAdmission(new ReviewLaneHeads($this->manager()), 2, new NullLogger()), HeadsInFlightChecks::off($source, ['alpha' => 100]), $bus, new RolledBackClaim(self::getContainer()->get(ManagerRegistry::class)), NoHolds::forBuilds())($fill);
    }

    private function finished(): FinishedClaims
    {
        return new FinishedClaims($this->connection(), $this->clock);
    }

    private function standings(): SlotHeldClaims
    {
        return new SlotHeldClaims($this->slots(), $this->workSource());
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }

    // A build is only noted, because the test asks how many a worker would run.
    /**
     * @return list<array{int, int}>
     */
    private function buildsAfterHandling(object $message): array
    {
        if ($message instanceof BuildClaimedTask) {
            return [[$message->issue, $message->slot]];
        }

        match (true) {
            $message instanceof ReleaseBuildSlot => $this->release($message),
            $message instanceof FillBuildSlot => $this->fill($message, $this->bus()),
            default => self::fail('A message this order does not queue is in the queue.'),
        };

        return [];
    }

    private function workSource(): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project, WorkerState $worker, PassedOverTasks $passedOver): WorkPick {
            $next = array_find([new Task(7, 'Task 7', null, null), new Task(8, 'Task 8', null, null)], static fn (Task $task): bool => !$passedOver->contains($task->number));

            return $next instanceof Task ? WorkPick::picked($next) : WorkPick::nothing(NothingPicked::NoTaskReady);
        });
        $source->method('stillLists')->willReturn(new DateTimeImmutable('2026-11-10T10:00:00Z'));

        return $source;
    }

    private function slots(): BuildSlots
    {
        return new BuildSlots($this->connection());
    }

    private function tasks(): LaneTasks
    {
        return new LaneTasks($this->manager());
    }

    private function release(ReleaseBuildSlot $release): void
    {
        new ReleaseBuildSlotHandler($this->slots(), $this->tasks(), $this->manager(), self::getContainer()->get('state_machine.lane_task'), $this->bus(), ['alpha' => 100])($release);
    }
}
