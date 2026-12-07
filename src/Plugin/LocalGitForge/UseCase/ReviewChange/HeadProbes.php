<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\ReviewChange;

use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeCanary;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\LocalGitForge\Infrastructure\CommitSnapshots;
use Intakt\Plugin\LocalGitForge\UseCase\RunProbe\ProbeRun;
use Psr\Log\LoggerInterface;
use Throwable;

// Runs Intakt's canary at the reviewed head with the base's harness, so the probes line reports the probe path a reviewer's probes would take; it never throws, because the line only reports a review that already ended.
final readonly class HeadProbes
{
    public function __construct(
        private ContainerEngine $engine,
        private ProbeRun $probes,
        private LoggerInterface $logger,
        private CommitSnapshots $snapshots = new CommitSnapshots(),
    ) {
    }

    // Read from whether the variable is left empty, not from isConfigured(), so a refused value still prints the review it failed instead of ending the command.
    // At the head the review read, not the branch's head now, because a push during the review must not make the line describe another commit than the verdict.
    public function at(ReviewChangeInput $input, CommitId $head): ProbeAvailability
    {
        if ($this->engine->isLeftEmpty()) {
            return ProbeAvailability::Unavailable;
        }

        try {
            $canary = $this->canaryAt($input, $head);
            // Boundary: records a head or base the canary could not read as a failed canary, because the probes line must not end the command that prints the review.
        } catch (Throwable $failure) {
            $this->logger->warning('The canary probe could not run at the head, so probes are reported unavailable.', ['exception' => $failure]);

            return ProbeAvailability::CanaryFailed;
        }

        return null === ProbeCanary::failureOf($canary) ? ProbeAvailability::Available : ProbeAvailability::CanaryFailed;
    }

    private function canaryAt(ReviewChangeInput $input, CommitId $head): ProbeOutcome
    {
        $source = new ChangeSource($input->repository, $input->base);
        $forge = $this->snapshots->forgeFor($source);

        return $this->probes->of(new RunProbe(new BootAt($source, $head), $forge->baseCommit(), ProbeCanary::file(), ProbeBudget::forOneReview()));
    }
}
