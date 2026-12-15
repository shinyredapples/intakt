<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

interface CurrentBuildClaims
{
    // Every claim a build slot holds, read only after each admission that took the admission lock before the read has ended, so a claim admitted before a hold committed is never missed.
    /**
     * @return list<SlotClaim>
     */
    public function held(): array;
}
