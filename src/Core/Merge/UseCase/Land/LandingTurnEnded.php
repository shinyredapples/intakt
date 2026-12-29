<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use RuntimeException;

final class LandingTurnEnded extends RuntimeException
{
    public static function of(string $project): self
    {
        return new self(sprintf('The landing turn of project %s ended while its job still ran.', $project));
    }
}
