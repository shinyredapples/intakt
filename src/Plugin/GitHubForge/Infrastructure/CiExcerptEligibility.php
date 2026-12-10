<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Plugin\GitHubForge\Domain\CiScan;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;

// Because an excerpt reaches a model only when every workflow that could have produced the log was scanned and stays inside the envelope, anything unproven refuses.
final readonly class CiExcerptEligibility
{
    private const string COMMIT_ID = '/\A([0-9a-f]{40}|[0-9a-f]{64})\z/';

    public function __construct(
        private MirrorWorkflows $workflows,
        private MainWorkflowHistory $history,
        private CiScan $scan,
    ) {
    }

    // The run's own head and base, not branch names, so the scan is tied to the revisions the log came from.
    public function allowsAnExcerptOfRun(string $repository, string $runHead, string $runBase): bool
    {
        if (1 !== preg_match(self::COMMIT_ID, $runHead) || 1 !== preg_match(self::COMMIT_ID, $runBase)) {
            return false;
        }

        try {
            $main = $this->workflows->mainOf($repository);

            return $this->history->statesHeldStillSince($repository, $main, $runBase)
                && !$this->scan->of($this->workflows->ofPinned($repository, $main, $runHead))->isRisky();
        } catch (CommitNotRead|RepositoryAttributesRefused) {
            return false;
        }
    }
}
