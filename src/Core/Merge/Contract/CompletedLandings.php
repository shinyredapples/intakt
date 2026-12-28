<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

interface CompletedLandings
{
    // The whole project in one answer, because a caller that asked for each change would read every landing of the project again each time.
    /**
     * @return list<ChangeLanded>
     */
    public function in(string $project): array;
}
