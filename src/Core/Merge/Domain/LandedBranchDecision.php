<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Domain;

// Decided once for a landing, because the forge can report the merge late, after the pull request was told that its branch stays.
enum LandedBranchDecision: string
{
    case Delete = 'delete';
    case Keep = 'keep';
}
