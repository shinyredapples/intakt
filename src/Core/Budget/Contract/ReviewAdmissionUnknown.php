<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use RuntimeException;
use Throwable;

// An install-wide fault and not a fault of the head that asked, so a round start treats it as a wait and the head stays due.
final class ReviewAdmissionUnknown extends RuntimeException
{
    public static function because(Throwable $fault): self
    {
        return new self($fault->getMessage(), 0, $fault);
    }
}
