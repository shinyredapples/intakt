<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\VerdictPublicationRecovery;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;
use Intakt\Core\ReviewerForLoop\Contract\ProjectModes;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

// The claim and the queue entry are one transaction under the round's row lock (the Doctrine queue shares it), so two passes at one deadline queue one retry and a crash between them loses neither the entry nor the next deadline.
final readonly class RecoverVerdictPublication implements VerdictPublicationRecovery
{
    public function __construct(
        private ProjectModes $modes,
        private ReviewRounds $rounds,
        private ClockInterface $clock,
        private MessageBusInterface $commands,
    ) {
    }

    public function recoverFor(string $project, OpenChange $change): void
    {
        if (ProjectMode::ReviewerForLoop !== $this->modes->of($project)) {
            return;
        }

        $round = $this->rounds->latestJudgedAt($project, $change->id->value, $change->head->hash);
        if ($round instanceof ReviewRound && $this->isOwed($round)) {
            $this->claimAndQueue($round);
        }
    }

    // A replay never publishes, and only a recorded publication counts, because a refused write leaves the forge as it was.
    private function isOwed(ReviewRound $round): bool
    {
        return ReplayMark::Live === $round->replayMark() && !$round->publishedAt() instanceof DateTimeImmutable && $round->publicationRetryIsDue($this->clock->now());
    }

    // Checked again under the lock, because another pass may have claimed it, or a publication recorded, since the read.
    private function claimAndQueue(ReviewRound $round): void
    {
        $this->rounds->withLockedRound($round->id(), function (ReviewRound $locked): void {
            if ($this->isOwed($locked)) {
                $retry = $locked->claimPublicationRetry($this->clock->now());
                $this->commands->dispatch(new PublishVerdict($locked->id()->toRfc4122(), $retry));
            }
        });
    }
}
