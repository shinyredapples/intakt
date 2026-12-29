<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

use Intakt\Core\Ai\Contract\Tier;

// Asked before a review starts, because a review job without the release's egress proxy image fails, and every reviewer of the round with it (#6051).
interface ReviewProxy
{
    // Only reads, so a page can ask on every load; null when no project reviews in a job.
    public function problem(): ?ReviewProxyUnavailable;

    // Asked with the tiers the reviewers themselves run on, because the project's configuration can name others: a panel rule adds a reviewer to some changes only, and a queued reviewer keeps its tier when the panel changes. Never builds the image itself, because a caller may hold a lock or a transaction; a missing image is built by a queue worker instead.
    /**
     * @throws ReviewProxyUnavailable
     */
    public function requireReadyFor(string $project, Tier ...$tiers): void;

    // For a caller that does not know the change's panel yet, so it refuses only when no panel of the project could review without the image.
    /**
     * @throws ReviewProxyUnavailable
     */
    public function requireReadyForEveryPanelOf(string $project): void;

    // For a caller whose transaction the refusal rolled back, because the build queued with the refusal went with it.
    public function queueBuildAfter(ReviewProxyUnavailable $refusal): void;
}
