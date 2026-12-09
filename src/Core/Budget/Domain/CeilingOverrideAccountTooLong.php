<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use Intakt\Core\Platform\Contract\ReportableFailure;
use InvalidArgumentException;

// Refused before the insert, because MySQL outside strict mode would cut the name to the column and store the override for another account.
final class CeilingOverrideAccountTooLong extends InvalidArgumentException implements ReportableFailure
{
    public static function over(int $length): self
    {
        return new self(sprintf('The account name is longer than %d characters, the most Intakt can store; nothing was recorded.', $length));
    }
}
