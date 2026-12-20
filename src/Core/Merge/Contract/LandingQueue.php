<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

interface LandingQueue
{
    // Queues the head as ready to land and gives the project's landing slot to its oldest ready head when the slot is free. A newer head of a change already queued replaces the older one, which stops being ready (and gives the slot back when it held it); the same head handed again keeps its place. No budget is asked, because a budget back-off still merges approved heads.
    /**
     * @throws LandingNotChanged
     */
    public function handReadyHead(string $project, ChangeId $change, CommitId $head): void;

    // Answers false when the change had no head waiting or landing, so a caller that releases on every push can tell a release that changed nothing.
    /**
     * @throws LandingNotChanged
     */
    public function release(string $project, ChangeId $change, LandingRelease $why): bool;

    // For a push, as no longer ready: only a head other than the pushed one gives its place up, since the same commit is still what was approved.
    /**
     * @throws LandingNotChanged
     */
    public function releaseOnPush(string $project, ChangeId $change, CommitId $pushed): bool;
}
