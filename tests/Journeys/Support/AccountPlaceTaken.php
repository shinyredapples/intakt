<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use RuntimeException;

final class AccountPlaceTaken extends RuntimeException
{
    public function __construct(int $place, int $cap)
    {
        parent::__construct(sprintf('The journey could not hold place %d of the account\'s %d, so a worker still holds one and every place it held was given back.', $place, $cap));
    }
}
