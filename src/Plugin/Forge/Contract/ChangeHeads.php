<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

interface ChangeHeads
{
    // A read of the one change and no listing, so a forge that paces its listings never holds this check back; asked only to confirm that a cancelled head is still its change's.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function isHeadOf(string $project, ChangeId $change, CommitId $head): bool;
}
