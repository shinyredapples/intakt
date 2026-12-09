<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Doctrine\DBAL\Exception;
use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Lanes\Contract\ReviewLaneAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\OpenChange;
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
            $admitted = $this->admittedAmong($project, $decisions);
            $this->settle->settleEach($project, $this->readAgainWhereAdmittedByAge($project, $decisions, $admitted), $admitted);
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
        $candidates = $this->candidatesAmong($decisions);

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

    /**
     * @param list<HeadDecision> $decisions
     *
     * @return list<OpenChange>
     */
    private function candidatesAmong(array $decisions): array
    {
        $candidates = array_filter($decisions, static fn (HeadDecision $decision): bool => $decision->startsRoundOnceAdmitted());

        return array_values(array_map(static fn (HeadDecision $decision): OpenChange => $decision->change, $candidates));
    }

    // The lane reads CI after this tick's decision, so a rerun that started in between has it admit by age a head the watcher read green; that head keeps its wait, because CI that then turns red must still reach the round it starts.
    /**
     * @param list<HeadDecision>       $decisions
     * @param list<AdmittedReviewHead> $admitted
     *
     * @return list<HeadDecision>
     */
    private function readAgainWhereAdmittedByAge(WatchedProject $project, array $decisions, array $admitted): array
    {
        $byAge = static fn (HeadDecision $decision): bool => array_any($admitted, static fn (AdmittedReviewHead $head): bool => $head->byAge() && $head->admits($project->name, $decision->change));

        return array_map(fn (HeadDecision $decision): HeadDecision => !$decision->readAgainAt instanceof DateTimeImmutable && $byAge($decision) ? $this->decisions->readAgain($decision) : $decision, $decisions);
    }
}
