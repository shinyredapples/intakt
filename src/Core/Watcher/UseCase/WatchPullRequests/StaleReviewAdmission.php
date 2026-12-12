<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Plugin\Forge\Contract\OpenChange;
use RuntimeException;

final class StaleReviewAdmission extends RuntimeException
{
    public static function for(string $project, OpenChange $change): self
    {
        return new self(sprintf('The review lane no longer admits head "%s" of change "%s" in project "%s", so its round is not started.', $change->head->hash, $change->id->value, $project));
    }
}
