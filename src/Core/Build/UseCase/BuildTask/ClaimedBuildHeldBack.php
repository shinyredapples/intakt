<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Budget\Contract\ReviewAdmissionClosed;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Recoverable, and forced as Messenger's default is, so a build queued before a deploy's drain keeps its slot and its message comes back until the drain is lifted; KeepRetriesOfHeldBackBuild keeps these returns out of the retry count.
final class ClaimedBuildHeldBack extends RecoverableMessageHandlingException
{
    // Named, because the transport's delay grows with the retry count, which a hold-back leaves as it was. Ten seconds, because a deploy's command runs for seconds to minutes and each return costs only a few reads.
    public const int RETRY_DELAY_MILLISECONDS = 10_000;

    public static function because(BuildClaimedTask $claimed, ReviewAdmissionClosed $refusal): self
    {
        return new self(
            sprintf('The queued build of issue %d of project "%s" in slot %d does not start now and comes back later: %s', $claimed->issue, $claimed->project, $claimed->slot, $refusal->getMessage()),
            previous: $refusal,
            retryDelay: self::RETRY_DELAY_MILLISECONDS,
        );
    }
}
