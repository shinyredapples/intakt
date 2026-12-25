<?php

declare(strict_types=1);

namespace Intakt\Core\BranchCleanup\Contract;

// Asked before any other module deletes a branch, so whose branches Intakt may touch is decided in one place.
interface CleanupBounds
{
    public function mayTouch(string $project, string $branch): bool;
}
