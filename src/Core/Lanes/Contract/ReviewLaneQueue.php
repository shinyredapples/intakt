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

    // Called inside the transaction that records the listing, so a failed removal brings the listing's record back and the next tick removes the entries again.
    /**
     * @param list<ChangeId> $open
     *
     * @throws Exception
     */
    public function forgetClosed(string $project, array $open): void;
}
