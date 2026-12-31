<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\VerdictPublished;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewTextHoldsSecret;
use Intakt\Plugin\Forge\Contract\RoundStatusMirror;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

// The mode and the hand-over are read here and not when the round is queued, so a project switched to or from reviewer-for-loop after its judge publishes by its mode at publication; a failed write is left to Messenger's retries.
#[AsCommandHandler]
final readonly class PublishVerdictHandler
{
    public function __construct(
        private ReviewRounds $rounds,
        private PublishedReviews $published,
        private VerdictForTheLoop $verdicts,
        private OwnerAsks $ownerAsks,
        private ForgeWrites $forge,
        private ChangePublications $publications,
        private RoundStatusMirror $mirror,
        private LoggerInterface $logger,
        private EventDispatcherInterface $events,
        private ListedHeads $listed,
    ) {
    }

    public function __invoke(PublishVerdict $command): void
    {
        $round = $this->rounds->stored($command->roundId);
        if (!$this->published->arePublishedFor($round->project(), $round->change())) {
            return;
        }

        $this->publications->whileHeld($round->project(), $round->change(), fn () => $this->admitAndPublish($command));
    }

    // Checked on entry only, because the re-publication after a stale mark sees the publication its own write just recorded, and must still withdraw that approval.
    private function admitAndPublish(PublishVerdict $command): void
    {
        if ($command->isRetry() && $this->retryIsObsolete($this->rounds->stored($command->roundId))) {
            return;
        }

        $this->publishLatestStateOf($command->roundId);
    }

    // Under the lock, because a retry waits in the queue while the head moves on or another delivery publishes; a published round is retried only for the owner's request it still owes; the listed head is the pull request's current one as soon as it is listed, before any round of it exists.
    private function retryIsObsolete(ReviewRound $round): bool
    {
        return ($round->publishedAt() instanceof DateTimeImmutable && !$this->ownerAsks->isStillOwedFor($round)) || $this->listed->headOf($round->project(), $round->change()) !== $round->headHash();
    }

    // Read under the lock, because a judging or a stale mark committed while another publication of the change held it is only seen by a read after that one's write.
    private function publishLatestStateOf(string $roundId): void
    {
        $round = $this->rounds->stored($roundId);

        // Dropped, because the later round's status is the one its commit stands at, and an older publication arriving after it (a retry, a stale mark's withdrawal) would replace it.
        if ($this->rounds->judgedAfter($round)) {
            return;
        }

        $published = $round->hasStaleVerdicts();

        try {
            $this->publishReviewOf($round);
        } catch (ReviewTextHoldsSecret) {
            // Not recorded as published, because the error status carries no verdict for the people on the pull request to act on.
            $this->forge->publishVerdict($round->project(), new ChangeId($round->change()), $this->verdicts->unpublishable($round));
        } catch (ChangeNotFound) {
            // Logged and dropped, because a round of a local branch has no pull request to publish on, and retrying cannot give it one.
            $this->logger->warning('The round {round} of {project} names no pull request the forge knows, so its verdict is not published.', ['round' => $roundId, 'project' => $round->project()]);

            return;
        }

        // Read again after the write until nothing changed, because a failed boot marks the round without the lock, so its mark may commit while this round's approval is on the way.
        if ($this->rounds->stored($roundId)->hasStaleVerdicts() !== $published) {
            $this->publishLatestStateOf($roundId);
        }
    }

    // The ask recorded only after a forge write that happened, so no ledger line names an ask the pull request does not show.
    private function publishReviewOf(ReviewRound $round): void
    {
        $publication = $this->verdicts->publicationOf($round);

        // Only the label, because this round's error would replace the waiting status of an asked head, which no later look writes again; a withdrawal is no error and is still written.
        if (HeadStatus::Error === $publication->verdict->status && $this->ownerAsks->outlastFailureOf($round)) {
            $this->mirror->reconcile($round->project(), new ChangeId($round->change()));

            return;
        }

        $ask = $this->ownerAsks->askFor($round, $publication);

        // No status, because the pull request shows the later round's withdrawal, or shows it soon, and this approval would replace it.
        if (OwnerAskStep::Withdrawn === $ask?->step) {
            $this->rounds->lookNoMore($round);

            return;
        }

        if ($ask instanceof OwnerAsk && OwnerAskStep::Asking !== $ask->step && HeadStatus::Pending === $round->publishedStatus() && $round->isLookedAtAgain()) {
            $this->correctStatusOf($round, $ask);

            return;
        }

        $this->publish($round, new LoopPublication($ask->verdict ?? $publication->verdict, $publication->ownerFindings), $ask);
    }

    // The status alone, and only when the forge shows another one, because the review comment is already there and the look comes every few minutes, while an early answer, its withdrawal or a verdict's request changes what the status says. Not recorded, because the round stays published as pending.
    private function correctStatusOf(ReviewRound $round, OwnerAsk $ask): void
    {
        $verdict = $ask->verdict;
        $status = new PublishedVerdict($verdict->head, $verdict->status, $verdict->description, null, $verdict->token);
        $this->forge->publishVerdict($round->project(), new ChangeId($round->change()), $status->withoutRepeatingItsStatus());
        $this->arrangeTheNextLook($round, $ask->step);
    }

    // After the status was written, because the looks end with the request's words on it, and a refused write must be tried again.
    private function arrangeTheNextLook(ReviewRound $round, OwnerAskStep $step): void
    {
        if ($step->isLookedAtAgain()) {
            $this->rounds->lookAgainSoon($round);

            return;
        }

        $this->rounds->lookNoMore($round);
    }

    // Recorded only after a write the forge took, so a round whose publication was refused, skipped or is still queued keeps what the forge showed before (a stale mark alone leaves it too); never for an error status (a replay, a head Intakt could not review), because it is still published but carries no verdict for the people on the pull request to act on.
    private function publish(ReviewRound $round, LoopPublication $publication, ?OwnerAsk $ask): void
    {
        $verdict = $publication->verdict;
        $published = $this->ownerAsks->whilePlaceIsHeld($round, $ask, fn (): bool => $this->forge->publishVerdict($round->project(), new ChangeId($round->change()), $verdict));

        if (!$published) {
            return;
        }

        // Before the publication is announced and the label follows, because the status of a protected head reads the ask: without its line the head would show in review until the next pass.
        if (OwnerAskStep::Asking === $ask?->step) {
            $this->ownerAsks->record($round, $ask);
        }

        if (HeadStatus::Error !== $verdict->status) {
            $this->recordPublication($round, $verdict->status, $publication->ownerFindings);
        }

        if ($ask instanceof OwnerAsk) {
            $this->arrangeTheNextLook($round, $ask->step);
        }

        // After the record, because the label follows the stored round; the step never throws, so a label costs the publication nothing.
        $this->mirror->reconcile($round->project(), new ChangeId($round->change()));
    }

    // Announced after the record's own transaction committed, so a board read on the announcement already holds the new status, also when the publication comes after the judged update.
    private function recordPublication(ReviewRound $round, HeadStatus $status, OwnerFindings $ownerFindings): void
    {
        $this->rounds->recordPublication($round, $status, $ownerFindings);
        $this->events->dispatch(new VerdictPublished($round->id()->toRfc4122()));
    }
}
