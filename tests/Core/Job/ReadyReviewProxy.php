<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;

// Always ready, because most fixtures that start a round are not about the proxy image.
final readonly class ReadyReviewProxy implements ReviewProxy
{
    public function problem(): ?ReviewProxyUnavailable
    {
        return null;
    }

    public function requireReadyFor(string $project, Tier ...$tiers): void
    {
    }

    public function requireReadyForEveryPanelOf(string $project): void
    {
    }

    public function queueBuildAfter(ReviewProxyUnavailable $refusal): void
    {
    }
}
