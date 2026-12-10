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

    // Only the entry of exactly this commit, so a newer head queued meanwhile keeps its own mark; for a head that went back (red CI or a failed boot), which the lane is never offered again and whose mark would keep holding the review cap.
    /**
     * @throws Exception
     */
    public function clearFinishedMark(string $project, ChangeId $change, CommitId $head): void;

    // For a pull request the forge no longer lists as open, whose entry would otherwise keep holding the review cap.
    /**
     * @throws Exception
     */
    public function removeClosed(string $project, ChangeId $change): void;
}
