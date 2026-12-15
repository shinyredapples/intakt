<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

interface CliCallSites
{
    // Read from the configuration alone, so no engine, account or CLI is touched; empty for a tier that does not map to a subscription CLI.
    /**
     * @return list<CliCallSite>
     */
    public function of(string $project, Tier $tier): array;
}
