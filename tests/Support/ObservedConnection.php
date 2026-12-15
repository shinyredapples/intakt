<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

// An SQLite connection that records how it reads the ledger and where a transaction begins, and can name another engine's platform, so a test sees the statements a reader sends without that engine.
final class ObservedConnection extends Connection
{
    /**
     * @var list<string>
     */
    public array $statements = [];

    /**
     * @var list<list<string>>
     */
    public array $ledgerPlans = [];

    public ?AbstractPlatform $namedPlatform = null;

    public function getDatabasePlatform(): AbstractPlatform
    {
        return $this->namedPlatform ?? parent::getDatabasePlatform();
    }

    public function beginTransaction(): void
    {
        $this->statements[] = 'BEGIN';
        parent::beginTransaction();
    }

    // Recorded and not run, because SQLite has no isolation levels to set.
    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        if (str_starts_with($sql, 'SET TRANSACTION')) {
            $this->statements[] = $sql;

            return 0;
        }

        return parent::executeStatement($sql, $params, $types);
    }

    public function fetchNumeric(string $query, array $params = [], array $types = []): array|false
    {
        $this->planOf($query, $params, $types);

        return parent::fetchNumeric($query, $params, $types);
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        $this->planOf($query, $params, $types);

        return parent::fetchOne($query, $params, $types);
    }

    // SQLite's program for the statement, explained on the real platform, so a test can tell a read that steps through every row of the ledger from one that seeks.
    /**
     * @param array<int<0, max>|string, mixed>                                        $params
     * @param array<int<0, max>|string, ArrayParameterType|ParameterType|Type|string> $types
     */
    private function planOf(string $query, array $params, array $types): void
    {
        if (str_contains($query, 'ledger_event')) {
            $this->ledgerPlans[] = array_map(static fn (mixed $opcode): string => is_string($opcode) ? $opcode : '', array_column(parent::fetchAllAssociative('EXPLAIN '.$query, $params, $types), 'opcode'));
        }
    }
}
