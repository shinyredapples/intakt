<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use RuntimeException;

// Thrown inside the transaction only to roll it back, because an override that has expired must not end a back-off; DoctrineCeilingOverrides catches it itself.
final class CeilingOverrideExpiredDuringWrite extends RuntimeException
{
    public static function rollBack(): self
    {
        return new self('The override expired before its end of the budget back-off committed.');
    }
}
