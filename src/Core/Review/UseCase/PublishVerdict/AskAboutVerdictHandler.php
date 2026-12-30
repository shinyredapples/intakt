<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\AskAboutVerdict;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;

// Under the change's publication lock, where every request of the change is made and recorded, so two verdicts never post two.
#[AsCommandHandler]
final readonly class AskAboutVerdictHandler
{
    public function __construct(
        private ReviewRounds $rounds,
        private OwnerAsks $ownerAsks,
        private ChangePublications $publications,
    ) {
    }

    public function __invoke(AskAboutVerdict $command): void
    {
        $round = $this->rounds->stored($command->roundId);

        // The round read again under the lock, because a refused head marks it while this message waited.
        $this->publications->whileHeld($round->project(), $round->change(), fn () => $this->ownerAsks->askAboutVerdict($this->rounds->stored($command->roundId), $command));
    }
}
