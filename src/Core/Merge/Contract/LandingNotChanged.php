<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

use RuntimeException;
use Throwable;

// One exception keeps callers independent of the database, ledger and job queue. A failure rolls back the slot change.
final class LandingNotChanged extends RuntimeException
{
    public static function of(string $project, Throwable $failure): self
    {
        return new self(sprintf('The landing slot of project "%s" was left as it was: %s', $project, $failure->getMessage()), previous: $failure);
    }
}
