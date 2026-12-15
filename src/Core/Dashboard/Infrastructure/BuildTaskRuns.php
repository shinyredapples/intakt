<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;

// The one place of the rules that tell a task's latest run from its rows, so the replay of the whole ledger (LatestBuildRun::of()) and the state kept as each row is stored cannot disagree: the run whose first row comes last in the ledger, its rows told apart by the run id when they name one and by the order of the steps when they do not. It keeps only what the next row needs: the named runs seen, the latest run's steps, and the last step of the open run of unnamed rows. The positions are the kept state's: where rows equal to the shown step stand in the ledger, as LedgerBuildSteps::in() orders by them.
final readonly class BuildTaskRuns
{
    /**
     * @param array<string, true>                                                                                                                      $named
     * @param list<array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool}> $steps
     * @param ?array{step: string, outcome: string}                                                                                                    $unnamed
     * @param array<string, int>                                                                                                                       $firsts
     */
    public function __construct(
        public array $named = [],
        public ?string $current = null,
        public array $steps = [],
        public ?array $unnamed = null,
        public ?int $first = null,
        public ?int $last = null,
        public array $firsts = [],
    ) {
    }

    /**
     * @param array{?string, ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool}}|null $row
     * @param ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool}                      $seen
     */
    public function after(?array $row, ?array $seen, int $position): self
    {
        $placed = null === $row ? $this : $this->placed($row);

        return $placed->seenAt($seen, $position)->shownAt($this->shown(), $seen, $position);
    }

    // In the order the runs started, because the build reads the task and records its row under a lock of the task, so the run whose first row comes later started later, whatever its id or the clock says.
    /**
     * @param array{?string, ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool}} $row
     */
    public function placed(array $row): self
    {
        [$run] = $row;

        if (null === $run || isset($this->named[$run])) {
            return $this->continuedBy($row);
        }

        $named = $this->named;
        $named[$run] = true;

        return clone($this->startedBy($row), ['named' => $named]);
    }

    // For a replay that tells the first row of each named run itself, so it keeps one set of the runs seen instead of a copy in every state; a named run starts at its first row, valid or not, because that is where it started in the ledger.
    /**
     * @param array{?string, ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool}} $row
     */
    public function startedBy(array $row): self
    {
        [$run, $step] = $row;

        if (null === $run) {
            return $this->afterUnnamed($step);
        }

        $started = clone($this, ['current' => $run, 'steps' => []]);

        return $started->afterNamed($run, $step);
    }

    /**
     * @param array{?string, ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool}} $row
     */
    public function continuedBy(array $row): self
    {
        [$run, $step] = $row;

        return null !== $run ? $this->afterNamed($run, $step) : $this->afterUnnamed($step);
    }

    // The latest run's last step, because a run's steps are added in the order they ended.
    /**
     * @return ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool}
     */
    public function shown(): ?array
    {
        return array_last($this->steps);
    }

    /**
     * @param ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool} $step
     */
    private function afterNamed(string $run, ?array $step): self
    {
        // A step of an older run changes nothing shown, and a second row of a step in the same run is left out, because one run ends each step once, so it is not one the build writes.
        if ($run !== $this->current || null === $step || in_array($step['step'], array_column($this->steps, 'step'), true)) {
            return $this;
        }

        return clone($this, ['steps' => [...$this->steps, $step]]);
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

        if (null === $this->unnamed || !self::continues($this->unnamed, $step)) {
            return clone($this, ['current' => null, 'steps' => [$step], 'unnamed' => $last]);
        }

        // Kept open without being shown, because the open unnamed run is the latest only while no named run started after it.
        if (null !== $this->current) {
            return clone($this, ['unnamed' => $last]);
        }

        return clone($this, ['steps' => [...$this->steps, $step], 'unnamed' => $last]);
    }

    // A row written before runs were named continues the run before it only when that run's last step passed and the row's step comes later, because a run stops at its first failed step and runs its steps in order.
    /**
     * @param array{step: string, outcome: string} $last
     * @param array{step: string}                  $step
     */
    private static function continues(array $last, array $step): bool
    {
        if (BuildStepOutcome::Passed->value !== $last['outcome']) {
            return false;
        }

        $order = array_flip(array_column(BuildStep::cases(), 'value'));

        return $order[$step['step']] > $order[$last['step']];
    }

    // Only steps without a run, because a legacy retry in the same second can repeat an earlier step of another run exactly, and LedgerBuildSteps::in() places the project by the first equal row; a step with a run is equal only to rows of its own run, which are already in it. Legacy rows are no longer written, so the map does not grow with new runs.
    /**
     * @param ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool} $seen
     */
    private function seenAt(?array $seen, int $position): self
    {
        if (null === $seen || null !== $seen['run']) {
            return $this;
        }

        $key = self::keyOf($seen);

        return isset($this->firsts[$key]) ? $this : clone($this, ['firsts' => [...$this->firsts, $key => $position]]);
    }

    // The first and last position of a row equal to the shown step, because LedgerBuildSteps::in() orders projects by the first and tasks by the last.
    /**
     * @param ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool} $before
     * @param ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool} $seen
     */
    private function shownAt(?array $before, ?array $seen, int $position): self
    {
        $shown = $this->shown();

        if (null === $shown) {
            return clone($this, ['first' => null, 'last' => null]);
        }

        if ($seen !== $shown) {
            return $this;
        }

        if ($before === $shown) {
            return clone($this, ['last' => $position]);
        }

        $first = null === $seen['run'] ? ($this->firsts[self::keyOf($seen)] ?? $position) : $position;

        return clone($this, ['first' => $first, 'last' => $position]);
    }

    /**
     * @param array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool} $step
     */
    private static function keyOf(array $step): string
    {
        return json_encode($step, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
