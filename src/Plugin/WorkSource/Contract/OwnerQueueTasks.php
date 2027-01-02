<?php

declare(strict_types=1);

namespace Intakt\Plugin\WorkSource\Contract;

// The tasks as one decision of the owner's queue reads them, because both the order and which waits ended depend on the same listing.
interface OwnerQueueTasks
{
    // As an account with write access set it, because a triage account can set labels too. Null for a task the listing does not hold and for a listing that came back short.
    public function priorityOf(string $project, int $number): ?TaskPriority;

    // Closed or failed for good, so nobody works on it again. False when the listing came back short, because nothing then says that it ended.
    public function hasEnded(string $project, int $number): bool;
}
