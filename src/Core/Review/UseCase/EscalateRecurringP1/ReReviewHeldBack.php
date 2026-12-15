<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\EscalateRecurringP1;

use Intakt\Core\Budget\Contract\ReviewAdmissionClosed;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Recoverable, and forced as Messenger's default is, so the rejection's escalation comes back after the retry strategy's delay, as long as the deploy holds rounds back, and then starts the re-review it still owes.
final class ReReviewHeldBack extends RecoverableMessageHandlingException
{
    public static function because(ReviewAdmissionClosed $closed): self
    {
        return new self($closed->getMessage(), 0, $closed);
    }
}
