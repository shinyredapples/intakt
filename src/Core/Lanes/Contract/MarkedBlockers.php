<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

interface MarkedBlockers
{
    // Intakt's own marks, never the forge's label, because anyone with write access can add that by hand; also of pull requests closed since, because the lane does not hear of a merge.
    /**
     * @return list<MarkedBlocker>
     */
    public function newestOfEachChange(): array;
}
