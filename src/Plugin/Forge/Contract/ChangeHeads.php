<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

interface ChangeHeads
{
    // One change and no listing, so a forge's listing pace never holds it back.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function isHeadOf(string $project, ChangeId $change, CommitId $head): bool;
}
