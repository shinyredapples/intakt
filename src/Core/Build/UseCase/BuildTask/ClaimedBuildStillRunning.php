<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildClaimedTask;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Recoverable, so a copy handed out again while the build runs is not acknowledged as done: Messenger queues it again after the delay, and if the running worker dies, that copy finds the lock free and builds the task.
final class ClaimedBuildStillRunning extends RecoverableMessageHandlingException
{
    // Ten minutes, because a build runs for minutes to hours and every return of the copy only finds the lock held again.
    public const int RETRY_DELAY_MILLISECONDS = 600_000;

    public static function of(BuildClaimedTask $claimed): self
    {
        return new self(sprintf('The build of issue %d of project "%s" in slot %d is still running, so this copy of its message comes back later.', $claimed->issue, $claimed->project, $claimed->slot), retryDelay: self::RETRY_DELAY_MILLISECONDS);
    }
}
