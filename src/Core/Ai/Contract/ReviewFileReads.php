<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use Intakt\Core\Git\Contract\Paths;

// Answered from the CLI's own events, never from the model's text, so a reviewer cannot claim a file it never opened; the caller names the tool that reads one file, because only the review module knows which of the server's tools that is.
interface ReviewFileReads
{
    public function filesReadThrough(ReviewServerAccess $access, string $tool): Paths;
}
