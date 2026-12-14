<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

// What LatestBuildRun needs of one task's past rows to place its next one: the named runs seen, the latest run's id and steps, and the open run of unnamed rows, so a step is applied as it is stored instead of replaying the task's history. The shown step is the latest run's last added step, ordered by where its rows stand in the ledger as LedgerBuildSteps::in() orders it.
final readonly class BuildTaskRuns
{
    /**
     * @param list<string>                                                                                                                        $named
     * @param list<string>                                                                                                                        $steps
     * @param ?array{step: string, outcome: string}                                                                                               $unnamed
     * @param ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool} $shown
     */
    public function __construct(
        public array $named = [],
        public ?string $current = null,
        public array $steps = [],
        public ?array $unnamed = null,
        public ?array $shown = null,
        public ?int $first = null,
        public ?int $last = null,
    ) {
    }

    /**
     * @param array{?string, ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool}}|null $row
     * @param ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool}                      $seen
     */
    public function after(?array $row, ?array $seen, int $position): self
    {
        $placed = match (true) {
            null === $row => $this,
            null !== $row[0] => $this->afterNamed($row[0], $row[1]),
            default => $this->afterUnnamed($row[1]),
        };

        return $placed->shownAt($this->shown, $seen, $position);
    }

    /**
     * @param ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool} $step
     */
    private function afterNamed(string $run, ?array $step): self
    {
        // Also for a malformed first row, because the run's first row in the ledger is where it started, valid or not.
        $placed = in_array($run, $this->named, true) ? $this : clone($this, ['named' => [...$this->named, $run], 'current' => $run, 'steps' => [], 'shown' => null]);

        // A step of an older run changes nothing shown, and a second row of a step in the same run is left out, because one run ends each step once.
        if ($run !== $placed->current || null === $step || in_array($step['step'], $placed->steps, true)) {
            return $placed;
        }

        return clone($placed, ['steps' => [...$placed->steps, $step['step']], 'shown' => $step]);
    }

    /**
     * @param ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool} $step
     */
    private function afterUnnamed(?array $step): self
    {
        // A malformed task row of an unnamed run ends the open run, because only the task step tells that a new run began.
        if (null === $step) {
            return clone($this, ['unnamed' => null]);
        }

        $last = ['step' => $step['step'], 'outcome' => $step['outcome']];

        if (null === $this->unnamed || !LatestBuildRun::continues([$this->unnamed['step'] => $this->unnamed], $step)) {
            return clone($this, ['current' => null, 'steps' => [$step['step']], 'unnamed' => $last, 'shown' => $step]);
        }

        // Kept open without being shown, because the open unnamed run is the latest only while no named run started after it.
        if (null !== $this->current) {
            return clone($this, ['unnamed' => $last]);
        }

        return clone($this, ['steps' => [...$this->steps, $step['step']], 'unnamed' => $last, 'shown' => $step]);
    }

    // The first and last position of a row equal to the shown step, because LedgerBuildSteps::in() orders projects by the first and tasks by the last.
    /**
     * @param ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool} $before
     * @param ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool} $seen
     */
    private function shownAt(?array $before, ?array $seen, int $position): self
    {
        if (null === $this->shown) {
            return clone($this, ['first' => null, 'last' => null]);
        }

        if ($seen !== $this->shown) {
            return $this;
        }

        return $before === $this->shown ? clone($this, ['last' => $position]) : clone($this, ['first' => $position, 'last' => $position]);
    }
}
