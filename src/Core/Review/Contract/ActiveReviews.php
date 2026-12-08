<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

interface ActiveReviews
{
    // The reviewers a worker is running now; a queued or interrupted one holds no worker, so a deploy need not wait for it.
    public function count(): int;
}
