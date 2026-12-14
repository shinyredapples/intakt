<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

// Kept with a publication, because a split approval can leave an owner-only P1 or P2 open under a success status, so the status alone cannot tell whether the published findings still wait on the owner (issue #5045, decision 3).
enum OwnerFindings: string
{
    case Open = 'open';
    case None = 'none';
}
