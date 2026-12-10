<?php

declare(strict_types=1);

namespace Intakt\Plugin\WorkSource\Contract;

use DateTimeImmutable;
use NoDiscard;

interface WorkSource
{
    // Reads nothing from the forge when the worker will not take work, because the routine re-reads of idle workers used up the forge budget. The tasks passed over are skipped before any check of theirs, because a task another build slot already holds must cost no forge call.
    #[NoDiscard('a pick nobody looks at starts no build')]
    public function nextWork(string $project, WorkerState $worker, PassedOverTasks $passedOver = new PassedOverTasks()): WorkPick;

    public function queue(string $project): WorkQueue;

    // Null when the listing came back short, because a report counted over part of it would hold the wrong number of tasks behind a hand-over.
    public function openWork(string $project): ?OpenWork;

    // Every open pull request of the project except drafts, also one a person opened, because each needs CI and may conflict when it lands. Null when the listing came back short, because a count over part of it would let a fresh build start past the limit on heads in flight.
    public function openPullRequestCount(string $project): ?int;

    // The update time of the listed revision while the task is still eligible by the rule the pick uses: listed ready or held, and its author and last editor still have write access. So a build queued for a task that lost its label or its trust starts nothing, and the build reads no later revision than this one. False when it is not eligible, null when the listing or the write-access check came back short.
    public function stillLists(string $project, int $number): DateTimeImmutable|false|null;

    // Holds the tasks that wait on this one with the reason, because building on a missing base wastes the build.
    public function failedForGood(string $project, int $number, string $reason): void;
}
