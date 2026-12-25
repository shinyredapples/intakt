<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\FinishLanding;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Throwable;

// Retried, because the forge follows a move of main after a while and a worker must not sleep until it does.
final class LandingUnfinished extends RecoverableMessageHandlingException
{
    private const int RETRY_AFTER_MILLISECONDS = 60_000;

    private const int BUSY_RETRY_MILLISECONDS = 5_000;

    private const int SHORTEST_RETRY_MILLISECONDS = 1_000;

    public static function whileMainIsUndecided(string $project): self
    {
        return new self(sprintf('A push to main of project %s has no answer yet.', $project), 0, null, self::RETRY_AFTER_MILLISECONDS);
    }

    public static function untilReportedMerged(string $change): self
    {
        return new self(sprintf('The forge does not report %s merged yet.', $change), 0, null, self::RETRY_AFTER_MILLISECONDS);
    }

    public static function whileAnotherRuns(string $project): self
    {
        return new self(sprintf('Another job finishes a landing of project %s or closes its task.', $project), 0, null, self::BUSY_RETRY_MILLISECONDS);
    }

    public static function because(Throwable $failed, string $project): self
    {
        return new self(sprintf('A landing of project %s could not be finished: %s', $project, $failed->getMessage()), 0, $failed, self::RETRY_AFTER_MILLISECONDS);
    }

    // At the reset the forge named, because no call of the same pool can be answered before it.
    public static function untilReset(ForgeRateLimited $limit, string $project, DateTimeImmutable $now): self
    {
        $delay = max(self::SHORTEST_RETRY_MILLISECONDS, ($limit->resetsAt->getTimestamp() - $now->getTimestamp()) * 1_000);

        return new self(sprintf('Finishing a landing of project %s waits for the forge\'s rate limit.', $project), 0, $limit, $delay);
    }
}
