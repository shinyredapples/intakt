<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Infrastructure;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Platform\Contract\SqliteWriteLock;

// Two workers can observe a free slot, so only a conditional update can award it once.
final readonly class LandingSlots
{
    private const string UTC_INSTANT = 'utc_datetime_immutable';

    // Null when the round was stored with another ready time, because only the release before replaces a head without its round, and that round did not send it.
    private const string ROUND_OF_THE_HAND_OVER = 'CASE WHEN h.sent_by_round_ready_at = h.ready_at THEN h.sent_by_round END AS sent_by_round';

    public function __construct(
        private Connection $connection,
    ) {
    }

    // Lock before reading so a release cannot miss a concurrent arrival.
    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    public function inTurnOf(string $project, Closure $work): mixed
    {
        $this->open($project);

        return $this->connection->transactional(function () use ($project, $work): mixed {
            $this->lock($project);

            return $work();
        });
    }

    // Redelivery must keep the original position and the round that sent the head first. A replacement gets its own ready time and round.
    public function queue(ReadyHead $ready): void
    {
        $queued = $this->connection->fetchOne('SELECT head FROM landing_head WHERE project = ? AND change_id = ?', [$ready->project, $ready->change]);
        if ($queued === $ready->head) {
            return;
        }

        if (false !== $queued) {
            $this->connection->executeStatement(
                'UPDATE landing_head SET head = ?, ready_at = ?, sent_by_round = ?, sent_by_round_ready_at = ? WHERE project = ? AND change_id = ?',
                [$ready->head, $ready->readyAt, $ready->sentByRound, $ready->sentByRoundReadyAt, $ready->project, $ready->change],
                [Types::STRING, self::UTC_INSTANT, Types::STRING, self::UTC_INSTANT, Types::STRING, Types::STRING],
            );

            return;
        }

        $this->connection->insert(
            'landing_head',
            ['project' => $ready->project, 'change_id' => $ready->change, 'head' => $ready->head, 'ready_at' => $ready->readyAt, 'sent_by_round' => $ready->sentByRound, 'sent_by_round_ready_at' => $ready->sentByRoundReadyAt],
            ['project' => Types::STRING, 'change_id' => Types::STRING, 'head' => Types::STRING, 'ready_at' => self::UTC_INSTANT, 'sent_by_round' => Types::STRING, 'sent_by_round_ready_at' => self::UTC_INSTANT],
        );
    }

    // Ignored, because a duplicate on first use means a competing worker opened the row.
    public function open(string $project): void
    {
        if (false !== $this->connection->fetchOne('SELECT 1 FROM landing_slot WHERE project = ?', [$project])) {
            return;
        }

        try {
            // Use a savepoint because a duplicate would abort the listing on PostgreSQL.
            $this->connection->transactional(fn (): int|string => $this->connection->insert('landing_slot', ['project' => $project]));
        } catch (UniqueConstraintViolationException) {
            return;
        }
    }

    // Only the winner receives a turn, so only it can dispatch the job.
    public function take(ReadyHead $ready, DateTimeImmutable $at): ?int
    {
        $taken = $this->connection->executeStatement(
            'UPDATE landing_slot SET change_id = ?, head = ?, taken_at = ?, job_started_at = NULL, merged = NULL, turn = turn + 1 WHERE project = ? AND change_id IS NULL',
            [$ready->change, $ready->head, $at, $ready->project],
            [Types::STRING, Types::STRING, self::UTC_INSTANT, Types::STRING],
        );

        return 1 === $taken ? $this->holderOf($ready->project)?->turn : null;
    }

    // A stale job or check must leave a later turn of the same head alone.
    public function freeTurn(string $project, int $turn): bool
    {
        return 1 === $this->connection->executeStatement(
            'UPDATE landing_slot SET change_id = NULL, head = NULL, taken_at = NULL, job_started_at = NULL, merged = NULL WHERE project = ? AND turn = ? AND change_id IS NOT NULL',
            [$project, $turn],
            [Types::STRING, Types::INTEGER],
        );
    }

    // The head is matched when named, so a repeated release leaves a newer holder alone.
    public function free(string $project, string $change, ?string $head = null): bool
    {
        return 1 === $this->connection->executeStatement(
            'UPDATE landing_slot SET change_id = NULL, head = NULL, taken_at = NULL, job_started_at = NULL, merged = NULL WHERE project = ? AND change_id = ? AND head = COALESCE(?, head)',
            [$project, $change, $head],
        );
    }

    // A holder keeps its row until released, so this is the change's head whether waiting or holding.
    public function queuedHeadOf(string $project, string $change): ?string
    {
        $head = $this->connection->fetchOne('SELECT head FROM landing_head WHERE project = ? AND change_id = ?', [$project, $change]);

        return is_string($head) ? $head : null;
    }

    // Null once the head was replaced or released, because only the head that was handed has this ready time.
    public function readyAtOf(string $project, string $change, string $head): ?DateTimeImmutable
    {
        $readyAt = $this->connection->fetchOne('SELECT ready_at FROM landing_head WHERE project = ? AND change_id = ? AND head = ?', [$project, $change, $head]);

        return false === $readyAt ? null : $this->instant($readyAt);
    }

    public function sentByRoundOf(string $project, string $change, string $head): ?string
    {
        return $this->optionalText($this->connection->fetchOne('SELECT '.self::ROUND_OF_THE_HAND_OVER.' FROM landing_head h WHERE h.project = ? AND h.change_id = ? AND h.head = ?', [$project, $change, $head]));
    }

    public function forget(string $project, string $change, ?string $head = null): bool
    {
        return 0 < $this->connection->executeStatement(
            'DELETE FROM landing_head WHERE project = ? AND change_id = ? AND head = COALESCE(?, head)',
            [$project, $change, $head],
        );
    }

    // A retry must match the original turn. Recheck a zero count because MySQL counts no change for a same-second retry.
    public function markJobStarted(string $project, int $turn, DateTimeImmutable $at): bool
    {
        $marked = $this->connection->executeStatement(
            'UPDATE landing_slot SET job_started_at = ? WHERE project = ? AND turn = ? AND change_id IS NOT NULL',
            [$at, $project, $turn],
            [self::UTC_INSTANT, Types::STRING, Types::INTEGER],
        );

        return 1 === $marked || false !== $this->connection->fetchOne(
            'SELECT 1 FROM landing_slot WHERE project = ? AND turn = ? AND change_id IS NOT NULL',
            [$project, $turn],
            [Types::STRING, Types::INTEGER],
        );
    }

    // A job that waits for a retry holds no lock, so a start mark left behind would make the timed check take it for a dead job.
    public function markJobWaiting(string $project, int $turn): void
    {
        $this->connection->executeStatement(
            'UPDATE landing_slot SET job_started_at = NULL WHERE project = ? AND turn = ?',
            [$project, $turn],
            [Types::STRING, Types::INTEGER],
        );
    }

    // Only once per turn, so a redelivered job cannot record a second merge; the start mark stays, because the same job goes on to publish it and its death must still free the slot. The shown time and the content are cleared here and nowhere else, because they count only beside this turn's merge.
    public function keepPreparedMerge(string $project, int $turn, string $merged): bool
    {
        return 1 === $this->connection->executeStatement(
            'UPDATE landing_slot SET merged = ?, merged_turn = turn, merged_main = NULL, merge_shown_at = NULL, content_before_push = NULL WHERE project = ? AND turn = ? AND change_id IS NOT NULL AND (merged_turn IS NULL OR merged_turn <> turn)',
            [$merged, $project, $turn],
            [Types::STRING, Types::STRING, Types::INTEGER],
        );
    }

    // In the transaction of keepPreparedMerge, so a merge is never kept without the main it holds.
    public function keepMergedMain(string $project, int $turn, string $main): void
    {
        $this->connection->executeStatement(
            'UPDATE landing_slot SET merged_main = ? WHERE project = ? AND turn = ? AND merged IS NOT NULL',
            [$main, $project, $turn],
            [Types::STRING, Types::STRING, Types::INTEGER],
        );
    }

    // Only the first one of the turn, because a job delivered again before its push could otherwise store an edit.
    public function keepContentBeforePush(string $project, int $turn, string $content): void
    {
        $this->connection->executeStatement(
            'UPDATE landing_slot SET content_before_push = ? WHERE project = ? AND turn = ? AND merged IS NOT NULL AND content_before_push IS NULL',
            [$content, $project, $turn],
            [Types::STRING, Types::STRING, Types::INTEGER],
        );
    }

    // Only the first time, because a later one would take an edit for the push.
    public function keepMergeShownAt(string $project, int $turn, DateTimeImmutable $at): void
    {
        $this->connection->executeStatement(
            'UPDATE landing_slot SET merge_shown_at = ? WHERE project = ? AND turn = ? AND merged IS NOT NULL AND merge_shown_at IS NULL',
            [$at, $project, $turn],
            [self::UTC_INSTANT, Types::STRING, Types::INTEGER],
        );
    }

    public function holderOf(string $project): ?LandingSlot
    {
        return array_first($this->slotsOf($this->connection->fetchAllAssociative('SELECT project, change_id, head, taken_at, job_started_at, turn, merged, merged_turn, merge_shown_at, content_before_push, merged_main FROM landing_slot WHERE project = ? AND change_id IS NOT NULL'.$this->currentRead(), [$project])));
    }

    /**
     * @return list<LandingSlot>
     */
    public function held(): array
    {
        return $this->slotsOf($this->connection->fetchAllAssociative('SELECT project, change_id, head, taken_at, job_started_at, turn, merged, merged_turn, merge_shown_at, content_before_push, merged_main FROM landing_slot WHERE change_id IS NOT NULL ORDER BY project'));
    }

    // One snapshot keeps a promotion from showing the same head both waiting and landing, or losing its ready time.
    /**
     * @return array{?LandingSlot, list<ReadyHead>}
     */
    public function boardOf(string $project): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.project, s.change_id, s.head, s.taken_at, s.job_started_at, s.turn, s.merged, s.merged_turn, s.merge_shown_at, s.content_before_push, s.merged_main, h.change_id AS ready_change_id, h.head AS ready_head, h.ready_at, '.self::ROUND_OF_THE_HAND_OVER.' FROM landing_slot s LEFT JOIN landing_head h ON h.project = s.project WHERE s.project = ? ORDER BY h.ready_at, h.change_id',
            [$project],
        );
        $first = array_first($rows);
        if (null === $first) {
            return [null, []];
        }

        $ready = array_values(array_filter($rows, static fn (array $row): bool => null !== $row['ready_change_id']));

        return [
            null === $first['change_id'] ? null : array_first($this->slotsOf([$first])),
            array_map(fn (array $row): ReadyHead => $this->readyHeadOf($row, 'ready_'), $ready),
        ];
    }

    // Then by change ID, so heads ready in the same second keep one stable order.
    /**
     * @return list<ReadyHead>
     */
    public function waiting(string $project): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT h.project, h.change_id, h.head, h.ready_at, '.self::ROUND_OF_THE_HAND_OVER.' FROM landing_head h LEFT JOIN landing_slot s ON s.project = h.project AND s.change_id = h.change_id WHERE h.project = ? AND s.project IS NULL ORDER BY h.ready_at, h.change_id'.$this->currentRead(),
            [$project],
        );

        return array_map(fn (array $row): ReadyHead => $this->readyHeadOf($row), $rows);
    }

    // Aliased, because the ready row and the holder share one snapshot row.
    /**
     * @param array<string, mixed> $row
     */
    private function readyHeadOf(array $row, string $prefix = ''): ReadyHead
    {
        return new ReadyHead($this->text($row['project']), $this->text($row[$prefix.'change_id']), $this->text($row[$prefix.'head']), $this->instant($row['ready_at']) ?? new DateTimeImmutable('@0'), $this->optionalText($row['sent_by_round']));
    }

    // Lock reads because InnoDB's listing snapshot can predate our slot lock.
    private function currentRead(): string
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<LandingSlot>
     */
    private function slotsOf(array $rows): array
    {
        return array_map(fn (array $row): LandingSlot => new LandingSlot(
            $this->text($row['project']),
            $this->text($row['change_id']),
            $this->text($row['head']),
            $this->instant($row['taken_at']),
            $this->instant($row['job_started_at']),
            is_numeric($row['turn']) ? (int) $row['turn'] : 0,
            $this->optionalText($row['merged']),
            is_numeric($row['merged_turn']) ? (int) $row['merged_turn'] : null,
            $this->instant($row['merge_shown_at']),
            $this->optionalText($row['content_before_push']),
            $this->optionalText($row['merged_main']),
        ), $rows);
    }

    private function optionalText(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    // An empty write, because SQLite must take its write lock before the first read.
    private function lock(string $project): void
    {
        SqliteWriteLock::takeFirst($this->connection, 'landing_slot', 'project');
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return;
        }

        $this->connection->createQueryBuilder()
            ->select('project')
            ->from('landing_slot')
            ->where('project = ?')
            ->setParameter(0, $project)
            ->forUpdate()
            ->fetchOne();
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function instant(mixed $value): ?DateTimeImmutable
    {
        $instant = $this->connection->convertToPHPValue($value, self::UTC_INSTANT);

        return $instant instanceof DateTimeImmutable ? $instant : null;
    }
}
