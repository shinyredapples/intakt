<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\OccupiedBuildSlots;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

// Two connections, because a claim still open on one is what a deploy's count on the other must not miss; the count gives up at once (SQLite) or after a short lock wait, so a wait is seen instead of a hang.
#[Group('persistence')]
#[CoversClass(OccupiedBuildSlots::class)]
#[UsesClass(BuildSlots::class)]
#[UsesClass(Branch::class)]
#[UsesClass(LaneTaskState::class)]
final class OccupiedBuildSlotsAdmissionLockTest extends KernelTestCase
{
    private const string LOCK_NOT_AVAILABLE = '55P03';

    private Connection $second;

    public function testACountWaitsForAClaimStillOpenInsteadOfMissingIt(): void
    {
        $this->first()->beginTransaction();
        $slots = new BuildSlots($this->first());
        $slots->lockAdmission();
        $slots->claim(2, Branch::of('demo', 7, null), 7);

        $waitedWhileOpen = $this->waited();
        $this->first()->commit();

        self::assertTrue($waitedWhileOpen);
        self::assertSame(1, new OccupiedBuildSlots($this->second)->count());
    }

    public function testACountWithNoClaimOpenAnswersAtOnce(): void
    {
        self::assertSame(0, new OccupiedBuildSlots($this->second)->count());
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $slots = new BuildSlots($this->first());
        foreach ([BuildSlots::ADMISSION_SLOT, 2] as $number) {
            $slots->open($number);
        }

        $this->first()->insert(
            'lane_task',
            ['id' => Uuid::v7(), 'project' => 'demo', 'task' => 7, 'state' => LaneTaskState::Waiting->value],
            ['id' => UuidType::NAME],
        );

        $this->second = DriverManager::getConnection($this->first()->getParams());
        $platform = $this->second->getDatabasePlatform();
        $this->second->executeStatement(match (true) {
            $platform instanceof SQLitePlatform => 'PRAGMA busy_timeout = 0',
            $platform instanceof PostgreSQLPlatform => "SET lock_timeout = '200ms'",
            default => 'SET SESSION innodb_lock_wait_timeout = 1',
        });
    }

    protected function tearDown(): void
    {
        $this->second->close();

        parent::tearDown();
    }

    private function waited(): bool
    {
        try {
            new OccupiedBuildSlots($this->second)->count();
        } catch (RetryableException) {
            return true;
        } catch (DriverException $failure) {
            self::assertSame(self::LOCK_NOT_AVAILABLE, $failure->getSQLState(), $failure->getMessage());

            return true;
        }

        return false;
    }

    private function first(): Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
