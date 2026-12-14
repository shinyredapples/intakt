<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use InvalidArgumentException;

final class ReviewSlotsMustBePositive extends InvalidArgumentException
{
    public static function given(int $slots): self
    {
        return new self(sprintf('The review slots (intakt.lanes.review_slots) must be a whole number of 1 or more, for example 2; by default they are the build slots (intakt.build.slots). %d given.', $slots));
    }
}
