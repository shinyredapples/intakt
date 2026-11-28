<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Connection;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

final readonly class BuildSlots
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    // Rows appear on first use, so a changed slot count needs no migration.
    public function open(int $number): void
    {
        $this->connection->executeStatement('INSERT INTO build_slot (number, task) VALUES (?, NULL) ON CONFLICT (number) DO NOTHING', [$number]);
    }

    public function isFree(int $number): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM build_slot WHERE number = ? AND task IS NULL', [$number]);
    }

    // One statement checks the slot and the task together, so of two slots racing for one task exactly one gets a row changed.
    public function claim(int $number, Uuid $task): bool
    {
        $changed = $this->connection->executeStatement(
            'UPDATE build_slot SET task = ? WHERE number = ? AND task IS NULL AND NOT EXISTS (SELECT 1 FROM build_slot AS held WHERE held.task = ?)',
            [$task, $number, $task],
            [UuidType::NAME, 'integer', UuidType::NAME],
        );

        return 1 === $changed;
    }
}
