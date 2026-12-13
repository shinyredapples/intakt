<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Contract;

// The rule of which build step shows a task belongs to the dashboard; the ledger asks it when a build step is stored, so the board never has to read the steps behind it.
interface CurrentBuildStepRule
{
    // Null when no row of the task is a step the build writes.
    public function currentOf(RecordedEvents $rowsOfTheTask, string $project, string $task): ?RecordedEvent;
}
