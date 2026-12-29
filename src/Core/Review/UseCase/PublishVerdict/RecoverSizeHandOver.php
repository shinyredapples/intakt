<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\PublishSizeHandOver;
use Intakt\Core\Review\Contract\SizeHandOverRecovery;
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;
use Intakt\Core\ReviewerForLoop\Contract\ProjectModes;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\PublishedAnswers;
use Symfony\Component\Messenger\MessageBusInterface;

// Only schedules, and only after reading the forge, so a head that shows its comment and status costs a read and no queue entry; the delivery decides again under the publication lock, so what this pass saw may be stale without a wrong write.
final readonly class RecoverSizeHandOver implements SizeHandOverRecovery
{
    public function __construct(
        private ProjectModes $modes,
        private SizeHandOvers $handOvers,
        private SizeHandOverAnswer $answer,
        private PublishedAnswers $shown,
        private MessageBusInterface $commands,
    ) {
    }

    public function recoverFor(string $project, OpenChange $change): void
    {
        if (ProjectMode::ReviewerForLoop !== $this->modes->of($project)) {
            return;
        }

        $handOver = new PublishSizeHandOver($project, $change->id->value, $change->head->hash);
        $claim = $this->handOvers->claimToCatchUp($handOver);
        if ($claim instanceof SizeHandOverClaim && !$this->shown->arePublished($change->id, $this->answer->of($handOver, $claim))) {
            $this->commands->dispatch($handOver);
        }
    }
}
