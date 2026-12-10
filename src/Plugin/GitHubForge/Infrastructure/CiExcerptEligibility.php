<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Intakt\Plugin\GitHubForge\Domain\CiScan;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;

// Because an excerpt reaches a model only when every workflow that could have produced the log was scanned and stays inside the envelope, anything unproven refuses.
final readonly class CiExcerptEligibility
{
    public function __construct(
        private MirrorWorkflows $workflows,
        private MirrorCommits $commits,
        private MainWorkflowHistory $history,
        private CiScan $scan,
    ) {
    }

    // The run's own head and base, not branch names, so the scan is tied to the revisions the log came from.
    public function allowsAnExcerptOfRun(string $repository, string $runHead, string $runBase): bool
    {
        try {
            $head = $this->commits->exact($repository, new CommitId($runHead));
            $main = new CommitId($this->workflows->mainOf($repository));

            return $this->history->statesHeldStillSince($repository, $main, new CommitId($runBase))
                && !$this->scan->of($this->workflows->ofPinned($repository, $main->hash, $head->hash))->isRisky();
        } catch (CommitIdMalformed|CommitNotRead|RepositoryAttributesRefused) {
            return false;
        }
    }
}
