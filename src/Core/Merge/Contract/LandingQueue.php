<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

use Closure;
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

    // For a head Intakt hands over itself, ready as of the update time the watcher read and not as of the hand-over, so landing refuses every change that read did not see. The id of the review round that sent it stays with the head until ChangeLanded names it, because a later round can judge the head again meanwhile.
    /**
     * @throws LandingNotChanged
     */
    public function handListedHead(string $project, OpenChange $listed, string $sentByRound): void;

    // False when nothing waited or landed, because a caller must tell a repeat release from a change of state.
    /**
     * @throws LandingNotChanged
     */
    public function release(string $project, ChangeId $change, LandingRelease $why): bool;

    // One decision under the slot lock, so a merge the landing turn records meanwhile is never both reviewed and kept. The exact commit the change's current turn recorded as its clean merge of main keeps the approved head's verdicts, approval and place, so $review does not run and nothing is released. Any other commit, even one with the same parents, runs $review, and then another commit of the change gives its place up; the same commit still has its approval. True when a place was given up. A failing $review fails the call too, so nothing is released for a push the review lane did not take.
    /**
     * @param Closure(): void $review
     *
     * @throws LandingNotChanged
     */
    public function receivePush(PushedCommit $pushed, Closure $review): bool;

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
