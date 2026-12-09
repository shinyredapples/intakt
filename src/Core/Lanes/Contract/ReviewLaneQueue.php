<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Doctrine\DBAL\Exception;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

interface ReviewLaneQueue
{
    // A failed write throws, and the watcher keeps the head pending and tries again on its next tick. Called once per push, and again for a head whose round went stale on that head, always outside a caller's transaction, because the queue treats the same head queued after its review as a new turn and retries a lost insert on its own connection.
    /**
     * @throws Exception
     */
    public function queue(string $project, ChangeId $change, CommitId $head): void;

    // For a head whose round went stale on that head: queued only while the change has no entry, so a newer head a listing queued meanwhile is never replaced. Outside a caller's transaction, like queue().
    /**
     * @throws Exception
     */
    public function queueAgainUnlessReplaced(string $project, ChangeId $change, CommitId $head): void;

    // For a head that goes back (red CI or a failed boot): only the entry holding exactly that commit loses its finished mark, so it stops holding the review cap until a look finds its CI finished again.
    /**
     * @throws Exception
     */
    public function clearFinished(string $project, ChangeId $change, CommitId $head): void;

    // For a closed pull request the watcher forgets: its entry leaves the lane, so it holds neither a wait nor the review cap.
    /**
     * @throws Exception
     */
    public function forget(string $project, ChangeId $change): void;
}
