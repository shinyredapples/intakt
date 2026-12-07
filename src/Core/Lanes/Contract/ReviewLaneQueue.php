<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Doctrine\DBAL\Exception;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

interface ReviewLaneQueue
{
    // Called once per push and outside a caller's transaction, because the queue treats the same head queued after its review as a new turn and retries a lost insert on its own connection.
    /**
     * @throws Exception when the queue write fails; the watcher keeps the head pending and tries again on its next tick
     */
    public function queue(string $project, ChangeId $change, CommitId $head): void;
}
