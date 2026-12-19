<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

interface LandingQueue
{
    // Queues the head as ready to land and gives the project's landing slot to its oldest ready head when the slot is free. A newer head of a change already queued replaces the older one, which stops being ready (and gives the slot back when it held it); the same head handed again keeps its place. No budget is asked, because a budget back-off still merges approved heads.
    public function handReadyHead(string $project, ChangeId $change, CommitId $head): void;

    // Takes the change's head out of the landing queue, and when it held the slot gives the slot to the oldest ready head; false when the change had no head waiting or landing.
    public function release(string $project, ChangeId $change, LandingRelease $why): bool;
}
