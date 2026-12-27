<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

// Asked before a review starts, because a review job without the release's egress proxy image fails, and every reviewer of the round with it (#6051).
interface ReviewProxy
{
    // Only reads, so a page can ask on every load; null when no project reviews in a job.
    public function problem(): ?ReviewProxyUnavailable;

    // Never builds the image itself, because a caller may hold a lock or a transaction; a missing image is built by a queue worker instead. A project whose reviewers run in no job is always ready.
    /**
     * @throws ReviewProxyUnavailable
     */
    public function requireReadyFor(string $project): void;
}
