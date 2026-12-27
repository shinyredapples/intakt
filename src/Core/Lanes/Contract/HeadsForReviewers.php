<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use NoDiscard;

interface HeadsForReviewers
{
    // Only a head whose CI finished and that was not handed over, because a round starts after CI and a head handed over waits for the Maintainer, so neither of the others needs a reviewer now.
    #[NoDiscard]
    public function waitIn(string $project): bool;
}
