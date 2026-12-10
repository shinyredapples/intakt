<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use NoDiscard;

// Apart from FailedJobs, because a builder controls its branch's workflow and could make a job print what it can reach, so an excerpt leaves the forge only from a throwaway runner (docs/design/05-architecture/14-threat-model.md#ci-log-excerpts).
interface CiFailureExcerpts
{
    // Null whenever no excerpt may go back, a failed read included, because the send-back then carries the count of failed jobs and never waits for a log.
    #[NoDiscard('an excerpt nobody reads sends a red head back with the count alone')]
    public function excerptOf(string $project, ChangeId $change, CommitId $head): ?CiFailureExcerpt;
}
