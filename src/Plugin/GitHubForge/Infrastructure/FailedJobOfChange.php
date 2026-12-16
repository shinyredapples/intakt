<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiState;

// The job as the count listed it, with the run it belongs to, so the excerpt is cut from a job the count counted without a second listing.
final readonly class FailedJobOfChange
{
    /**
     * @param array<mixed> $run
     * @param array<mixed> $job
     */
    public function __construct(
        public string $project,
        public ChangeId $change,
        public CiState $ci,
        public array $run,
        public array $job,
    ) {
    }
}
