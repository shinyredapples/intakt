<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\FindChangedPullRequests;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception;
use Intakt\Core\Watcher\Contract\ListingInProgress;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class FindChangedPullRequests
{
    public function __construct(
        private OpenChanges $forge,
        private SeenListings $seen,
        private LoggerInterface $logger,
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

    // In the transaction of the listing that left these merges out of review, because only that listing knows they still wait for their landing turn.
    /**
     * @param list<OpenChange> $merges
     */
    public function leaveToLanding(string $project, array $merges): void
    {
        $this->seen->leaveToLanding($project, $merges);
    }

    // In the listing's transaction, because a listing that was undone read nothing.
    /**
     * @throws Exception
     */
    public function markListed(string $project, DateTimeImmutable $began): void
    {
        $this->seen->markListed($project, $began);
    }

    /**
     * @throws Exception
     */
    public function markOwnerRead(string $project, OpenChange $read): void
    {
        $this->seen->markOwnerRead($project, $read);
    }

    // For a merge the lane was never asked about although it counts as queued, so the next tick asks; null unless the last listing that changed it left it to its landing turn and it was not sent back since.
    public function sendBackToReview(string $project, string $change, string $head): ?OpenChange
    {
        return $this->seen->sendBackToReview($project, $change, $head);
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
        // Recorded only after the list is complete, so a failure before this leaves the old validator and the next listing is a full one.
        $closed = $this->seen->record($project, $listing->changes(), $listing->validator);
        $this->logger->info('Listed the open pull requests.', ['project' => $project, 'status' => 200, 'open' => count($listing->changes()), 'changed' => count($changed)]);

        return new RecordedListing($changed, $closed);
    }
}
