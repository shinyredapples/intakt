<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use InvalidArgumentException;

final class OwnerWaitCapMustBePositive extends InvalidArgumentException
{
    public static function given(int $heads): self
    {
        return new self(sprintf('The owner-wait cap must allow at least one head, %d given.', $heads));
    }
}
