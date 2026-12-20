<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;

interface LandingQueue
{
    // Approval survives delivery of the same head and a budget back-off. A different head must earn its own place.
    /**
     * @throws LandingNotChanged
     */
    public function handReadyHead(string $project, ChangeId $change, CommitId $head): void;

    // False when nothing waited or landed, because a caller must tell a repeat release from a change of state.
    /**
     * @throws LandingNotChanged
     */
    public function release(string $project, ChangeId $change, LandingRelease $why): bool;

    // Only another commit gives the place up, because the same commit still has its approval.
    /**
     * @throws LandingNotChanged
     */
    public function releaseOnPush(string $project, ChangeId $change, CommitId $pushed): bool;

    // For a listing: a change not listed, or listed at another head, stops being ready, so a closed or replaced head never holds or takes the slot.
    /**
     * @param list<OpenChange> $open
     *
     * @throws LandingNotChanged
     */
    public function releaseClosed(string $project, array $open): void;
}
