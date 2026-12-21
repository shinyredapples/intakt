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

    // Only another commit gives the place up, because the same commit still has its approval, and so does the clean merge of main prepared in the change's landing turn.
    /**
     * @throws LandingNotChanged
     */
    public function releaseOnPush(string $project, ChangeId $change, CommitId $pushed): bool;

    // True only for the exact commit the change's current landing turn recorded as its clean merge of main, because that commit keeps the approved head's verdicts, approval and place, while any other commit, even one with the same parents, is a new head.
    /**
     * @throws LandingNotChanged
     */
    public function isPreparedMerge(string $project, ChangeId $change, CommitId $head): bool;

    // For a listing: a change not listed, or listed at another head, stops being ready, so a closed or replaced head never holds or takes the slot. Returns the listed heads that are the holder's prepared merge, decided under the same lock, so the caller does not review them as new heads.
    /**
     * @param list<OpenChange> $open
     *
     * @return list<OpenChange>
     *
     * @throws LandingNotChanged
     */
    public function releaseClosed(string $project, array $open): array;
}
