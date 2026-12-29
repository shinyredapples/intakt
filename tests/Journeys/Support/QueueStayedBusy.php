<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use RuntimeException;

final class QueueStayedBusy extends RuntimeException
{
    // The rows and the consumer's state, because a message a consumer took, one nobody takes, one that waits for its retry and a consumer that is gone each have another cause.
    public static function stillOccupied(float $budgetSeconds, QueueRows $rows, string $consumerState): self
    {
        return new self(sprintf('The queue was still occupied after %g seconds (%d delivered, %d available and %d future messages; the consumer %s), so a worker may still write for an earlier round and no round was opened.', $budgetSeconds, $rows->delivered, $rows->available, $rows->future, $consumerState));
    }

    public static function emptiedTooLate(float $budgetSeconds, float $emptyAfterSeconds): self
    {
        return new self(sprintf('The queue was seen empty only after %.3f seconds, later than the %g it may take, so no round was opened.', $emptyAfterSeconds, $budgetSeconds));
    }
}
