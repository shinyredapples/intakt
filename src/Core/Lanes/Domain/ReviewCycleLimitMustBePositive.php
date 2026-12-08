<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use InvalidArgumentException;

final class ReviewCycleLimitMustBePositive extends InvalidArgumentException
{
    public static function given(int $cycles): self
    {
        return new self(sprintf('The review cycle limit must allow at least one cycle, %d given.', $cycles));
    }
}
