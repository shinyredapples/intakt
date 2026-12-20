<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\PublishReviewCyclesHandOver;
use Intakt\Core\Review\Contract\ReviewCycleRecovery;
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;
use Intakt\Core\ReviewerForLoop\Contract\ProjectModes;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\PublishedAnswers;
use Symfony\Component\Messenger\MessageBusInterface;

// Only schedules, and only after reading the forge, so a head that shows its comment and status costs a read and no queue entry; the delivery rereads the head, the change and the ledger under the publication lock, so what this pass saw may be stale without a wrong write.
final readonly class RecoverReviewCyclesHandOver implements ReviewCycleRecovery
{
    public function __construct(
        private ProjectModes $modes,
        private ReviewCycleHandOvers $handOvers,
        private ReviewCycleAnswer $answer,
        private LaterVerdicts $rounds,
        private PublishedAnswers $shown,
        private MessageBusInterface $commands,
    ) {
    }

    // A head handed over because its CI never started keeps its own path: its newest claim is not a cycle one.
    public function recoverFor(string $project, OpenChange $change): void
    {
        if (ProjectMode::ReviewerForLoop !== $this->modes->of($project)) {
            return;
        }

        $asked = new PublishReviewCyclesHandOver($project, $change->id->value, $change->head->hash, 0);
        $claim = $this->claimOf($asked);
        if ($claim instanceof ReviewCycleClaim && !$this->rounds->publishedSince($project, $change->id->value, $change->head->hash, $claim->handedOverAt) && !$this->shown->arePublished($change->id, $this->answer->of($asked, $claim->limit))) {
            $this->commands->dispatch(new PublishReviewCyclesHandOver($project, $change->id->value, $change->head->hash, $claim->limit));
        }
    }

    private function claimOf(PublishReviewCyclesHandOver $asked): ?ReviewCycleClaim
    {
        $newest = $this->handOvers->newestCycleClaimOf($asked);

        return $newest instanceof RecordedEvent ? $this->handOvers->claimOf($newest, $asked) : null;
    }
}
