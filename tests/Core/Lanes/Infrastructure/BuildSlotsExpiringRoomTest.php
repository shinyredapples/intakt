<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[Group('persistence')]
#[CoversClass(BuildSlots::class)]
final class BuildSlotsExpiringRoomTest extends TestCase
{
    private Connection $connection;

    private BuildSlots $slots;

    public function testOnlyTheProjectsOccupiedSlotsOnExpiringRoomAreCountedForIt(): void
    {
        $this->occupy(1, 'alpha', 7);
        $this->slots->markStartedOnExpiringRoom(1);
        $this->occupy(2, 'alpha', 8);
        $this->occupy(3, 'beta', 9);
        $this->slots->markStartedOnExpiringRoom(3);

        self::assertSame([['1:'.bin2hex('10')], ['3:'.bin2hex('30')], 2], [$this->slots->startedOnExpiringRoomFor('alpha'), $this->slots->startedOnExpiringRoomFor('beta'), $this->slots->startedOnExpiringRoom()]);
    }

    public function testTheSlotsNextBuildIsToldFromTheMarkedOne(): void
    {
        $first = Uuid::v7()->toBinary();
        $next = Uuid::v7()->toBinary();
        $this->connection->executeStatement('DROP TABLE build_slot');
        $this->connection->executeStatement('CREATE TABLE build_slot (number INTEGER PRIMARY KEY, task BLOB, project TEXT, branch TEXT, on_expiring_room BOOLEAN NOT NULL DEFAULT 0, past_review_cap_start BLOB, past_review_cap_older_starts INTEGER, claimed_at INTEGER)');
        $this->connection->insert('build_slot', ['number' => 1, 'task' => $first, 'project' => 'alpha', 'branch' => 'b7', 'on_expiring_room' => 1], ['task' => ParameterType::BINARY]);
        $before = $this->slots->startedOnExpiringRoomFor('alpha');
        $this->connection->executeStatement('UPDATE build_slot SET task = ? WHERE number = 1', [$next], [ParameterType::BINARY]);

        self::assertNotSame($before, $this->slots->startedOnExpiringRoomFor('alpha'));
    }

    public function testTheCountDropsWhenTheBuildIsReleased(): void
    {
        $this->occupy(1, 'alpha', 7);
        $this->slots->markStartedOnExpiringRoom(1);

        $this->slots->release(1, 'alpha', 7);

        self::assertSame([], $this->slots->startedOnExpiringRoomFor('alpha'));
    }

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE build_slot (number INTEGER PRIMARY KEY, task INTEGER, project TEXT, branch TEXT, on_expiring_room BOOLEAN NOT NULL DEFAULT 0, past_review_cap_start BLOB, past_review_cap_older_starts INTEGER, claimed_at INTEGER)');
        $this->connection->executeStatement('CREATE TABLE lane_task (id INTEGER PRIMARY KEY, project TEXT, task INTEGER)');
        $this->slots = new BuildSlots($this->connection);
    }

    private function occupy(int $number, string $project, int $task): void
    {
        $this->slots->open($number);
        $this->connection->insert('lane_task', ['id' => $number * 10, 'project' => $project, 'task' => $task]);
        $this->connection->executeStatement('UPDATE build_slot SET task = ?, project = ?, branch = ? WHERE number = ?', [$number * 10, $project, 'b'.$task, $number]);
    }
}
