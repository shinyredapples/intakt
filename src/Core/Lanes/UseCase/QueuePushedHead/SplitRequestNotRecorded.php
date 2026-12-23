<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\QueuePushedHead;

use RuntimeException;

final class SplitRequestNotRecorded extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self(sprintf('The ledger did not record the split request of a pushed head past the review size limit: %s', $reason));
    }
}
