<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Budget\Contract\RoundAdmission;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Budget\Contract\StartRefused;
use Intakt\Core\Platform\Contract\AsCommandHandler;

#[AsCommandHandler]
final readonly class RunReviewRoundHandler
{
    public function __construct(
        private RoundOpening $opening,
        private StartGuard $guard,
        private RoundAdmission $admission,
    ) {
    }

    // Returns the id of the round because it names the rows and ledger events a caller reads back. Opened inside the admission, so a drained deploy never runs its command beside a round it did not count.
    public function __invoke(RunReviewRound $command): string
    {
        return $this->admission->whileAdmitted(function () use ($command): string {
            $this->refuseWhileStartsWait();

            return $this->opening->open($command);
        });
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
