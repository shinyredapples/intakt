<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\Exception\NotSupported;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\Domain\Branch;
use PDO;
use PDOException;
use SQLite3;
use SQLite3Exception;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Throwable;
use UnexpectedValueException;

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
    public function claim(Branch $branch, SlotClaim $claim): bool
    {
        $changed = $this->connection->executeStatement(
            'UPDATE build_slot SET task = (SELECT l.id FROM lane_task l WHERE l.project = ? AND l.task = ?), project = ?, branch = ?, on_expiring_room = ?, past_review_cap_start = NULL, past_review_cap_older_starts = NULL, claimed_at = ? WHERE number = ? AND task IS NULL',
            [$branch->project, $claim->task, $branch->project, $branch->name, false, $this->microsecondsOf($claim), $claim->slot],
            [Types::STRING, Types::INTEGER, Types::STRING, Types::STRING, Types::BOOLEAN, Types::BIGINT, Types::BIGINT],
        );

        return 1 === $changed;
    }

    // Written in the claim's transaction, so a claim rolled back leaves no mark, and the mark goes with the task when the slot is released.
    public function markStartedOnExpiringRoom(int $number): void
    {
        $this->connection->executeStatement('UPDATE build_slot SET on_expiring_room = ? WHERE number = ?', [true, $number], [Types::BOOLEAN, Types::BIGINT]);
    }

    // Counted over every slot, whatever project it builds for, because the expiring room is the pool's.
    public function startedOnExpiringRoom(): int
    {
        $started = $this->connection->fetchOne('SELECT COUNT(*) FROM build_slot WHERE on_expiring_room = ? AND task IS NOT NULL', [true], [Types::BOOLEAN]);

        return is_numeric($started) ? (int) $started : 0;
    }

    // Each marked build of one project as its slot and task, because the project page tells of the lift its own builds took, a build that has ended leaves no mark, and two reads must tell the same build from a slot's next one.
    /**
     * @return list<string>
     */
    public function startedOnExpiringRoomFor(string $project): array
    {
        $marked = $this->connection->fetchAllAssociative('SELECT number, task FROM build_slot WHERE on_expiring_room = ? AND task IS NOT NULL AND project = ? ORDER BY number', [true, $project], [Types::BOOLEAN, Types::STRING]);

        return array_map(static fn (array $row): string => sprintf('%d:%s', is_numeric($row['number']) ? (int) $row['number'] : 0, is_scalar($row['task']) ? bin2hex((string) $row['task']) : ''), $marked);
    }

    // Frees the slot only while it holds this task, so a release delivered again after the slot took its next task leaves that task in place. The task's id is read by the statement itself, so this write can be the first statement of its transaction, as the claim is.
    public function release(int $number, string $project, int $task): bool
    {
        $changed = $this->connection->executeStatement(
            'UPDATE build_slot SET task = NULL, project = NULL, branch = NULL, on_expiring_room = ?, past_review_cap_start = NULL, past_review_cap_older_starts = NULL, claimed_at = NULL WHERE number = ? AND task = (SELECT l.id FROM lane_task l WHERE l.project = ? AND l.task = ?)',
            [false, $number, $project, $task],
            [Types::BOOLEAN, Types::BIGINT, Types::STRING, Types::INTEGER],
        );

        return 1 === $changed;
    }

    // Names the build_start row of the claim that started the build, so the mark belongs to one claim and not to the task: the release before this one writes no mark and no slot on its start rows, and claiming the same task again on the slot cannot reproduce it. The start rows of the slot's project without a slot are counted beside the mark, because their number only grows (no start row is ever deleted) while their ids follow a clock that may be set back. The caller holds the claim's transaction and the admission lock that every claim of either release takes.
    public function holdABuildPastTheReviewCap(int $number, Uuid $start): void
    {
        $this->connection->executeStatement(
            'UPDATE build_slot SET past_review_cap_start = ?, past_review_cap_older_starts = (SELECT COUNT(*) FROM build_start s WHERE s.slot IS NULL AND '.$this->sameProject('s.project', 'build_slot.project').') WHERE number = ? AND task IS NOT NULL',
            [$start, $number],
            [UuidType::NAME, Types::BIGINT],
        );
    }

    // A mark is live while its slot holds a task of the marked start's project and no start row of that project without a slot was written since: only the release before this one writes such a row (any claim of its own, in any slot), so its claim for the marked project ends the mark instead of letting it reproduce one, while its claims for other projects leave the mark in place. The project is compared because that release does not clear the mark when it gives the slot to another project, whose count could match the one counted for the marked project.
    public function holdsABuildPastTheReviewCap(): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM build_slot b JOIN build_start m ON m.id = b.past_review_cap_start AND '.$this->sameProject('m.project', 'b.project').' WHERE b.task IS NOT NULL AND b.past_review_cap_older_starts = (SELECT COUNT(*) FROM build_start s WHERE s.slot IS NULL AND '.$this->sameProject('s.project', 'b.project').')',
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

    // True only while the slot holds the claim taken at that moment, so a build queued for an earlier claim of the same task in the same slot builds nothing. Impure, because a release between two reads changes the answer.
    /**
     * @phpstan-impure
     */
    public function holdsClaim(SlotClaim $claim): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM build_slot b JOIN lane_task l ON l.id = b.task WHERE b.number = ? AND l.project = ? AND l.task = ? AND b.claimed_at = ?',
            [$claim->slot, $claim->project, $claim->task, $this->microsecondsOf($claim)],
            [Types::BIGINT, Types::STRING, Types::INTEGER, Types::BIGINT],
        );
    }

    // A slot taken before claims kept their moment has no claim a build was queued for, so it is left out.
    /**
     * @return list<SlotClaim>
     */
    public function claims(): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT b.number, l.project, l.task, b.claimed_at FROM build_slot b JOIN lane_task l ON l.id = b.task WHERE b.claimed_at IS NOT NULL ORDER BY b.number');

        return array_map($this->claimOf(...), $rows);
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

    // An integer of microseconds, because the engines keep fractions of a second in date columns differently, and the slot's claim and its message must compare equal.
    private function microsecondsOf(SlotClaim $claim): int
    {
        return (int) $claim->claimedAt->format('Uu');
    }

    // Byte for byte, because a collation that ignores case (MySQL's default does) would count a claim for a project that differs only in case as one for the marked project and end its mark. Chosen by platform, because the supported engines have no common spelling of a byte comparison; MySQL converts both sides to utf8mb4 first, because a column may store another character set.
    private function sameProject(string $column, string $other): string
    {
        $platform = $this->connection->getDatabasePlatform();

        return match (true) {
            $platform instanceof SQLitePlatform => $column.' COLLATE BINARY = '.$other,
            $platform instanceof PostgreSQLPlatform => $column.' COLLATE "C" = '.$other,
            $platform instanceof AbstractMySQLPlatform => 'CAST(CONVERT('.$column.' USING utf8mb4) AS BINARY) = CAST(CONVERT('.$other.' USING utf8mb4) AS BINARY)',
            default => throw NotSupported::new('holdsABuildPastTheReviewCap'),
        };
    }

    // In UTC with its microseconds, the inverse of microsecondsOf(), so the claim read back is the one its build was queued with.
    /**
     * @param array<string, mixed> $row
     */
    private function claimOf(array $row): SlotClaim
    {
        ['project' => $project, 'task' => $task, 'number' => $number, 'claimed_at' => $claimedAt] = $row;

        if (!is_string($project) || !is_numeric($task) || !is_numeric($number) || !is_numeric($claimedAt)) {
            throw new UnexpectedValueException(sprintf('Build slot %s holds a claim that cannot be read.', is_scalar($number) ? (string) $number : '?'));
        }

        return new SlotClaim($project, (int) $task, (int) $number, $this->momentOf((int) $claimedAt));
    }

    private function momentOf(int $microseconds): DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', intdiv($microseconds, 1_000_000), $microseconds % 1_000_000), new DateTimeZone('UTC'));
        assert(false !== $moment);

        return $moment;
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
