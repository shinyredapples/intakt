<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Closure;
use Intakt\Core\Lanes\Contract\SlotClaim;

interface ClaimedBuilds
{
    // True once the claim's build ran to its end or was given up, so no delivery builds the claim again.
    public function hasEnded(SlotClaim $claim): bool;

    // Ends the claim and runs the release in one transaction, so a build message that arrives later builds nothing. Does neither while a build of the claim's task runs, or once the claim ended.
    /**
     * @param Closure(): void $release
     */
    public function endUnlessBuilding(SlotClaim $claim, Closure $release): void;
}
