<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Intakt\Core\Ledger\Contract\CurrentBuildStepRule;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Domain\CurrentBuildStep;
use Symfony\Component\Uid\Uuid;

// Through DBAL and not the entity manager, because a row the manager still holds from a rolled-back transaction must never stand for the stored one.
final readonly class CurrentBuildSteps
{
    // SQLite refuses an expression deeper than 1000, and each text adds one LIKE to the OR chain, so a long list is read in parts.
    private const int TEXTS_PER_QUERY = 200;

    public function __construct(private CurrentBuildStepRule $rule)
    {
    }

    // Under the mark's lock, so two appends of steps never compute a task from each other's missing rows: the later one reads after the earlier one committed. Every task with a step after the mark is kept again, so steps a release without the table stored are taken in by the next append of any task; the appended step's task too when a later append already moved the mark past it.
    /**
     * @throws Exception
     */
    public function keepAfter(Connection $connection, int $appended): void
    {
        $mark = $this->lockedMark($connection);
        $newer = $this->stepsWhere($connection, 'position > ? OR position = ?', [$mark, $appended]);
        $tasks = $this->tasksOf(array_column($newer, 0));
        $rows = [] === $tasks ? [] : $this->stepsMentioning($connection, array_values(array_unique(array_column($tasks, 1))));
        $this->keep($connection, $tasks, $rows);
        $this->store($connection, CurrentBuildStep::MARK, max($mark, $appended, ...array_column($newer, 1)));
    }

    // Locked before any read of the rows, so a read sees every step an earlier holder of the lock wrote; a missing mark counts as 0, because then no step was taken in yet.
    /**
     * @throws Exception
     */
    private function lockedMark(Connection $connection): int
    {
        $found = $connection->fetchOne('SELECT position FROM ledger_current_build_step WHERE task_key = ?'.$this->forUpdate($connection), [CurrentBuildStep::MARK]);

        return is_numeric($found) ? (int) $found : 0;
    }

    /**
     * @param list<int|string> $parameters
     *
     * @return list<array{RecordedEvent, int}>
     *
     * @throws Exception
     */
    private function stepsWhere(Connection $connection, string $condition, array $parameters): array
    {
        $sql = 'SELECT position, id, payload, recorded_at FROM ledger_event WHERE kind = ? AND ('.$condition.') ORDER BY position'.$this->asCommitted($connection);
        $rows = [];

        foreach ($connection->fetchAllAssociative($sql, [LedgerEventKind::BuildStepEnded->value, ...$parameters]) as $row) {
            $id = $connection->convertToPHPValue($row['id'], 'uuid');
            $at = $connection->convertToPHPValue($row['recorded_at'], 'utc_datetime_immutable');

            if ($id instanceof Uuid && $at instanceof DateTimeImmutable && is_string($row['payload']) && is_numeric($row['position'])) {
                $rows[] = [new RecordedEvent($id, new LedgerEvent(LedgerEventKind::BuildStepEnded, $row['payload']), $at), (int) $row['position']];
            }
        }

        return $rows;
    }

    /**
     * @param list<RecordedEvent> $events
     *
     * @return array<string, array{string, string}>
     */
    private function tasksOf(array $events): array
    {
        $tasks = [];

        foreach ($events as $event) {
            $fields = PayloadFields::of($event);
            $project = $fields->text('project') ?? '';
            $task = $fields->text('task') ?? '';

            if ('' !== $project && '' !== $task) {
                $tasks[CurrentBuildStep::keyOf($project, $task)] = [$project, $task];
            }
        }

        return $tasks;
    }

    // A superset found by the task's name as JSON writes it, escaped or not, whatever spacing the payload has; the rule keeps only the rows of the exact project and task.
    /**
     * @param list<string> $tasks
     *
     * @return list<array{RecordedEvent, int}>
     *
     * @throws Exception
     */
    private function stepsMentioning(Connection $connection, array $tasks): array
    {
        $texts = array_values(array_unique(array_merge(...array_map(static fn (string $task): array => [
            json_encode($task, JSON_THROW_ON_ERROR),
            json_encode($task, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ], $tasks))));
        $rows = [];

        foreach (array_chunk($texts, self::TEXTS_PER_QUERY) as $chunk) {
            $likes = implode(' OR ', array_fill(0, count($chunk), "payload LIKE ? ESCAPE '!'"));
            $patterns = array_map(static fn (string $text): string => '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text).'%', $chunk);

            foreach ($this->stepsWhere($connection, $likes, $patterns) as $row) {
                $rows[$row[1]] = $row;
            }
        }

        ksort($rows);

        return array_values($rows);
    }

    /**
     * @param array<string, array{string, string}> $tasks
     * @param list<array{RecordedEvent, int}>      $rows
     *
     * @throws Exception
     */
    private function keep(Connection $connection, array $tasks, array $rows): void
    {
        $events = new RecordedEvents(array_column($rows, 0));
        $positions = array_column(array_map(static fn (array $row): array => [$row[0]->id->toRfc4122(), $row[1]], $rows), 1, 0);

        foreach ($tasks as $key => [$project, $task]) {
            $current = $this->rule->currentOf($events, $project, $task);
            $this->store($connection, $key, $current instanceof RecordedEvent ? $positions[$current->id->toRfc4122()] ?? null : null);
        }
    }

    // Looked up and not taken from an update's count, because MySQL counts only the rows an update changed; the mark's lock keeps another append from storing the row in between.
    /**
     * @throws Exception
     */
    private function store(Connection $connection, string $key, ?int $position): void
    {
        if (false === $connection->fetchOne('SELECT 1 FROM ledger_current_build_step WHERE task_key = ?', [$key])) {
            $connection->insert('ledger_current_build_step', ['task_key' => $key, 'position' => $position]);

            return;
        }

        $connection->update('ledger_current_build_step', ['position' => $position], ['task_key' => $key]);
    }

    // SQLite has no row lock and needs none, because the append already holds its only write lock.
    private function forUpdate(Connection $connection): string
    {
        return $connection->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
    }

    // Only MySQL needs the rows read with a lock, because its transaction may read from a snapshot taken before the mark was locked, while PostgreSQL reads what is committed at each statement.
    private function asCommitted(Connection $connection): string
    {
        return $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' LOCK IN SHARE MODE' : '';
    }
}
