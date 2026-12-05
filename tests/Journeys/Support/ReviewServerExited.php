<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use RuntimeException;

final class ReviewServerExited extends RuntimeException
{
    public function __construct(int $port, string $output)
    {
        parent::__construct(sprintf('The dashboard on port %d exited before it answered: %s', $port, trim($output)));
    }
}
