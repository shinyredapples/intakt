<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\PublishReviewCyclesHandOver;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Psr\Log\LoggerInterface;

// Published through the verdict's own path and lock, so a caller matching the review status and comment reads the hand-over as a final answer, and a retry finds the comment and the status an earlier try posted; a failed write or read is left to Messenger's retries.
#[AsCommandHandler]
final readonly class PublishReviewCyclesHandOverHandler
{
    // Fixed wording, because the calling loop matches it (issue #5261).
    private const string DESCRIPTION = 'Review cycles used up (%1$d of %1$d); handed over to the Maintainer';

    public function __construct(
        private PublishedReviews $published,
        private ForgeWrites $forge,
        private ChangePublications $publications,
        private ReviewCycleHandOvers $handOvers,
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

    // Read under the lock, so a hand-over recorded while an earlier delivery was publishing is the one the next delivery sees.
    private function publishTheNewestHandOver(PublishReviewCyclesHandOver $command): void
    {
        $limit = $this->handOvers->limitToPublish($command);
        if (null !== $limit) {
            $this->publish($command, $limit);
        }
    }

    private function publish(PublishReviewCyclesHandOver $command, int $limit): void
    {
        $head = new CommitId($command->head);
        $description = sprintf(self::DESCRIPTION, $limit);
        // Without repeating its status, so a redelivery that finds both the comment and the status writes nothing, and one cut off after the comment writes only the status (issue #5291).
        $verdict = new PublishedVerdict($head, HeadStatus::Error, $description, LoopReviewComment::headingOf($head).' '.$description, $this->tokenOf($command))->withoutRepeatingItsStatus();

        try {
            $this->forge->publishVerdict($command->project, new ChangeId($command->change), $verdict);
        } catch (ChangeNotFound) {
            // Logged and dropped, because a head of a local branch has no pull request to publish on, and retrying cannot give it one.
            $this->logger->warning('The hand-over of {head} of {project} at the review cycle limit names no pull request the forge knows, so it is not published.', ['head' => $command->head, 'project' => $command->project]);
        }
    }

    // Derived from the handed-over head alone and encoded as a list, so no two heads share a token and every claim of the head shares one; the forge then counts only a comment under it that states this limit (issue #5293), so a redelivery finds the comment an earlier try or the previous release posted at that limit, and a claim at another limit gets one comment stating it.
    private function tokenOf(PublishReviewCyclesHandOver $command): ReviewToken
    {
        return new ReviewToken('review-cycles-'.hash('sha256', json_encode([$command->project, $command->change, $command->head], JSON_THROW_ON_ERROR)));
    }
}
