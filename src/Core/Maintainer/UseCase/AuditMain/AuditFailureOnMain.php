<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\AuditMain;

use DateTimeImmutable;
use Intakt\Core\Lanes\Contract\UntouchedAuditFailures;
use Intakt\Core\Maintainer\Domain\FailingAudit;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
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
        private UntouchedAuditFailures $openHeads,
    ) {
    }

    // Null while neither main's own CI nor two open heads that hold the audit's inputs as main does show a failure, because then nothing says that current main fails it.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     */
    public function of(string $project): ?FailingAudit
    {
        $main = ForgeBranch::mainOf($project, $this->forges);
        $failedAt = $main instanceof ForgeBranch ? $this->latestFailureOn($project, $main) : null;

        return $main instanceof ForgeBranch && $failedAt instanceof DateTimeImmutable ? new FailingAudit($project, $main->head, $failedAt) : null;
    }

    // Main's own CI first, because it is the direct evidence. The open heads next, because main's push can reuse a pull request's pass and stay green after a new advisory.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     */
    private function latestFailureOn(string $project, ForgeBranch $main): ?DateTimeImmutable
    {
        return FailedCiGate::latestOn($main, FailedCiGate::AUDIT, $this->evidence->failedGatesOnBranch($project, $main)) ?? $this->openHeads->latestOn($project, $main);
    }
}
