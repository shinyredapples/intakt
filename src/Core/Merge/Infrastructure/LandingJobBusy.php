<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Infrastructure;

use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

final class LandingJobBusy extends RecoverableMessageHandlingException
{
    private const int RETRY_AFTER_MILLISECONDS = 5_000;

    public static function of(string $project): self
    {
        return new self(sprintf('Another landing job of project %s still runs.', $project), 0, null, self::RETRY_AFTER_MILLISECONDS);
    }

    public static function whilePushing(string $project): self
    {
        return new self(sprintf('The landing job of project %s is pushing its merge, so its turn cannot end yet; try again when the push is over.', $project), 0, null, self::RETRY_AFTER_MILLISECONDS);
    }
}
