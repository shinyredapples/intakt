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

    // Whether the tier's reviewers go to a review job once a subscription CLI answers them; read from the configuration alone too, but true also for a tier on an API provider, because a substitute can be that CLI.
    public function sendsReviewersToAJob(string $project, Tier $tier): bool;
}
