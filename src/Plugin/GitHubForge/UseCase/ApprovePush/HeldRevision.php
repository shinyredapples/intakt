<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\UseCase\ApprovePush;

use Intakt\Plugin\GitHubForge\Domain\CiScanResult;
use Intakt\Plugin\GitHubForge\Domain\HeldChange;
use Intakt\Plugin\GitHubForge\Domain\TaskIssue;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Kept together, because a decision and its request must be about the same commit, repository and scan.
#[Exclude]
final readonly class HeldRevision
{
    public function __construct(
        public TaskIssue $issue,
        public string $repository,
        public HeldChange $change,
        public CiScanResult $scan,
    ) {
    }
}
