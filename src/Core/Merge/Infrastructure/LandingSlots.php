<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Infrastructure;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Platform\Contract\SqliteWriteLock;

// Plain conditional statements, because two workers that read the same free slot must not both take it: only the update that still finds the slot free changes its row, on every engine and isolation level.
final readonly class LandingSlots
{
    private const string UTC_INSTANT = 'utc_datetime_immutable';

    public function __construct(
        private Connection $connection,
    ) {
    }

    // The project's slot row is locked before anything is read, because a hand-off and a release that both read before either wrote can each miss the other's change: the release finds no ready head while the hand-off finds the slot held, and a ready head waits for an arrival that may never come. A competing change of the same project waits for the commit and then reads what this one wrote. The row is opened outside the transaction, because a duplicate insert aborts a PostgreSQL transaction.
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

    // The same head handed again keeps its place, so a repeated hand-off never sends a head to the back of the queue; a newer head of the change takes the older one's row with its own time.
    public function queue(ReadyHead $ready): void
    {
        $queued = $this->connection->fetchOne('SELECT head FROM landing_head WHERE project = ? AND change_id = ?', [$ready->project, $ready->change]);
        if ($queued === $ready->head) {
            return;
        }

        if (false !== $queued) {
            $this->connection->executeStatement(
                'UPDATE landing_head SET head = ?, ready_at = ? WHERE project = ? AND change_id = ?',
                [$ready->head, $ready->readyAt, $ready->project, $ready->change],
                [Types::STRING, self::UTC_INSTANT, Types::STRING, Types::STRING],
            );

            return;
        }

        $this->connection->insert(
            'landing_head',
            ['project' => $ready->project, 'change_id' => $ready->change, 'head' => $ready->head, 'ready_at' => $ready->readyAt],
            ['project' => Types::STRING, 'change_id' => Types::STRING, 'head' => Types::STRING, 'ready_at' => self::UTC_INSTANT],
        );
    }

    // Rows appear on first use, so a new project needs no migration; a duplicate means another worker opened the slot first, which is what was wanted.
    public function open(string $project): void
    {
        if (false !== $this->connection->fetchOne('SELECT 1 FROM landing_slot WHERE project = ?', [$project])) {
            return;
        }

        try {
            $this->connection->insert('landing_slot', ['project' => $project]);
        } catch (UniqueConstraintViolationException) {
            return;
        }
    }

    // Null when another head holds the slot, so a take that lost the race changes nothing; otherwise the take's turn, which no earlier take of the project had.
    public function take(ReadyHead $ready, DateTimeImmutable $at): ?int
    {
        $taken = $this->connection->executeStatement(
            'UPDATE landing_slot SET change_id = ?, head = ?, taken_at = ?, job_started_at = NULL, turn = turn + 1 WHERE project = ? AND change_id IS NULL',
            [$ready->change, $ready->head, $at, $ready->project],
            [Types::STRING, Types::STRING, self::UTC_INSTANT, Types::STRING],
        );

        return 1 === $taken ? $this->holderOf($ready->project)?->turn : null;
    }

    // Only while the slot still holds this take, so a landing job or a check that read an earlier take of the same head leaves a later one in place.
    public function freeTurn(string $project, int $turn): bool
    {
        return 1 === $this->connection->executeStatement(
            'UPDATE landing_slot SET change_id = NULL, head = NULL, taken_at = NULL, job_started_at = NULL WHERE project = ? AND turn = ? AND change_id IS NOT NULL',
            [$project, $turn],
            [Types::STRING, Types::INTEGER],
        );
    }

    // Matches the change, and the head when one is named, so a release delivered again after the slot moved on leaves the new holder in place.
    public function free(string $project, string $change, ?string $head = null): bool
    {
        return 1 === $this->connection->executeStatement(
            'UPDATE landing_slot SET change_id = NULL, head = NULL, taken_at = NULL, job_started_at = NULL WHERE project = ? AND change_id = ? AND head = COALESCE(?, head)',
            [$project, $change, $head],
        );
    }

    // A holder keeps its row until released, so this is the change's head whether waiting or holding.
    public function queuedHeadOf(string $project, string $change): ?string
    {
        $head = $this->connection->fetchOne('SELECT head FROM landing_head WHERE project = ? AND change_id = ?', [$project, $change]);

        return is_string($head) ? $head : null;
    }

    public function forget(string $project, string $change, ?string $head = null): bool
    {
        return 0 < $this->connection->executeStatement(
            'DELETE FROM landing_head WHERE project = ? AND change_id = ? AND head = COALESCE(?, head)',
            [$project, $change, $head],
        );
    }

    // Only while the slot still holds this take, so a landing job handed out again after its head gave the slot back, even one whose head took it again since, starts nothing. Read again when the update counts no row, because MySQL counts only changed rows and a job handed out again within the second it started changes none.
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

    public function holderOf(string $project): ?LandingSlot
    {
        return array_first($this->slotsOf($this->connection->fetchAllAssociative('SELECT project, change_id, head, taken_at, job_started_at, turn FROM landing_slot WHERE project = ? AND change_id IS NOT NULL', [$project])));
    }

    /**
     * @return list<LandingSlot>
     */
    public function held(): array
    {
        return $this->slotsOf($this->connection->fetchAllAssociative('SELECT project, change_id, head, taken_at, job_started_at, turn FROM landing_slot WHERE change_id IS NOT NULL ORDER BY project'));
    }

    // One statement, because a statement reads one snapshot on every engine and isolation level, so a hand-on that commits meanwhile cannot show one head both landing and waiting, or a holder without its ready time. The ready heads come oldest first and include the holder's, which gives the board the holder's ready time.
    /**
     * @return array{?LandingSlot, list<ReadyHead>}
     */
    public function boardOf(string $project): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.project, s.change_id, s.head, s.taken_at, s.job_started_at, s.turn, h.change_id AS ready_change_id, h.head AS ready_head, h.ready_at FROM landing_slot s LEFT JOIN landing_head h ON h.project = s.project WHERE s.project = ? ORDER BY h.ready_at, h.change_id',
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

    // By the time each head became ready, then by change, so two heads ready in the same second still take the slot in one stable order.
    /**
     * @return list<ReadyHead>
     */
    public function waiting(string $project): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT h.project, h.change_id, h.head, h.ready_at FROM landing_head h LEFT JOIN landing_slot s ON s.project = h.project AND s.change_id = h.change_id WHERE h.project = ? AND s.project IS NULL ORDER BY h.ready_at, h.change_id',
            [$project],
        );

        return array_map(fn (array $row): ReadyHead => $this->readyHeadOf($row), $rows);
    }

    // Prefixed, because the board's single-statement row holds the slot's own change_id and head under the plain names.
    /**
     * @param array<string, mixed> $row
     */
    private function readyHeadOf(array $row, string $prefix = ''): ReadyHead
    {
        return new ReadyHead($this->text($row['project']), $this->text($row[$prefix.'change_id']), $this->text($row[$prefix.'head']), $this->instant($row['ready_at']) ?? new DateTimeImmutable('@0'));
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
        ), $rows);
    }

    // SQLite has no FOR UPDATE and needs none, because the empty write takes its database write lock as the transaction's first statement.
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
