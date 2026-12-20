<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\PublishReviewCyclesHandOver;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Psr\Log\LoggerInterface;

// Published through the verdict's own path and lock, so a caller matching the review status and comment reads the hand-over as a final answer, and a retry finds the comment and the status an earlier try posted; a failed write or read is left to Messenger's retries.
#[AsCommandHandler]
final readonly class PublishReviewCyclesHandOverHandler
{
    public function __construct(
        private PublishedReviews $published,
        private ForgeWrites $forge,
        private ChangePublications $publications,
        private ReviewCycleHandOvers $handOvers,
        private ReviewCycleAnswer $answer,
        private LaterVerdicts $rounds,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PublishReviewCyclesHandOver $command): void
    {
        if (!$this->published->arePublishedFor($command->project, $command->change)) {
            return;
        }

        $this->publications->whileHeld($command->project, $command->change, fn () => $this->publishTheNewestHandOver($command));
    }

    // Read under the lock, so a hand-over recorded while an earlier delivery was publishing is the one the next delivery sees, and a verdict published since the hand-over is the later answer.
    private function publishTheNewestHandOver(PublishReviewCyclesHandOver $command): void
    {
        $claim = $this->handOvers->claimToPublish($command);
        if (!$claim instanceof ReviewCycleClaim) {
            return;
        }

        if ($this->rounds->publishedSince($command->project, $command->change, $command->head, $claim->handedOverAt)) {
            $this->logger->info('A verdict of {head} was published after its hand-over at the review cycle limit, so the hand-over is not published.', ['head' => $command->head, 'project' => $command->project, 'change' => $command->change]);

            return;
        }

        $this->publish($command, $claim->limit);
    }

    private function publish(PublishReviewCyclesHandOver $command, int $limit): void
    {
        try {
            $this->forge->publishVerdict($command->project, new ChangeId($command->change), $this->answer->of($command, $limit));
        } catch (ChangeNotFound) {
            // Logged and dropped, because a head of a local branch has no pull request to publish on, and retrying cannot give it one.
            $this->logger->warning('The hand-over of {head} of {project} at the review cycle limit names no pull request the forge knows, so it is not published.', ['head' => $command->head, 'project' => $command->project]);
        }
    }
}
