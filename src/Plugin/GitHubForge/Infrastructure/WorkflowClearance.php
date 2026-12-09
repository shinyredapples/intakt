<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\GitHubForge\Domain\CiScan;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use Intakt\Plugin\GitHubForge\Domain\RunRevision;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Exception\ExceptionInterface;

// The workflow scan of the merge rules over the head's, main's and the merged workflows, read from the project's mirror; a scan that cannot run clears nothing, because a job the scan did not see may hold a secret it prints.
final readonly class WorkflowClearance
{
    public function __construct(
        private BuildCheckout $checkouts,
        private MirrorWorkflows $workflows,
        private CiScan $scan,
        private LoggerInterface $logger,
    ) {
    }

    // Against the base commit a pull request run names, so the merged workflows scanned are the ones that ran; a push run's own workflows are the head's, scanned against main.
    public function clears(string $project, CommitId $head, RunRevision $revision): bool
    {
        try {
            $result = $this->scan->of($this->workflows->of($this->checkouts->mirrorOf($project), $head->hash, $revision->base));
        } catch (BuildCheckoutFailed|CommitNotRead|RepositoryAttributesRefused|ExceptionInterface $failure) {
            $this->logger->warning('The workflow scan of a red head failed, so its CI log is withheld.', ['project' => $project, 'head' => $head->hash, 'reason' => $failure->getMessage()]);

            return false;
        }

        return !$result->isRisky();
    }
}
