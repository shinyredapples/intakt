<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Closure;
use Intakt\Core\Lanes\Contract\SlotClaim;

interface ClaimedBuilds
{
    // True once the claim's build ran to its end or was given up, so no delivery builds the claim again.
    public function hasEnded(SlotClaim $claim): bool;

    // Runs the step under the lock every build of the claim's task runs under, so meanwhile no build starts or ends and no other step decides about the claim. Does not run it while that lock is held.
    /**
     * @param Closure(): void $step
     */
    public function unlessBuilding(SlotClaim $claim, Closure $step): void;

    // Ends the claim and runs the release in one transaction, so a build message that arrives later builds nothing. Does neither once the claim ended. Call it only within unlessBuilding().
    /**
     * @param Closure(): void $release
     */
    public function endWith(SlotClaim $claim, Closure $release): void;
}
