<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use NoDiscard;

// Apart from HeadChecks, because a red head goes back with the number of its failed jobs only when the workflow scan does not clear its runners (docs/design/05-architecture/14-threat-model.md#ci-log-excerpts).
interface FailedJobs
{
    // Only runs of this exact head that list this pull request count, because a run of another pull request on the same head must not hide or add a failure.
    /**
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    #[NoDiscard('a count nobody reads sends a red head back without its failed jobs')]
    public function countOf(string $project, ChangeId $change, CommitId $head): int;

    // An excerpt only when the workflow scan clears the run it comes from, because a job of an unscanned workflow may print what its runner can reach; anything unproven leaves the excerpt null, never the count.
    /**
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    #[NoDiscard('a result nobody reads sends a red head back without its failed jobs')]
    public function resultOf(string $project, ChangeId $change, CommitId $head): FailedJobsResult;
}
