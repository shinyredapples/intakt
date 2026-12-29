<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Budget\Contract\ReviewAdmissionClosed;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Recoverable, and forced as Messenger's default is, so a build queued before a deploy's drain keeps its slot and its message comes back after the retry strategy's delay until the drain is lifted.
final class ClaimedBuildHeldBack extends RecoverableMessageHandlingException
{
    public static function because(BuildClaimedTask $claimed, ReviewAdmissionClosed $refusal): self
    {
        return new self(sprintf('The queued build of issue %d of project "%s" in slot %d does not start now and comes back later: %s', $claimed->issue, $claimed->project, $claimed->slot, $refusal->getMessage()), 0, $refusal);
    }
}
