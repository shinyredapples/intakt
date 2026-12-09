<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Doctrine\DBAL\Exception;
use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Lanes\Contract\ReviewLaneAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface;

final readonly class LookAtHeads
{
    public function __construct(
        private HeadLocks $locks,
        private HeadDecisions $decisions,
        private SettleHeads $settle,
        private ReviewLaneAdmission $reviewLane,
        private LoggerInterface $logger,
    ) {
    }

    public function lookAtDue(WatchedProject $project): void
    {
        $this->locks->whileHoldingDue($project->name, function (array $heads) use ($project): void {
            $decisions = $this->decisions->of($project->name, $heads);
            $this->settle->settleEach($project, $decisions, $this->admittedAmong($project, $decisions));
        });
    }

    // Asked under the change locks and after the CI reads, so only a head this tick decided and holds can be admitted; a lane that cannot answer admits nothing, so no head starts on green CI alone and every other head is still settled.
    /**
     * @param list<HeadDecision> $decisions
     *
     * @return list<AdmittedReviewHead>
     */
    private function admittedAmong(WatchedProject $project, array $decisions): array
    {
        $candidates = array_map(static fn (HeadDecision $decision) => $decision->change, array_values(array_filter($decisions, static fn (HeadDecision $decision): bool => $decision->startsRoundOnceAdmitted())));

        if ([] === $candidates) {
            return [];
        }

        try {
            return $this->reviewLane->admitAmong($project->name, $candidates);
        } catch (Exception|ExceptionInterface|ForgeRateLimited $failure) {
            $this->logger->warning('The review lane could not admit heads, so no round starts in this tick and the heads stay due.', ['project' => $project->name, 'exception' => $failure]);

            return [];
        }
    }
}
