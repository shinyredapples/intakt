<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\UseCase\ApprovePush;

use Intakt\Plugin\GitHubForge\Domain\CiScanResult;
use Intakt\Plugin\GitHubForge\Domain\HeldChange;
use Intakt\Plugin\GitHubForge\Domain\TaskIssue;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One commit of an issue's change that a push is decided about, with the git directory that holds it and what the scan found.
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
