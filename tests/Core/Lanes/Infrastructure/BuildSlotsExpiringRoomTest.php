<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BuildSlots::class)]
final class BuildSlotsExpiringRoomTest extends TestCase
{
    private Connection $connection;

    private BuildSlots $slots;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE build_slot (number INTEGER PRIMARY KEY, task INTEGER, project TEXT, branch TEXT, on_expiring_room BOOLEAN NOT NULL DEFAULT 0)');
        $this->connection->executeStatement('CREATE TABLE lane_task (id INTEGER PRIMARY KEY, project TEXT, task INTEGER)');
        $this->slots = new BuildSlots($this->connection);
    }

    public function testOnlyTheProjectsOccupiedSlotsOnExpiringRoomAreCountedForIt(): void
    {
        $this->occupy(1, 'alpha', 7, true);
        $this->occupy(2, 'alpha', 8, false);
        $this->occupy(3, 'beta', 9, true);

        self::assertSame([1, 1, 2], [$this->slots->startedOnExpiringRoomFor('alpha'), $this->slots->startedOnExpiringRoomFor('beta'), $this->slots->startedOnExpiringRoom()]);
    }

    public function testTheCountDropsWhenTheBuildIsReleased(): void
    {
        $this->occupy(1, 'alpha', 7, true);

        $this->slots->release(1, 'alpha', 7);

        self::assertSame(0, $this->slots->startedOnExpiringRoomFor('alpha'));
    }

    private function occupy(int $number, string $project, int $task, bool $onExpiringRoom): void
    {
        $this->slots->open($number);
        $this->connection->insert('lane_task', ['id' => $number * 10, 'project' => $project, 'task' => $task]);
        $this->connection->executeStatement('UPDATE build_slot SET task = ?, project = ?, branch = ? WHERE number = ?', [$number * 10, $project, 'b'.$task, $number]);
        if ($onExpiringRoom) {
            $this->slots->markStartedOnExpiringRoom($number);
        }
    }
}
