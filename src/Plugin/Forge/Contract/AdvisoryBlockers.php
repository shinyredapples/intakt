<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// One open issue per project and set of advisories, labelled as a blocker, so the same finding seen again stays one thing to repair.
interface AdvisoryBlockers
{
    // Returns the number of the open issue, found or filed, and takes the one recorded for the same set (null for none). A lookup that fails files nothing, because a missed open issue would be filed a second time.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    public function fileOnce(string $project, AdvisoryBlocker $blocker, ?int $recorded): int;

    // True also for an issue that is no longer in the repository, because nobody can close it there any more.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function isClosed(string $project, int $issue): bool;
}
