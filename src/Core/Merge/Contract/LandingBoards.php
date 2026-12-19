<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

interface LandingBoards
{
    // Read from the landing tables alone, so a page shows the holder and the queue without a forge read.
    public function of(string $project): LandingBoard;
}
