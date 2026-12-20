<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

interface LandingQueue
{
    // Approval survives delivery of the same head and a budget back-off. A different head must earn its own place.
    /**
     * @throws LandingNotChanged
     */
    public function handReadyHead(string $project, ChangeId $change, CommitId $head): void;

    // False lets a caller distinguish a repeat release from a change of state.
    /**
     * @throws LandingNotChanged
     */
    public function release(string $project, ChangeId $change, LandingRelease $why): bool;

    // The same commit still has its approval, even after another push.
    /**
     * @throws LandingNotChanged
     */
    public function releaseOnPush(string $project, ChangeId $change, CommitId $pushed): bool;
}
