<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Retried, because a drain, halt, failure back-off, forge rate limit, publication of the pull request or CI on the merged head holds the landing for a while and the head stays approved; the wait ceiling frees the slot if the hold outlasts it.
final class LandingHeld extends RecoverableMessageHandlingException
{
    private const int RETRY_AFTER_MILLISECONDS = 60_000;

    private const int SHORTEST_RETRY_MILLISECONDS = 1_000;

    public static function by(StartDecision $decision, string $project): self
    {
        return new self(sprintf('Merges of project %s are held (%s).', $project, $decision->value), 0, null, self::RETRY_AFTER_MILLISECONDS);
    }

    // A retry instead of a wait inside the worker, because CI runs for minutes and other projects need the worker.
    public static function untilTheMergedHeadIsDecided(string $project): self
    {
        return new self(sprintf('The merged head of project %s waits for its CI.', $project), 0, null, self::RETRY_AFTER_MILLISECONDS);
    }

    // Main may still move, because a push whose answer was lost can arrive late, so the head keeps the slot and main is read again.
    public static function untilMainAnswers(string $project): self
    {
        return new self(sprintf('The push to main of project %s has no answer yet.', $project), 0, null, self::RETRY_AFTER_MILLISECONDS);
    }

    // Not refused, because the publication that holds the lock ends soon and says nothing about the head.
    public static function untilTheOwnersAnswersAreRecorded(string $project): self
    {
        return new self(sprintf('The landing of project %s waits until the owner\'s newest answers can be recorded.', $project), 0, null, self::RETRY_AFTER_MILLISECONDS);
    }

    // At the reset the forge named, because no read of the same pool can be answered before it (docs/design/05-architecture/08-merge.md, rate-limit aware).
    public static function untilReset(ForgeRateLimited $limit, string $project, DateTimeImmutable $now): self
    {
        $delay = max(self::SHORTEST_RETRY_MILLISECONDS, ($limit->resetsAt->getTimestamp() - $now->getTimestamp()) * 1_000);

        return new self(sprintf('The landing reads of project %s wait for the forge\'s rate limit.', $project), 0, $limit, $delay);
    }
}
