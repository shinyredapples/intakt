<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

// Two connections, because one connection never waits for its own lock. The second gives up at once (SQLite) or after a short lock wait, so a refusal is seen instead of a hang.
#[Group('persistence')]
#[CoversClass(BuildSlots::class)]
#[UsesClass(Branch::class)]
#[UsesClass(LaneTaskState::class)]
final class BuildSlotsAdmissionLockTest extends KernelTestCase
{
    // Named here, because DBAL maps PostgreSQL's lock_not_available to no RetryableException of its own.
    private const string LOCK_NOT_AVAILABLE = '55P03';

    private Connection $second;

    // Slots 2 and 3 are claimed, so the two admissions meet only at the admission row on PostgreSQL, MySQL and MariaDB; on SQLite the second claim already meets the first one's write lock.
    public function testASecondAdmissionOnAnotherSlotIsRefusedWhileTheFirstIsOpenAndGoesThroughOnceItCommits(): void
    {
        $this->first()->beginTransaction();
        $this->admit(new BuildSlots($this->first()), 2, 7);

        $refusedWhileOpen = $this->refused(fn () => $this->admitOnTheSecondConnection(3, 8));
        $this->first()->commit();
        $this->admitOnTheSecondConnection(3, 8);

        self::assertTrue($refusedWhileOpen);
        self::assertEquals([7, 8], $this->heldBySlots());
    }

    public function testASecondAdmissionGoesThroughOnceTheFirstIsRolledBack(): void
    {
        $this->first()->beginTransaction();
        $this->admit(new BuildSlots($this->first()), 2, 7);

        $refusedWhileOpen = $this->refused(fn () => $this->admitOnTheSecondConnection(3, 8));
        $this->first()->rollBack();
        $this->admitOnTheSecondConnection(3, 8);

        self::assertTrue($refusedWhileOpen);
        self::assertEquals([8], $this->heldBySlots());
    }

    // Slot 1's own row is the admission row, so its claim of a branch another slot's open admission holds waits for that admission, and loses the branch to the unique index once it commits.
    public function testAClaimOnTheAdmissionSlotWaitsForAnOpenAdmissionOfTheSameBranchAndThenLosesIt(): void
    {
        $this->first()->beginTransaction();
        $this->admit(new BuildSlots($this->first()), 2, 7);

        $refusedWhileOpen = $this->refused(fn () => $this->admitOnTheSecondConnection(BuildSlots::ADMISSION_SLOT, 7));
        $this->first()->commit();
        $lostOnceCommitted = $this->lost(fn () => $this->admitOnTheSecondConnection(BuildSlots::ADMISSION_SLOT, 7));

        self::assertSame([true, true], [$refusedWhileOpen, $lostOnceCommitted]);
        self::assertEquals([7], $this->heldBySlots());
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());

        $slots = new BuildSlots($this->first());
        foreach ([BuildSlots::ADMISSION_SLOT, 2, 3] as $number) {
            $slots->open($number);
        }

        foreach ([7, 8] as $task) {
            $this->first()->insert(
                'lane_task',
                ['id' => Uuid::v7(), 'project' => 'demo', 'task' => $task, 'state' => LaneTaskState::Waiting->value],
                ['id' => UuidType::NAME],
            );
        }

        $this->second = DriverManager::getConnection($this->first()->getParams());
        $this->waitingBriefly($this->second);
    }

    protected function tearDown(): void
    {
        $this->second->close();

        parent::tearDown();
    }

    private function first(): Connection
    {
        return $this->manager()->getConnection();
    }

    // The admission lock comes first, as in the fill (FillBuildSlotLockOrderTest holds the handler to that order), so no claim holds a branch while it waits for the admission row; on SQLite the lock writes nothing and the claim takes the write lock.
    private function admit(BuildSlots $slots, int $slot, int $task): void
    {
        $slots->lockAdmission();
        $slots->claim(Branch::of('demo', $task, null), new SlotClaim('demo', $task, $slot, new DateTimeImmutable('2026-12-09T10:00:00Z')));
    }

    private function lost(Closure $admission): bool
    {
        try {
            $admission();
        } catch (UniqueConstraintViolationException) {
            return true;
        }

        return false;
    }

    private function admitOnTheSecondConnection(int $slot, int $task): void
    {
        $this->second->beginTransaction();
        try {
            $this->admit(new BuildSlots($this->second), $slot, $task);
        } catch (Exception $refused) {
            $this->second->rollBack();

            throw $refused;
        }

        $this->second->commit();
    }

    private function refused(Closure $admission): bool
    {
        try {
            $admission();
        } catch (RetryableException) {
            return true;
        } catch (DriverException $failure) {
            self::assertSame(self::LOCK_NOT_AVAILABLE, $failure->getSQLState(), $failure->getMessage());

            return true;
        }

        return false;
    }

    /**
     * @return list<mixed>
     */
    private function heldBySlots(): array
    {
        return $this->first()->fetchFirstColumn('SELECT l.task FROM build_slot b JOIN lane_task l ON l.id = b.task ORDER BY b.number');
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function waitingBriefly(Connection $connection): void
    {
        $platform = $connection->getDatabasePlatform();
        $connection->executeStatement(match (true) {
            $platform instanceof SQLitePlatform => 'PRAGMA busy_timeout = 0',
            $platform instanceof PostgreSQLPlatform => "SET lock_timeout = '200ms'",
            default => 'SET SESSION innodb_lock_wait_timeout = 1',
        });
    }
}
