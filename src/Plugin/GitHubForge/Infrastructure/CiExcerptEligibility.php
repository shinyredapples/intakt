<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Intakt\Plugin\GitHubForge\Domain\CiRunRevisions;
use Intakt\Plugin\GitHubForge\Domain\CiScan;
use Intakt\Plugin\GitHubForge\Domain\CiWorkflows;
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

    // Before the log is downloaded, because a refusal known from the revisions alone must cost no log request; the pinned merge of main and the head stands in for the merge the log will name.
    public function allowsALogOfRun(string $repository, CommitId $head, CommitId $base): bool
    {
        try {
            $head = $this->commits->exact($repository, $head);
            $main = new CommitId($this->workflows->mainOf($repository));
            $base = $this->commits->exact($repository, $base);

            return $this->history->statesHeldStillSince($repository, $main, $base)
                && $this->staysInTheEnvelope($this->workflows->ofPinned($repository, $main->hash, $head->hash));
        } catch (CommitIdMalformed|CommitNotRead|RepositoryAttributesRefused) {
            return false;
        }
    }

    // The run's own head, base and the merge commit it checked out, not branch names, so the scan is tied to the revisions the log came from.
    public function allowsAnExcerptOfRun(string $repository, CiRunRevisions $run): bool
    {
        try {
            $head = $this->commits->exact($repository, new CommitId($run->head));
            $main = new CommitId($this->workflows->mainOf($repository));
            $base = $this->commits->exact($repository, new CommitId($run->base));
            $this->commits->exact($repository, new CommitId($run->merge));

            // The run's merge as well, because main may have taken the head since in a merge that kept main's workflows, so the merge with main can differ from what ran.
            return $this->history->statesHeldStillSince($repository, $main, $base)
                && $this->staysInTheEnvelope($this->workflows->ofPinned($repository, $main->hash, $head->hash))
                && $this->staysInTheEnvelope($this->workflows->ofRunMerge($repository, $run));
        } catch (CommitIdMalformed|CommitNotRead|RepositoryAttributesRefused) {
            return false;
        }
    }

    private function staysInTheEnvelope(CiWorkflows $workflows): bool
    {
        return !$this->scan->of($workflows)->isRisky();
    }
}
