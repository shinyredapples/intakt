<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use InvalidArgumentException;

// A share comes from a vendor's readings, which are untrusted input, so one that is negative or not a number fails loudly instead of skewing the median.
final class WeeklyShareOutOfRange extends InvalidArgumentException
{
    public static function of(float $share): self
    {
        return new self(sprintf('A weekly build share of %s is not a measurement.', var_export($share, true)));
    }
}
