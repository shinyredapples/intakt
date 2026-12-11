<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Doctrine\DBAL\Exception;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

interface ReviewLaneQueue
{
    // A failed write throws, and the watcher keeps the head pending and tries again on its next tick. Called once per push and outside a caller's transaction, because the queue treats the same head queued after its review as a new turn and retries a lost insert on its own connection.
    /**
     * @throws Exception
     */
    public function queue(string $project, ChangeId $change, CommitId $head): void;

    // For a head a stale round decided about: queued again only when the change has no entry, and an entry of the same commit is kept as it is, so a newer head queued meanwhile is never replaced. One conditional write, never a read followed by a write; a failed write throws.
    /**
     * @throws Exception
     */
    public function requeueUnlessSuperseded(string $project, ChangeId $change, CommitId $head): void;

    // For a head the watcher sent back (red CI or a failed boot): the lane never offers it again, so its finished mark would hold the install-wide review cap until the next push. Only the entry of exactly this commit, so a newer head keeps its mark; a failed write throws and the watcher settles the head again.
    /**
     * @throws Exception
     */
    public function clearFinishedMark(string $project, ChangeId $change, CommitId $head): void;
}
