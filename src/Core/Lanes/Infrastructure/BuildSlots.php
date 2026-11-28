<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Lanes\Domain\Branch;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

// Plain statements only, because MySQL and MariaDB refuse an upsert written as ON CONFLICT and an UPDATE that reads its own table in a subquery.
final readonly class BuildSlots
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    // Rows appear on first use, so a changed slot count needs no migration; a duplicate means another worker opened the slot first, which is what was wanted.
    public function open(int $number): void
    {
        if (false !== $this->connection->fetchOne('SELECT 1 FROM build_slot WHERE number = ?', [$number])) {
            return;
        }

        try {
            $this->connection->insert('build_slot', ['number' => $number], ['number' => Types::SMALLINT]);
        } catch (UniqueConstraintViolationException) {
            return;
        }
    }

    public function isFree(int $number): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM build_slot WHERE number = ? AND task IS NULL', [$number]);
    }

    // False when the slot is busy. A task or branch another slot holds throws UniqueConstraintViolationException from the unique indexes, because only they hold for two transactions that both read the slots before either wrote, on every engine and isolation level.
    public function claim(int $number, Uuid $task, Branch $branch): bool
    {
        $changed = $this->connection->executeStatement(
            'UPDATE build_slot SET task = ?, project = ?, branch = ? WHERE number = ? AND task IS NULL',
            [$task, $branch->project, $branch->name, $number],
            [UuidType::NAME, Types::STRING, Types::STRING, Types::SMALLINT],
        );

        return 1 === $changed;
    }
}
