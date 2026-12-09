<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\Lock\LockInterface;

// The lock every verdict publication of a change holds, for a module that acts on what the published verdicts decide, because a verdict published between its read and its write would change what the write should have done.
interface PublicationHolds
{
    // Not waited for, so a caller with a time budget leaves a change whose publication is on the way to a later turn; null while it is held.
    public function tryToHold(string $project, string $change): ?LockInterface;
}
