<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

// Asked after the signing gave the head its id and before the remote write, because whoever reads the branch right after the push must find the head claimed already.
interface PushedHeadClaim
{
    /**
     * @throws BranchNotPushed
     */
    public function claim(string $head): void;
}
