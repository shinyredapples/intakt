<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Lanes\Contract\HeadsForReviewers;
use Intakt\Core\Review\Contract\PanelNotConfigured;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Core\Review\Contract\RoundStalls;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\RoundState;
use Symfony\Component\Uid\Uuid;

// Compared by model and over every project, because reviewers on one model share its accounts, so a catch-up of one project could use up the room a live head of another waits for.
final readonly class LiveReviewDemand
{
    public function __construct(
        private EntityManagerInterface $entities,
        private RoundStalls $stalls,
        private HeadsForReviewers $lane,
        private Panels $panels,
        private TierResolver $tiers,
    ) {
    }

    public function waitsFor(ResolvedModel $model): bool
    {
        return $this->inAStartedRound($model) || $this->inTheReviewLane($model);
    }

    // As columns, because a loaded round would bring its whole diff. A round past its wait ceiling is left out, because every door has given it up and it would hold the catch-ups back for good.
    private function inAStartedRound(ResolvedModel $model): bool
    {
        /** @var list<array{id: Uuid, project: string, tier: Tier}> $waiting */
        $waiting = $this->entities->createQuery(sprintf('SELECT round.id AS id, round.subject.project AS project, reviewer.tier AS tier FROM %s reviewer JOIN reviewer.round round WHERE round.state = :collecting AND reviewer.state IN (:unfinished)', RoundReviewer::class))
            ->setParameter('collecting', RoundState::Collecting)
            ->setParameter('unfinished', array_filter(ReviewerState::cases(), static fn (ReviewerState $state): bool => !$state->isFinished()))
            ->getArrayResult();

        return array_any($waiting, fn (array $reviewer): bool => $this->runsOn($model, $reviewer['project'], $reviewer['tier']) && !$this->stalls->pastItsWaitCeiling($reviewer['id']->toRfc4122()));
    }

    // Every reviewer such a head could reach, because its panel is chosen only when its round starts.
    private function inTheReviewLane(ResolvedModel $model): bool
    {
        return array_any(
            [...$this->tiers->projects()],
            fn (string $project): bool => $this->lane->waitIn($project)
                && array_any($this->reviewersOf($project), fn (PanelReviewer $reviewer): bool => $this->runsOn($model, $project, $reviewer->model->tier)),
        );
    }

    /**
     * @return list<PanelReviewer>
     */
    private function reviewersOf(string $project): array
    {
        try {
            return $this->panels->reachableReviewers($project);
        } catch (PanelNotConfigured) {
            return [];
        }
    }

    // False for a tier without a model, because its reviewer can ask no account.
    private function runsOn(ResolvedModel $model, string $project, Tier $tier): bool
    {
        try {
            return $this->tiers->configured($project, $tier)->isTheSameModelAs($model);
        } catch (TierResolutionFailure) {
            return false;
        }
    }
}
