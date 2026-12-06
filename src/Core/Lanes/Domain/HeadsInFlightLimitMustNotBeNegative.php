<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use InvalidArgumentException;

final class HeadsInFlightLimitMustNotBeNegative extends InvalidArgumentException
{
    public static function given(int $heads): self
    {
        return new self(sprintf('The limit on heads in flight must be 0 (off) or more, %d given.', $heads));
    }
}
