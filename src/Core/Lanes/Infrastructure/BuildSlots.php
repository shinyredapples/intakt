<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Lanes\Domain\Branch;
use PDO;
use SQLite3;
use SQLite3Exception;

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
            $this->connection->insert('build_slot', ['number' => $number], ['number' => Types::BIGINT]);
        } catch (UniqueConstraintViolationException) {
            return;
        }
    }

    public function isFree(int $number): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM build_slot WHERE number = ? AND task IS NULL', [$number]);
    }

    // False when the slot is busy. A task or branch another slot holds throws UniqueConstraintViolationException from the unique indexes, which the handler catches as a lost claim, because only they hold for two transactions that both read the slots before either wrote, on every engine and isolation level. The task's id is read by the statement itself, so this write can be the first statement of its transaction.
    public function claim(int $number, Branch $branch, int $task): bool
    {
        $changed = $this->connection->executeStatement(
            'UPDATE build_slot SET task = (SELECT l.id FROM lane_task l WHERE l.project = ? AND l.task = ?), project = ?, branch = ? WHERE number = ? AND task IS NULL',
            [$branch->project, $task, $branch->project, $branch->name, $number],
            [Types::STRING, Types::INTEGER, Types::STRING, Types::STRING, Types::BIGINT],
        );

        return 1 === $changed;
    }

    // Committed only when the claim answers true; a level still open afterwards (the claim answered false or failed) is rolled back, so a slot written before its task was read is given back when the task cannot start.
    /**
     * @param callable(): bool $claim
     */
    public function inOneTransaction(callable $claim): bool
    {
        $outer = $this->connection->getTransactionNestingLevel();
        $this->connection->beginTransaction();
        try {
            return $claim() && $this->committed();
        } finally {
            $this->leaveNothingOpenAbove($outer);
        }
    }

    private function committed(): true
    {
        $this->connection->commit();

        return true;
    }

    // SQLite keeps a transaction open when it refuses its COMMIT as busy, while DBAL already counts it as ended: left open, it would hold the slot and the write lock for every later call on the connection.
    private function leaveNothingOpenAbove(int $outer): void
    {
        if ($this->connection->getTransactionNestingLevel() > $outer) {
            $this->connection->rollBack();

            return;
        }

        if (0 !== $outer) {
            return;
        }

        $native = $this->connection->getNativeConnection();
        if ($native instanceof PDO && $native->inTransaction()) {
            $native->rollBack();
        }

        if ($native instanceof SQLite3) {
            $this->rollBackNative($native);
        }
    }

    // SQLite3 cannot say whether a transaction is open, so the rollback is tried and only its "no transaction is active" refusal is expected.
    private function rollBackNative(SQLite3 $native): void
    {
        try {
            $native->exec('ROLLBACK');
        } catch (SQLite3Exception $refusal) {
            if (!str_contains($refusal->getMessage(), 'no transaction is active')) {
                throw $refusal;
            }
        }
    }
}
