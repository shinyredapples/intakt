<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\FileBudgetFollowUp;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Throwable;

// Retried past the transport's few tries, because the findings are on main by then and this task is their only trace.
final class FollowUpNotFiled extends RecoverableMessageHandlingException
{
    private const int RETRY_AFTER_MILLISECONDS = 60_000;

    private const int SHORTEST_RETRY_MILLISECONDS = 1_000;

    public static function because(Throwable $failed, string $change): self
    {
        return new self(sprintf('The follow-up of %s could not be filed: %s', $change, $failed->getMessage()), 0, $failed, self::RETRY_AFTER_MILLISECONDS);
    }

    // At the reset the forge named, because no call of the same pool can be answered before it.
    public static function untilReset(ForgeRateLimited $limit, string $change, DateTimeImmutable $now): self
    {
        $delay = max(self::SHORTEST_RETRY_MILLISECONDS, ($limit->resetsAt->getTimestamp() - $now->getTimestamp()) * 1_000);

        return new self(sprintf('The follow-up of %s waits for the forge\'s rate limit.', $change), 0, $limit, $delay);
    }
}
