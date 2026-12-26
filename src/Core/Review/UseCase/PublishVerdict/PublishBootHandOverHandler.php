<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\PublishBootHandOver;
use Intakt\Core\Watcher\Contract\HandedBackBoot;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Intakt\Plugin\Forge\Contract\ReviewTextHoldsSecret;
use Psr\Log\LoggerInterface;

// Published through the verdict's own path and lock, as the other hand-overs are, so a caller reads it as a final answer and a retry finds what an earlier try posted; a failed write or read is left to Messenger's retries.
#[AsCommandHandler]
final readonly class PublishBootHandOverHandler
{
    public function __construct(
        private PublishedReviews $published,
        private ForgeWrites $forge,
        private ChangePublications $publications,
        private BootHandOvers $handOvers,
        private BootHandOverAnswer $answer,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PublishBootHandOver $command): void
    {
        if (!$this->published->arePublishedFor($command->project, $command->change)) {
            return;
        }

        $this->publications->whileHeld($command->project, $command->change, fn () => $this->publishTheHandOver($command));
    }

    // Read under the lock, so a verdict another worker publishes meanwhile is the later answer this delivery sees.
    private function publishTheHandOver(PublishBootHandOver $command): void
    {
        $handedBack = $this->handOvers->standingFor($command);
        if (!$handedBack instanceof HandedBackBoot) {
            $this->logger->info('The head {head} of {project} no longer waits for a failed boot, so the queued answer is not published.', ['project' => $command->project, 'change' => $command->change, 'head' => $command->head]);

            return;
        }

        try {
            $this->publish($command, $handedBack);
        } catch (ChangeNotFound) {
            // Logged and dropped, because a head of a local branch has no pull request to publish on, and retrying cannot give it one.
            $this->logger->warning('The hand-over of {head} of {project} for its failed boot names no pull request the forge knows, so it is not published.', ['head' => $command->head, 'project' => $command->project]);
        }
    }

    private function publish(PublishBootHandOver $command, HandedBackBoot $handedBack): void
    {
        $change = new ChangeId($command->change);

        try {
            $this->forge->publishVerdict($command->project, $change, $this->answer->of($command, $handedBack));
        } catch (ReviewTextHoldsSecret) {
            $this->logger->warning('The reason {head} of {project} did not boot trips the secret scan, so its hand-over is published without it.', ['head' => $command->head, 'project' => $command->project]);
            $this->forge->publishVerdict($command->project, $change, $this->answer->withoutReason($command, $handedBack));
        }
    }
}
