<?php

declare(strict_types=1);

namespace Intakt\Plugin\WorkSource\Contract;

use NoDiscard;

interface WorkSource
{
    // Reads nothing from the forge when the worker will not take work, because the routine re-reads of idle workers used up the forge budget. The tasks passed over are skipped before any check of theirs, because a task another build slot already holds must cost no forge call.
    /**
     * @param list<int> $passedOver
     */
    #[NoDiscard('a pick nobody looks at starts no build')]
    public function nextWork(string $project, WorkerState $worker, array $passedOver = []): WorkPick;

    public function queue(string $project): WorkQueue;

    // Holds the tasks that wait on this one with the reason, because building on a missing base wastes the build.
    public function failedForGood(string $project, int $number, string $reason): void;
}
