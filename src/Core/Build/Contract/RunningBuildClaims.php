<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Core\Lanes\Contract\SlotClaim;

interface RunningBuildClaims
{
    // True only while a build of this exact claim runs on the install, so a slot held for parked work, whose build ended or never started, answers false.
    public function isRunning(SlotClaim $claim): bool;
}
