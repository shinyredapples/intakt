<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Intakt\Core\Dashboard\Domain\CurrentBuildTask;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerProjection;
use Intakt\Core\Ledger\Contract\RecordedEvent;

// The board's build input kept as each build step is stored, by the same row and run rules LedgerBuildSteps::in() reads the whole ledger with, so the two agree on every task, its state and its order.
final readonly class CurrentBuildState implements LedgerProjection
{
    public function __construct(
        private Connection $connection,
        private LedgerBuildSteps $buildSteps = new LedgerBuildSteps(),
    ) {
    }

    public function kind(): LedgerEventKind
    {
        return LedgerEventKind::BuildStepEnded;
    }

    public function apply(RecordedEvent $recorded, int $position): void
    {
        $row = $this->buildSteps->taskRowOf($recorded);

        if (null === $row) {
            return;
        }

        $key = CurrentBuildTask::keyOf($row['project'], $row['task']);
        $before = $this->runsOf($key);
        $after = ($before ?? new BuildTaskRuns())->after($row['row'], $this->buildSteps->stepOf($recorded), $position);
        $task = new CurrentBuildTask($key, $row['project'], $row['task'], $this->encoded($after), $this->inFlightOf($after), $after->first, $after->last);

        if (!$before instanceof BuildTaskRuns) {
            $this->connection->insert(CurrentBuildTask::TABLE, $task->row(), CurrentBuildTask::rowTypes());

            return;
        }

        $this->connection->update(CurrentBuildTask::TABLE, $task->row(), ['task_key' => $key], CurrentBuildTask::rowTypes());
    }

    public function forget(): void
    {
        $this->connection->executeStatement('DELETE FROM '.CurrentBuildTask::TABLE);
    }

    // A locking read, because apply() runs under the projection's lock but possibly in a transaction whose snapshot predates another writer's update of this row; SQLite has one writer and takes no such clause.
    private function runsOf(string $key): ?BuildTaskRuns
    {
        $select = 'SELECT runs, shown_first, shown_last FROM '.CurrentBuildTask::TABLE.' WHERE task_key = ?';
        $row = $this->connection->fetchAssociative($this->connection->getDatabasePlatform() instanceof SQLitePlatform ? $select : $select.' FOR UPDATE', [$key]);

        if (false === $row || !is_string($row['runs'])) {
            return null;
        }

        /** @var array{named: list<string>, current: ?string, steps: list<string>, unnamed: ?array{step: string, outcome: string}, shown: ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool}, firsts: array<string, int>} $runs */
        $runs = json_decode($row['runs'], true, flags: JSON_THROW_ON_ERROR);

        return new BuildTaskRuns($runs['named'], $runs['current'], $runs['steps'], $runs['unnamed'], $runs['shown'], $this->positionOf($row['shown_first']), $this->positionOf($row['shown_last']), $runs['firsts']);
    }

    private function positionOf(mixed $position): ?int
    {
        return is_numeric($position) ? (int) $position : null;
    }

    private function encoded(BuildTaskRuns $runs): string
    {
        return json_encode(['named' => $runs->named, 'current' => $runs->current, 'steps' => $runs->steps, 'unnamed' => $runs->unnamed, 'shown' => $runs->shown, 'firsts' => $runs->firsts], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function inFlightOf(BuildTaskRuns $runs): ?bool
    {
        return null === $runs->shown ? null : BuildTaskOfStep::of($runs->shown)->inFlight;
    }
}
