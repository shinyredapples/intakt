<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use NoDiscard;

// The catch-up reviews handed to the Maintainer, because Intakt starts no run of its own once the retry failed too.
interface FailedCatchUps
{
    /**
     * @return list<FailedCatchUp>
     */
    public function handedOver(): array;

    // False when no hand-over stands for that run, because it was answered already or the catch-up went on since.
    /**
     * @throws CatchUpRunNotRequested
     */
    #[NoDiscard]
    public function requestRunAfter(string $failedRun): bool;
}
