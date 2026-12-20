<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

use RuntimeException;
use Throwable;

// One failure for every way a landing change can fail (the database, the ledger, the landing job's queue), so a caller outside the module catches it without knowing how the module stores, records or queues; the slot was left as it was.
final class LandingNotChanged extends RuntimeException
{
    public static function of(string $project, Throwable $failure): self
    {
        return new self(sprintf('The landing slot of project "%s" was left as it was: %s', $project, $failure->getMessage()), previous: $failure);
    }
}
