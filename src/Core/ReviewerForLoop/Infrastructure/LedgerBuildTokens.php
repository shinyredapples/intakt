<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use Intakt\Core\Build\Contract\BuildJobTokens;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\ReviewerForLoop\Domain\TaskTokens;
use Intakt\Core\ReviewerForLoop\Domain\Week;

final readonly class LedgerBuildTokens
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    /**
     * @param list<int> $tasks
     *
     * @return array<int, TaskTokens>
     */
    public function of(string $project, array $tasks, Week $week): array
    {
        $spent = array_fill_keys($tasks, TaskTokens::counted(0));
        $withoutJobRow = [];

        foreach ($this->stepsOf($project, $tasks, $week) as [$task, $recorded]) {
            $fields = PayloadFields::of($recorded);
            $run = $fields->text('run') ?? '';

            if (BuildStep::Clone->value === $fields->text('step') && BuildStepOutcome::Passed->value === $fields->text('outcome')) {
                $withoutJobRow[$task][$run] = true;
            }

            if (BuildStep::BuildJob->value === $fields->text('step')) {
                unset($withoutJobRow[$task][$run]);
                $spent[$task] = $spent[$task]->plus($this->tokensOf($recorded));
            }
        }

        // A job killed with its worker leaves no row of what it spent, so the task's count is a minimum.
        foreach (array_keys(array_filter($withoutJobRow)) as $task) {
            $spent[$task] = $spent[$task]->plus(TaskTokens::atLeast(0));
        }

        return $spent;
    }

    // Matched as the step payload spells the task, but the decoded fields decide, because the text could stand elsewhere in a payload.
    /**
     * @param list<int> $tasks
     *
     * @return list<array{int, RecordedEvent}>
     */
    private function stepsOf(string $project, array $tasks, Week $week): array
    {
        $names = array_map(strval(...), $tasks);
        $steps = [];

        foreach ($this->ledger->readOfKindsMentioning(new Mentions(...array_map(static fn (string $task): string => sprintf('"task":"%s"', $task), $names)), LedgerEventKind::BuildStepEnded) as $recorded) {
            $fields = PayloadFields::of($recorded);
            $task = $fields->text('task');

            if ($project === $fields->text('project') && in_array($task, $names, true) && $week->endsAfter($recorded->recordedAt)) {
                $steps[] = [(int) $task, $recorded];
            }
        }

        return $steps;
    }

    // Nothing for a task parked for a missing part, because its row is the only one that asks without a usage and no job ran.
    private function tokensOf(RecordedEvent $job): TaskTokens
    {
        $fields = PayloadFields::of($job);

        if (BuildStepOutcome::Asked->value === $fields->text('outcome') && $fields->lacks('usage')) {
            return TaskTokens::counted(0);
        }

        $tokens = BuildJobTokens::in($job);

        return null === $tokens ? TaskTokens::atLeast(0) : TaskTokens::counted($tokens);
    }
}
