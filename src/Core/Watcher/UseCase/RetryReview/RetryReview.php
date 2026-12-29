<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\RetryReview;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\ReviewRetries;
use Intakt\Core\Watcher\Contract\ListingInProgress;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProjects;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequests;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

// Asks for a fresh round and then runs the watcher's own tick, so the round passes every check a head passes (CI, boot, budget, review lane, cycles and slots) and grants nothing a round would not.
final readonly class RetryReview
{
    public function __construct(
        private WatchedProjects $projects,
        private FindChangedPullRequests $listings,
        private ReviewRetries $retries,
        private StartedRounds $rounds,
        private ParkedHeads $parked,
        private PendingHeads $pending,
        private EntityManagerInterface $entities,
        private MessageBusInterface $commands,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws ReviewRetryRefused
     */
    public function retry(string $change, ?string $head): RetriedHead
    {
        $asked = $this->ask($this->projectListing($change), $change, $head);
        $this->commands->dispatch(new WatchPullRequests($asked->project));

        return $this->outcomeOf($asked);
    }

    // From the last listing each project recorded, because the forge's own listing runs in the tick, and a pull request two projects list cannot be told apart by its address.
    private function projectListing(string $change): string
    {
        $listing = array_values(array_filter($this->projects->names(), fn (string $project): bool => $this->openIn($project, $change) instanceof OpenChange));

        return match (count($listing)) {
            0 => throw ReviewRetryRefused::notOpen($change),
            1 => $listing[0],
            default => throw ReviewRetryRefused::ambiguous($change, $listing),
        };
    }

    // Under the project's listing lock, so a listing cannot close the pull request or queue a newer head between the read of its head and the ask.
    private function ask(string $project, string $change, ?string $head): RetriedHead
    {
        try {
            return $this->listings->whileListing($project, fn (): RetriedHead => $this->askAt($project, $change, $head));
        } catch (ListingInProgress) {
            throw ReviewRetryRefused::listingInProgress($project);
        }
    }

    private function askAt(string $project, string $change, ?string $head): RetriedHead
    {
        $open = $this->openIn($project, $change) ?? throw ReviewRetryRefused::notOpen($change);

        if (null !== $head && $head !== $open->head->hash) {
            throw ReviewRetryRefused::headMoved($open, $head);
        }

        // Owed asked first, because a tick may turn the promise into a hand-back between the two reads, which the second then still sees.
        $asked = match (true) {
            $this->parked->owesABoot($project, $open) => $this->parked->alreadyAsked($project, $open),
            $this->parked->holds($project, $open) => $this->parked->askForABoot($project, $open),
            default => $this->askForARound($project, $open),
        };
        $this->logger->info('A fresh review round was asked for a head.', ['project' => $project, 'change' => $open->id->value, 'head' => $open->head->hash, 'replaces' => $asked->replaced, 'boot_asked' => $asked->bootAsked]);

        return $asked;
    }

    private function askForARound(string $project, OpenChange $open): RetriedHead
    {
        $verdict = $this->retries->verdictAt($project, $open->id->value, $open->head);

        if (!$verdict->allowsRetry()) {
            throw ReviewRetryRefused::verdictStands($open, $verdict);
        }

        $stored = $this->retriedRound($project, $open);
        $this->entities->wrapInTransaction(function () use ($project, $open, $stored): void {
            $this->rounds->requestRetry($stored);
            $this->pending->enqueue($project, [$open]);
        });

        return new RetriedHead($project, $open, $stored->roundId());
    }

    // Only a round the watcher started and that has ended (or whose head moved and returned), because the ask lives on that round's row and the start reads the verdict again only for a row that carries it; a running round would lose its row and its review slot to the fresh one.
    private function retriedRound(string $project, OpenChange $open): StartedRound
    {
        $stored = $this->rounds->roundAt($project, $open) ?? throw ReviewRetryRefused::noRoundStarted($open);

        if (!$stored->isStale() && !$stored->ended) {
            throw ReviewRetryRefused::roundRunning($open, $stored->roundId());
        }

        return $stored;
    }

    private function openIn(string $project, string $change): ?OpenChange
    {
        return array_find($this->listings->openOf($project), static fn (OpenChange $open): bool => ChangeAddress::sameChange($open->id->value, $change));
    }

    // Read after the tick: the head must still be the one the tick listed, since the forge may have moved or closed it after the recorded listing was read; then a fresh round under the head's key started; a head handed back for its boot starts none; the ask dropped from the same round, or a verdict that ends an ask still on it, means a verdict was published since; otherwise the head waits for a later tick.
    private function outcomeOf(RetriedHead $asked): RetriedHead
    {
        $listed = $this->openIn($asked->project, $asked->head->id->value) ?? throw ReviewRetryRefused::notOpen($asked->head->id->value);

        if ($listed->head->hash !== $asked->head->head->hash) {
            throw ReviewRetryRefused::headMoved($listed, $asked->head->head->hash);
        }

        $now = $this->rounds->roundAt($asked->project, $asked->head);

        if ($now instanceof StartedRound && $now->roundId() !== $asked->replaced) {
            return $asked->startedAs($now->roundId());
        }

        if ($this->parked->holds($asked->project, $asked->head)) {
            throw ReviewRetryRefused::headNotBooted($asked->head);
        }

        if (!$asked->bootAsked && $now instanceof StartedRound && $this->verdictEndedTheAsk($asked, $now)) {
            throw ReviewRetryRefused::verdictPublishedSince($asked->head);
        }

        return $asked;
    }

    // The verdict is read too, because the start keeps the ask on a withdrawn round it refuses.
    private function verdictEndedTheAsk(RetriedHead $asked, StartedRound $now): bool
    {
        return !$now->retryWasRequested() || !$this->retries->verdictAt($asked->project, $asked->head->id->value, $asked->head->head)->leavesAnAskedRetryOpen();
    }
}
