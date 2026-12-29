<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

interface AdvisoryAlerts
{
    // As the last look at main found them, so an issue closed since stays until the next look, which comes at most every ten minutes.
    /**
     * @return list<AdvisoryAlert>
     */
    public function standingOldestFirst(): array;
}
