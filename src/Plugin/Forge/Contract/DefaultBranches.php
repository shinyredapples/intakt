<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Apart from ForgeBranches, because blocker detection needs only main's current head each tick, and listing every branch for it would cost a page per hundred branches.
interface DefaultBranches
{
    // Null for a project that does not live on this forge, because a project on another forge has no runs here to read.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function pinnedOf(string $project): ?ForgeBranch;
}
