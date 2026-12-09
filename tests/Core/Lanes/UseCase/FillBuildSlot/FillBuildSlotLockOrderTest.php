<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Domain\ShareStanding;
use Intakt\Core\Lanes\Domain\WeeklyStarts;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTaskMarkingStore;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\LaneTaskStateMachine;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ClaimedBuildQueue;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\RolledBackClaim;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Stringable;
use Symfony\Component\Clock\MockClock;

// The handler's own statements are recorded on the configured database, because a sequential test cannot force the deadlock that the order prevents: only the order itself shows that no claim waits for the admission row while it holds a branch.
#[Group('persistence')]
#[CoversClass(FillBuildSlotHandler::class)]
#[UsesClass(ClaimedBuildQueue::class)]
#[CoversClass(BuildSlots::class)]
#[UsesClass(LaneTasks::class)]
#[UsesClass(BuildStarts::class)]
#[UsesClass(BuildSlot::class)]
#[UsesClass(Branch::class)]
#[UsesClass(ShareStanding::class)]
#[UsesClass(WeeklyStarts::class)]
#[UsesClass(PassedOverTasks::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(LaneTask::class)]
#[UsesClass(LaneTaskState::class)]
#[UsesClass(LaneTaskTransition::class)]
#[UsesClass(LaneTaskStateMachine::class)]
#[UsesClass(LaneTaskMarkingStore::class)]
#[UsesClass(ReviewCapAdmission::class)]
#[UsesClass(ReviewLaneHeads::class)]
final class FillBuildSlotLockOrderTest extends KernelTestCase
{
    /**
     * @var list<string>
     */
    private array $statements = [];

    // PostgreSQL, MySQL and MariaDB lock the admission row first; SQLite writes no lock, so there the claim opens the transaction and takes the write lock.
    public function testTheClaimTransactionTakesTheAdmissionLockBeforeItClaimsTheSlot(): void
    {
        $connection = $this->recordingConnection();
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturn(WorkPick::picked(new Task(7, 'Task', null, null)));

        $this->handlerOn($connection, $source)(new FillBuildSlot('demo', 2));

        $expected = $connection->getDatabasePlatform() instanceof SQLitePlatform ? ['claim'] : ['lock', 'claim'];
        self::assertSame($expected, array_slice($this->claimTransaction(), 0, count($expected)));
        self::assertEquals([7], $connection->fetchFirstColumn('SELECT l.task FROM build_slot b JOIN lane_task l ON l.id = b.task'));
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
    }

    private function recordingConnection(): Connection
    {
        $recorder = new class(function (string $line): void {
            $this->statements[] = $line;
        }) extends AbstractLogger {
            public function __construct(private readonly Closure $record)
            {
            }

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $sql = $context['sql'] ?? null;
                ($this->record)(is_string($sql) ? $sql : (string) $message);
            }
        };

        return DriverManager::getConnection($this->manager()->getConnection()->getParams(), new Configuration()->setMiddlewares([new Middleware($recorder)]));
    }

    private function handlerOn(Connection $connection, WorkSource $source): FillBuildSlotHandler
    {
        $manager = new EntityManager($connection, $this->manager()->getConfiguration());

        return new FillBuildSlotHandler($source, new BuildSlots($connection), new LaneTasks($manager), new BuildStarts($manager), $manager, self::getContainer()->get('state_machine.lane_task'), 2, ['demo' => 100], new MockClock(), new ReviewCapAdmission(new ReviewLaneHeads($manager), 2, new NullLogger()), HeadsInFlightChecks::off($source, ['demo' => 100]), new ClaimedBuildQueue(new QueuedBuilds($connection)), new RolledBackClaim(self::getContainer()->get(ManagerRegistry::class)), NoHolds::forBuilds());
    }

    // From the transaction's first statement on, because the deadlock depends on what the transaction holds when it first waits, not on what it does later.
    /**
     * @return list<string>
     */
    private function claimTransaction(): array
    {
        $claim = array_find_key($this->statements, $this->isTheClaim(...));
        self::assertIsInt($claim);
        $begin = array_last(array_keys(array_filter(array_slice($this->statements, 0, $claim, true), static fn (string $line): bool => 'Beginning transaction' === $line)));
        self::assertIsInt($begin);

        return array_map(
            fn (string $line): string => match (true) {
                $this->isTheClaim($line) => 'claim',
                str_contains($line, 'FOR UPDATE') => 'lock',
                default => 'other',
            },
            array_slice($this->statements, $begin + 1),
        );
    }

    private function isTheClaim(string $line): bool
    {
        return str_starts_with($line, 'UPDATE build_slot SET task = (SELECT');
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
