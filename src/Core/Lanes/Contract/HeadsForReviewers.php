<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use NoDiscard;

interface HeadsForReviewers
{
    // True while a head of the project whose CI finished waits in the review lane for its round to start; a head handed over waits for the Maintainer and counts for no reviewer.
    #[NoDiscard]
    public function waitIn(string $project): bool;
}
