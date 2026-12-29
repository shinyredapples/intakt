<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\PublishSizeHandOver;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Psr\Log\LoggerInterface;

// Published through the verdict's own path and lock, as the hand-over at the review cycle limit is, so a caller reads it as a final answer and a retry finds what an earlier try posted; a failed write or read is left to Messenger's retries.
#[AsCommandHandler]
final readonly class PublishSizeHandOverHandler
{
    public function __construct(
        private PublishedReviews $published,
        private ForgeWrites $forge,
        private ChangePublications $publications,
        private SizeHandOvers $handOvers,
        private SizeHandOverAnswer $answer,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PublishSizeHandOver $command): void
    {
        if (!$this->published->arePublishedFor($command->project, $command->change)) {
            return;
        }

        $this->publications->whileHeld($command->project, $command->change, fn () => $this->publishTheHandOver($command));
    }

    // Read under the lock, so a verdict another worker publishes meanwhile is the later answer this delivery sees.
    private function publishTheHandOver(PublishSizeHandOver $command): void
    {
        $claim = $this->handOvers->claimToPublish($command);
        if ($claim instanceof SizeHandOverClaim) {
            $this->publish($command, $claim);
        }
    }

    private function publish(PublishSizeHandOver $command, SizeHandOverClaim $claim): void
    {
        try {
            $this->forge->publishVerdict($command->project, new ChangeId($command->change), $this->answer->of($command, $claim));
        } catch (ChangeNotFound) {
            // Logged and dropped, because a head of a local branch has no pull request to publish on, and retrying cannot give it one.
            $this->logger->warning('The hand-over of {head} of {project} for its size names no pull request the forge knows, so it is not published.', ['head' => $command->head, 'project' => $command->project]);
        }
    }
}
