<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Budget\Contract\StartRefused;
use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\PanelReviewer;

#[AsCommandHandler]
final readonly class RunReviewRoundHandler
{
    public function __construct(
        private RoundOpening $opening,
        private StartGuard $guard,
        private ReviewProxy $proxy,
    ) {
    }

    // Returns the id of the round because it names the rows and ledger events a caller reads back.
    /**
     * @throws ReviewProxyUnavailable
     */
    public function __invoke(RunReviewRound $command): string
    {
        $this->refuseWhileStartsWait();
        // Here, where every door's start ends up, because a round opened without the image would only fail its reviewers; for this round's own panel, because one without a reviewer in a job needs no image.
        $this->proxy->requireReadyFor($command->target->subject->project, ...array_map(static fn (PanelReviewer $reviewer): Tier => $reviewer->model->tier, $command->panel->reviewers));

        return $this->opening->open($command);
    }

    // Refused before the round is stored, because a round opened offline would only queue reviewers that wait; the caller learns it at once and stores nothing.
    private function refuseWhileStartsWait(): void
    {
        $decision = $this->guard->decideRound();

        if (!$decision->admits()) {
            throw new StartRefused($decision);
        }
    }
}
