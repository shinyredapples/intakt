<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use Intakt\Core\Budget\Contract\StartDecision;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Retried, because a drain, halt or failure back-off holds merges for a while and the head stays approved; the wait ceiling frees the slot if the hold outlasts it.
final class LandingHeld extends RecoverableMessageHandlingException
{
    private const int RETRY_AFTER_MILLISECONDS = 60_000;

    public static function by(StartDecision $decision, string $project): self
    {
        return new self(sprintf('Merges of project %s are held (%s).', $project, $decision->value), 0, null, self::RETRY_AFTER_MILLISECONDS);
    }
}
