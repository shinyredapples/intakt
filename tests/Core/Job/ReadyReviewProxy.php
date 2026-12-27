<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;

// An engine that has the release's proxy image, for fixtures that are not about it.
final readonly class ReadyReviewProxy implements ReviewProxy
{
    public function problem(): ?ReviewProxyUnavailable
    {
        return null;
    }

    public function requireReadyFor(string $project): void
    {
    }
}
