<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use RuntimeException;

// Thrown instead of looking at the project, because a turn the cache refused would give every later look to the same project and none to the others.
final class ProjectTurnNotKept extends RuntimeException
{
    public static function of(string $project): self
    {
        return new self(sprintf('The turn of the watched project "%s" cannot be kept, the cache in the share directory may not be writable.', $project));
    }
}
