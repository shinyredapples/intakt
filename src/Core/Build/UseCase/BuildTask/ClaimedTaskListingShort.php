<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildClaimedTask;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Recoverable, so a build whose task could not be checked against a short listing waits for the next read instead of building a task that may have lost its label, or dropping one that kept it.
final class ClaimedTaskListingShort extends RecoverableMessageHandlingException
{
    public static function of(BuildClaimedTask $claimed): self
    {
        return new self(sprintf('The listing of project "%s" came back short, so the build of issue %d in slot %d comes back later.', $claimed->project, $claimed->issue, $claimed->slot));
    }
}
