<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\CommitId;

// The published verdict of one exact head, because a retry may start a fresh round only on a head whose verdict the forge never took or took as an error.
interface ReviewRetries
{
    // Read from the database on every call, so a caller that holds the change's publications sees the verdict a publication committed just before.
    public function verdictAt(string $project, string $change, CommitId $head): HeadVerdict;
}
