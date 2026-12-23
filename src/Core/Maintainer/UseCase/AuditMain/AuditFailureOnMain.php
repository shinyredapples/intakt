<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\AuditMain;

use DateTimeImmutable;
use Intakt\Core\Maintainer\Domain\FailingAudit;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\FailedCiGate;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class AuditFailureOnMain
{
    /**
     * @param iterable<ProjectForgeBranches> $forges
     */
    public function __construct(
        #[AutowireIterator(ProjectForgeBranches::class)]
        private iterable $forges,
        private CiGateEvidence $evidence,
    ) {
    }

    // Null while main's own CI shows no audit failure at its current head, because only that is direct evidence about current main.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function of(string $project): ?FailingAudit
    {
        $main = ForgeBranch::mainOf($project, $this->forges);
        $failedAt = $main instanceof ForgeBranch ? FailedCiGate::latestOn($main, FailedCiGate::AUDIT, $this->evidence->failedGatesOnBranch($project, $main)) : null;

        return $main instanceof ForgeBranch && $failedAt instanceof DateTimeImmutable ? new FailingAudit($project, $main->head, $failedAt) : null;
    }
}
