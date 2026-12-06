<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Lanes\Domain\Branch;
use PDO;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use PDOException;
use SQLite3;
use SQLite3Exception;
use Throwable;

// Plain statements only, because MySQL and MariaDB refuse an upsert written as ON CONFLICT and an UPDATE that reads its own table in a subquery.
final readonly class BuildSlots
{
    public const int ADMISSION_SLOT = 1;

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
            'UPDATE build_slot SET task = (SELECT l.id FROM lane_task l WHERE l.project = ? AND l.task = ?), project = ?, branch = ?, past_review_cap_claim = NULL WHERE number = ? AND task IS NULL',
            [$branch->project, $task, $branch->project, $branch->name, $number],
            [Types::STRING, Types::INTEGER, Types::STRING, Types::STRING, Types::BIGINT],
        );

        return 1 === $changed;
    }

    // Frees the slot only while it holds this task, so a release delivered again after the slot took its next task leaves that task in place. The task's id is read by the statement itself, so this write can be the first statement of its transaction, as the claim is.
    public function release(int $number, string $project, int $task): bool
    {
        $changed = $this->connection->executeStatement(
            'UPDATE build_slot SET task = NULL, project = NULL, branch = NULL, past_review_cap_claim = NULL WHERE number = ? AND task = (SELECT l.id FROM lane_task l WHERE l.project = ? AND l.task = ?)',
            [$number, $project, $task],
            [Types::BIGINT, Types::STRING, Types::INTEGER],
        );

        return 1 === $changed;
    }

    // Written inside the claim's transaction, so the mark and the claim commit or roll back together. The token is new for each claim and only this release writes it.
    public function markPastTheReviewCap(int $number): void
    {
        $this->connection->executeStatement('UPDATE build_slot SET past_review_cap_claim = ? WHERE number = ?', [Uuid::v7(), $number], [UuidType::NAME, Types::BIGINT]);
    }

    // The release before the mark existed frees and claims a slot without touching the mark (after a rollback of the image), also for the same task again, but every claim of it records a start naming no slot. A start like that for the slot's project, newer than the token, ends the mark, so a mark left behind never holds a later build. Such a start on another slot of the project ends it too, because it cannot say which slot it took: at worst one more urgent build starts past the cap after a rollback, never one held back for ever.
    public function holdABuildPastTheReviewCap(): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM build_slot b WHERE b.task IS NOT NULL AND b.past_review_cap_claim IS NOT NULL'
            .' AND NOT EXISTS (SELECT 1 FROM build_start s WHERE s.project = b.project AND s.slot IS NULL AND s.id > b.past_review_cap_claim)',
        );
    }

    // Slot 1's row is the admission lock, because every claim of any slot must wait for the claim before it to commit its start before it reads the standing. PostgreSQL, MySQL and MariaDB lock the row until the transaction ends. SQLite has no FOR UPDATE (DBAL refuses it, and the ORM's row lock writes none there either) and needs none, because the claim that follows takes the database's write lock as the transaction's first statement.
    public function lockAdmission(): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return;
        }

        $this->connection->createQueryBuilder()
            ->select('number')
            ->from('build_slot')
            ->where('number = '.self::ADMISSION_SLOT)
            ->forUpdate()
            ->fetchOne();
    }

    public function holding(string $project, int $task): ?int
    {
        $number = $this->connection->fetchOne(
            'SELECT b.number FROM build_slot b JOIN lane_task l ON l.id = b.task WHERE l.project = ? AND l.task = ?',
            [$project, $task],
            [Types::STRING, Types::INTEGER],
        );

        return is_numeric($number) ? (int) $number : null;
    }

    // Committed only when the change answers true, so a slot written before its task was read is given back when the task cannot move. The change's own failure is what the caller gets, also when the engine already ended the transaction (InnoDB rolls back a deadlock victim) and refuses the rollback, because the caller retries only on that failure.
    /**
     * @param callable(): bool $change
     */
    public function inOneTransaction(callable $change): bool
    {
        $outer = $this->connection->getTransactionNestingLevel();
        $this->connection->beginTransaction();
        try {
            $changed = $change();
            // Boundary: the slot's transaction, rolled back whatever the change throws, because a change left open would hold the slot.
        } catch (Throwable $failure) {
            $this->rollBackKeepingTheFailure();

            throw $failure;
        }

        if (!$changed) {
            $this->connection->rollBack();

            return false;
        }

        try {
            $this->connection->commit();
        } catch (Exception $refused) {
            $this->rollBackWhatTheRefusedCommitLeftOpen($outer);

            throw $refused;
        }

        return true;
    }

    private function rollBackKeepingTheFailure(): void
    {
        try {
            $this->connection->rollBack();
        } catch (Exception) {
            return;
        }
    }

    // SQLite keeps a transaction open when it refuses its COMMIT as busy, while DBAL already counts it as ended (upstream/dbal-failed-commit-leaves-transaction-open): left open, it would hold the slot and the write lock for every later call on the connection. A failing rollback is not reported, so the caller gets the refused commit it retries on.
    private function rollBackWhatTheRefusedCommitLeftOpen(int $outer): void
    {
        if (0 !== $outer) {
            return;
        }

        $native = $this->connection->getNativeConnection();
        try {
            if ($native instanceof PDO && $native->inTransaction()) {
                $native->rollBack();
            }

            // SQLite3 cannot say whether a transaction is open, so the rollback is tried after a refused commit only.
            if ($native instanceof SQLite3) {
                $native->exec('ROLLBACK');
            }
        } catch (PDOException|SQLite3Exception) {
            return;
        }
    }
}
