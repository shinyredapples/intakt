<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\PublishReviewCyclesHandOver;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommentBodies;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Plugin\Forge\Contract\VerdictPublication;
use JsonException;
use Psr\Log\LoggerInterface;

// Published through the verdict's own path and lock, so a caller matching the review status and comment reads the hand-over as a final answer, and a retry finds the comment and the status an earlier try posted; a failed write is left to Messenger's retries.
#[AsCommandHandler]
final readonly class PublishReviewCyclesHandOverHandler
{
    // Fixed wording, because the calling loop matches it (issue #5261).
    private const string DESCRIPTION = 'Review cycles used up (%1$d of %1$d); handed over to the Maintainer';

    public function __construct(
        private PublishedReviews $published,
        private ForgeWrites $forge,
        private ChangePublications $publications,
        private ReviewRounds $rounds,
        private Ledger $ledger,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PublishReviewCyclesHandOver $command): void
    {
        if (!$this->published->arePublishedFor($command->project, $command->change)) {
            return;
        }

        $this->publications->whileHeld($command->project, $command->change, fn () => $this->publishUnlessAnswered($command));
    }

    // Read under the change's publication lock, which every verdict of the change holds, so no verdict lands between this read and the write.
    private function publishUnlessAnswered(PublishReviewCyclesHandOver $command): void
    {
        $handedOver = $this->handOverOf($command);
        if (!$handedOver instanceof RecordedEvent) {
            $this->logger->warning('The hand-over of {head} of {project} at the review cycle limit has no ledger row, so it is not published.', ['head' => $command->head, 'project' => $command->project, 'change' => $command->change]);

            return;
        }

        // Dropped, because a head handed over again since, for a CI run that never started, keeps that path, which publishes nothing.
        if (LedgerEventKind::ReviewCyclesHandedOver !== $handedOver->event->kind) {
            $this->logger->info('The head {head} of {project} was handed over again because its CI never started, so the hand-over at the review cycle limit is not published.', ['head' => $command->head, 'project' => $command->project, 'change' => $command->change]);

            return;
        }

        // Dropped, because a verdict on the head after its hand-over is the answer its caller acts on.
        if ($this->answeredAfter($command, $handedOver)) {
            $this->logger->info('The head {head} of {project} has a verdict published after its hand-over, so the hand-over is not published.', ['head' => $command->head, 'project' => $command->project, 'change' => $command->change]);

            return;
        }

        $inForce = $this->atTheLimitOf($handedOver, $command);
        if ($this->publish($inForce)) {
            $this->record($inForce);
        }
    }

    // Both kinds in append order, so the newest hand-over of the head decides its cause, whichever kind it is.
    private function handOverOf(PublishReviewCyclesHandOver $command): ?RecordedEvent
    {
        $newest = null;
        foreach ($this->ledger->readOfKindsMentioning(new Mentions($command->head), LedgerEventKind::ReviewCyclesHandedOver, LedgerEventKind::CiStartHandedOver) as $recorded) {
            $newest = $this->names($recorded, $command) ? $recorded : $newest;
        }

        return $newest;
    }

    private function names(RecordedEvent $recorded, PublishReviewCyclesHandOver $command): bool
    {
        $payload = $this->payloadOf($recorded);

        return $command->project === ($payload['project'] ?? null) && $command->change === ($payload['change'] ?? null) && $command->head === ($payload['head'] ?? null);
    }

    /**
     * @return array<mixed>
     */
    private function payloadOf(RecordedEvent $recorded): array
    {
        try {
            $payload = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($payload) ? $payload : [];
    }

    // Any spelling of the change, because a hand-over names the change as the lane queued it, and a verdict on its head after the hand-over is the newer answer.
    private function answeredAfter(PublishReviewCyclesHandOver $command, RecordedEvent $handedOver): bool
    {
        $at = $handedOver->recordedAt;

        return array_any($this->rounds->ofEverySpelling($command->project, $command->change), static fn (ReviewRound $round): bool => $command->head === $round->headHash() && ($round->publishedAt() ?? $at) > $at);
    }

    // The limit of the head's newest hand-over row, because a command queued for an earlier hand-over of the head must not publish that one's numbers once the head was handed over again; a row written before hand-overs recorded their limit leaves the command's, which the catch-up took from the operator's confirmed value.
    private function atTheLimitOf(RecordedEvent $handedOver, PublishReviewCyclesHandOver $command): PublishReviewCyclesHandOver
    {
        $limit = $this->payloadOf($handedOver)['limit'] ?? null;

        return is_int($limit) && $limit >= 1 ? new PublishReviewCyclesHandOver($command->project, $command->change, $command->head, $limit) : $command;
    }

    private function publish(PublishReviewCyclesHandOver $command): bool
    {
        $head = new CommitId($command->head);
        $description = sprintf(self::DESCRIPTION, $command->limit);
        $verdict = new PublishedVerdict($head, HeadStatus::Error, $description, LoopReviewComment::headingOf($head).' '.$description, $this->tokenOf($command), new CommentBodies(), null, VerdictPublication::HandOver);

        try {
            return $this->forge->publishVerdict($command->project, new ChangeId($command->change), $verdict);
        } catch (ChangeNotFound) {
            // Logged and dropped, because a head of a local branch has no pull request to publish on, and retrying cannot give it one.
            $this->logger->warning('The hand-over of {head} of {project} at the review cycle limit names no pull request the forge knows, so it is not published.', ['head' => $command->head, 'project' => $command->project]);

            return false;
        }
    }

    // Derived from the handed-over head alone and encoded as a list, so a redelivery finds the comment an earlier try posted and no two heads share a token.
    private function tokenOf(PublishReviewCyclesHandOver $command): ReviewToken
    {
        return new ReviewToken('review-cycles-'.hash('sha256', json_encode([$command->project, $command->change, $command->head], JSON_THROW_ON_ERROR)));
    }

    // Recorded once the forge shows both parts, so the lane's catch-up asks the forge no more about this head; a refused record only costs a later pass a read that finds both parts and writes nothing.
    private function record(PublishReviewCyclesHandOver $command): void
    {
        $payload = json_encode(['project' => $command->project, 'change' => $command->change, 'head' => $command->head, 'limit' => $command->limit], JSON_THROW_ON_ERROR);
        $recorded = $this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewCyclesHandoverPublished, $payload, $command->project));
        if (!$recorded->succeeded()) {
            $this->logger->warning('The published hand-over of {head} of {project} was not recorded, so a later pass reads the forge for it again.', ['head' => $command->head, 'project' => $command->project, 'reason' => $recorded->failure]);
        }
    }
}
