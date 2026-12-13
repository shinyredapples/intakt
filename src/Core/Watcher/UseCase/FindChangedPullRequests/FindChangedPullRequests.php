<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\FindChangedPullRequests;

use Closure;
use Doctrine\DBAL\Exception;
use Intakt\Core\Watcher\Contract\ListedHeadsMoved;
use Intakt\Core\Watcher\Contract\ListingInProgress;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

final readonly class FindChangedPullRequests
{
    public function __construct(
        private OpenChanges $forge,
        private SeenListings $seen,
        private LoggerInterface $logger,
        private EventDispatcherInterface $events = new EventDispatcher(),
    ) {
    }

    /**
     * @return list<OpenChange>
     *
     * @throws ListingInProgress
     */
    public function __invoke(string $project): array
    {
        return $this->seen->whileListing($project, fn (): array => $this->recordListing($project, $this->fetchListing($project))->changed);
    }

    // The work is given the listing to run and holds the listing's lock until it returns, so what the work decides from the listing and records, committed included, is not decided again by an overlapping listing.
    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     *
     * @throws ListingInProgress
     * @throws Throwable
     */
    public function whileListing(string $project, Closure $work): mixed
    {
        return $this->seen->whileListing($project, $work);
    }

    // As the last listing that completed saw them, so an unchanged listing still names every open pull request.
    /**
     * @return list<OpenChange>
     */
    public function openOf(string $project): array
    {
        return $this->seen->openOf($project);
    }

    // The heads the review lane has not taken yet, recorded with the listing so a restart or a failed queue write leaves them pending.
    /**
     * @return list<OpenChange>
     */
    public function unqueued(string $project): array
    {
        return $this->seen->unqueued($project);
    }

    // Logged rather than thrown, because the lane holds the head already: an unacknowledged head is only queued again by a later tick, while a thrown failure would stop the tick before the heads after it.
    public function markQueued(string $project, OpenChange $queued): void
    {
        try {
            $this->seen->markQueued($project, $queued);
        } catch (Exception $failure) {
            $this->logger->error('Could not record the head the review lane took; a later tick queues it again.', ['project' => $project, 'change' => $queued->id->value, 'head' => $queued->head->hash, 'exception' => $failure]);
        }
    }

    // A network round trip, so a caller that writes under a lock fetches before it takes the lock and records afterwards.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function fetchListing(string $project): OpenChangeListing
    {
        return $this->forge->listOpen($project, $this->seen->validatorOf($project));
    }

    // With the pull requests the listing closed, because a closed one is never listed again and the caller records the close in the same transaction.
    public function recordListing(string $project, OpenChangeListing $listing): RecordedListing
    {
        if ($listing->isUnchanged()) {
            $this->logger->info('Listed the open pull requests: unchanged.', ['project' => $project, 'status' => 304, 'changed' => 0]);

            return RecordedListing::unchanged();
        }

        $changed = $this->seen->changedAmong($project, $listing->changes());
        $before = $this->headsOf($this->seen->openOf($project));
        // Recorded only after the list is complete, so a failure before this leaves the old validator and the next listing is a full one.
        $closed = $this->seen->record($project, $listing->changes(), $listing->validator);

        // Only for a moved head or a close, because a listing that saw a new comment changes nothing a view reads from the heads.
        if ([] !== $closed || $this->headsOf($listing->changes()) !== $before) {
            $this->events->dispatch(new ListedHeadsMoved($project));
        }

        $this->logger->info('Listed the open pull requests.', ['project' => $project, 'status' => 200, 'open' => count($listing->changes()), 'changed' => count($changed)]);

        return new RecordedListing($changed, $closed);
    }

    /**
     * @param list<OpenChange> $changes
     *
     * @return array<string, string>
     */
    private function headsOf(array $changes): array
    {
        $heads = array_combine(array_map(static fn (OpenChange $change): string => $change->id->value, $changes), array_map(static fn (OpenChange $change): string => $change->head->hash, $changes));
        ksort($heads);

        return $heads;
    }
}
