<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

interface CiStartNudges
{
    // For a head whose push started no run, because a forge can miss a push; the pull request is read once first, so a closed one or one on another head is never written to.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    public function nudge(OpenChange $head): CiStartNudge;
}
