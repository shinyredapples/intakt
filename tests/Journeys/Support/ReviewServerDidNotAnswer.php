<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use RuntimeException;

final class ReviewServerDidNotAnswer extends RuntimeException
{
    public function __construct(int $port, float $seconds, string $output)
    {
        parent::__construct(sprintf('The dashboard on port %d did not answer with the board within %s seconds: %s', $port, $seconds, trim($output)));
    }
}
