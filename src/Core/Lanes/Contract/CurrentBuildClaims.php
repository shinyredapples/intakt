<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

interface CurrentBuildClaims
{
    // Every claim a slot holds now, read after any claim still in its transaction has committed, so a caller that placed a hold first sees every claim made before that hold.
    /**
     * @return list<SlotClaim>
     */
    public function held(): array;
}
