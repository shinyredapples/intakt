<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Doctrine\DBAL\Connection;
use Intakt\Core\Dashboard\Domain\BuildTask;
use Intakt\Core\Dashboard\Domain\CurrentBuildTask;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerProjections;
use LogicException;

// The board's build input read from the state kept beside the ledger, one row per task, so a request does not read every build step the ledger holds.
final readonly class CurrentBuildTasks
{
    public function __construct(
        private Connection $connection,
        private LedgerProjections $projections,
        private CurrentBuildState $state,
        private Ledger $ledger,
    ) {
    }

    // Caught up first, because rows stored without the ledger's listener are applied by the first read that finds the state behind: one above the applied position moves the newest, one below it is marked by SQLite's trigger, and an upgrade marks a state kept before it. The check counts nothing, so on the other engines a row stored below the applied position without the listener is applied only once a newer build step is stored. A state found caught up is read at once, so a page asks only once on every request.
    /**
     * @return list<BuildTask>
     */
    public function all(): array
    {
        if ($this->projections->isCaughtUp($this->state)) {
            return $this->kept();
        }

        $this->catchUp();

        return $this->current();
    }

    // Outside any transaction a reader opens, because catching up writes the state and its position.
    public function catchUp(): void
    {
        $this->projections->catchUp($this->state);
    }

    // Read in the caller's transaction, so its other reads see the same moment; a state behind the build steps that moment holds (a step committed after the catch-up) is replaced by the steps themselves, read by kind, because showing the older state beside newer rows would show the board from two moments.
    /**
     * @return list<BuildTask>
     */
    public function current(): array
    {
        if (!$this->projections->isCaughtUp($this->state)) {
            return array_map(BuildTaskOfStep::of(...), new LedgerBuildSteps()->in($this->ledger->readOfKind(LedgerEventKind::BuildStepEnded)));
        }

        return $this->kept();
    }

    /**
     * @return list<BuildTask>
     */
    private function kept(): array
    {
        // Only a row with none of its shown fields is a task that shows no step; a row missing some of them is read, so shownOf() refuses it. The shown fields come from their index and each shown row is then found by its key for its names, which stand before its runs, so the read never steps through the runs a task's history grows (#5085).
        $rows = $this->connection->fetchAllAssociative(
            'SELECT named.project, named.task, shown.in_flight, shown.shown_first, shown.shown_last FROM '.CurrentBuildTask::TABLE.' shown'
            .' INNER JOIN '.CurrentBuildTask::TABLE.' named ON named.task_key = shown.task_key'
            .' WHERE shown.in_flight IS NOT NULL OR shown.shown_first IS NOT NULL OR shown.shown_last IS NOT NULL',
        );

        return array_map(
            static fn (array $shown): BuildTask => $shown['task'],
            $this->inBoardOrder(array_map($this->shownOf(...), $rows)),
        );
    }

    // A row this state did not write fails the read, because a guessed task or order would show a build that is not there.
    /**
     * @param array<string, mixed> $row
     *
     * @return array{task: BuildTask, first: int, last: int}
     */
    private function shownOf(array $row): array
    {
        ['project' => $project, 'task' => $task, 'in_flight' => $inFlight, 'shown_first' => $first, 'shown_last' => $last] = $row;

        if (!is_string($project) || !is_string($task) || null === $inFlight || !is_numeric($first) || !is_numeric($last)) {
            throw new LogicException(sprintf('The kept build state holds a row it cannot read in %s.', CurrentBuildTask::TABLE));
        }

        return ['task' => new BuildTask($project, $task, (bool) $inFlight), 'first' => (int) $first, 'last' => (int) $last];
    }

    // Each project where its first shown step stands in the ledger, its tasks newest first, as LedgerBuildSteps::in() orders them, because Working now lists the tasks in this order.
    /**
     * @param list<array{task: BuildTask, first: int, last: int}> $shown
     *
     * @return list<array{task: BuildTask, first: int, last: int}>
     */
    private function inBoardOrder(array $shown): array
    {
        $projectFirst = [];

        foreach ($shown as $one) {
            $project = $one['task']->project;
            $projectFirst[$project] = min($projectFirst[$project] ?? PHP_INT_MAX, $one['first']);
        }

        usort($shown, static fn (array $one, array $other): int => [$projectFirst[$one['task']->project], $other['last']] <=> [$projectFirst[$other['task']->project], $one['last']]);

        return $shown;
    }
}
