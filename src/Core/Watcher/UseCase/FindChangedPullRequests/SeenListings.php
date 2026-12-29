<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\FindChangedPullRequests;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Watcher\Contract\ListingInProgress;
use Intakt\Core\Watcher\Domain\ListingValidator;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\Lock\LockFactory;
use Throwable;

final readonly class SeenListings
{
    public function __construct(
        private EntityManagerInterface $entities,
        private LockFactory $locks,
    ) {
    }

    /**
     * @template T
     *
     * @param Closure(): T $listing
     *
     * @return T
     *
     * @throws ListingInProgress
     * @throws Throwable
     */
    public function whileListing(string $project, Closure $listing): mixed
    {
        // Held across the listing because two listings of one project would both return the same pull request as changed.
        $lock = $this->locks->createLock('watcher-listing-'.hash('sha256', $project));

        if (!$lock->acquire(false)) {
            throw ListingInProgress::for($project);
        }

        try {
            $this->forgetRowsOf($project);

            return $listing();
        } finally {
            $lock->release();
        }
    }

    public function validatorOf(string $project): ?string
    {
        return $this->entities->find(ListingValidator::class, $project)?->value();
    }

    /**
     * @param list<OpenChange> $open
     *
     * @return list<OpenChange>
     */
    public function changedAmong(string $project, array $open): array
    {
        $changed = [];

        foreach ($open as $change) {
            $seen = $this->entities->find(SeenChange::class, ['project' => $project, 'change' => $change->id->value]);

            if (true !== $seen?->isStillAt($change)) {
                $changed[] = $change;
            }
        }

        return $changed;
    }

    /**
     * @return list<OpenChange>
     */
    public function openOf(string $project): array
    {
        return array_map(static fn (SeenChange $seen): OpenChange => $seen->asOpenChange(), $this->entities->getRepository(SeenChange::class)->findBy(['project' => $project], ['change' => 'ASC']));
    }

    // The pull requests forgotten as closed are returned at the head last seen, so the caller can record each close.
    /**
     * @param list<OpenChange> $open
     *
     * @return list<OpenChange>
     */
    public function record(string $project, array $open, ?string $validator): array
    {
        $closed = $this->forgetClosed($project, $open);
        // Found before the rows are updated, because afterwards every row names its listed head.
        $moved = array_values(array_filter($open, fn (OpenChange $change): bool => $this->hasMoved($project, $change)));

        foreach ($open as $change) {
            $this->recordSeen($project, $change);
        }

        $this->recordValidator($project, $validator);
        // One transaction, because another worker that saw the new head before its moment was cleared could store a first green read that the clearing then erases, and a failure in between would leave the old head's moment on the new one.
        $this->entities->getConnection()->transactional(function () use ($project, $moved): void {
            $this->entities->flush();
            $this->forgetMomentsOfTheOldHeads($project, $moved);
        });

        return $closed;
    }

    // Every open pull request, also after an unchanged listing, because that one confirms each of them as it was seen.
    /**
     * @throws Exception
     */
    public function markListed(string $project, DateTimeImmutable $began): void
    {
        $this->entities->getConnection()->executeStatement('UPDATE watcher_seen_change SET listed_at = ? WHERE project = ?', [SeenChange::textOf($began), $project]);
    }

    // Only while the head and the update time read are the listed ones, because a decision belongs to one head and an older pass that ends last must not undo what a newer one read.
    /**
     * @throws Exception
     */
    public function markOwnerRead(string $project, OpenChange $read): void
    {
        $this->entities->getConnection()->executeStatement(
            'UPDATE watcher_seen_change SET owner_read_updated_at = updated_at WHERE project = ? AND change_ref = ? AND head = ? AND updated_at = ?',
            [$project, $read->id->value, $read->head->hash, SeenChange::textOf($read->updatedAt)],
        );
    }

    /**
     * @return list<OpenChange>
     */
    public function unqueued(string $project): array
    {
        $open = [];

        foreach ($this->entities->getRepository(SeenChange::class)->findBy(['project' => $project], ['change' => 'ASC']) as $seen) {
            if (!$seen->isQueued()) {
                $open[] = $seen->asOpenChange();
            }
        }

        return $open;
    }

    // Only while the head is still the one queued, because a newer listing may have replaced it. One plain statement rather than a flush, because a refused flush closes the entity manager and every later head of the tick would fail with it; the row is reloaded at the next listing.
    /**
     * @throws Exception
     */
    public function markQueued(string $project, OpenChange $queued): void
    {
        $this->entities->getConnection()->executeStatement(
            'UPDATE watcher_seen_change SET queued_head = ? WHERE project = ? AND change_ref = ? AND head = ?',
            [$queued->head->hash, $project, $queued->id->value, $queued->head->hash],
        );
        // Detached rather than updated, because a loaded row changed here would stay dirty, and a later flush of this entity manager (unrelated work, outside the listing's lock) would write the acknowledgement over a newer listing's empty one; a later read in this tick reloads the row.
        $seen = $this->entities->getUnitOfWork()->tryGetById(['project' => $project, 'change' => $queued->id->value], SeenChange::class);

        if ($seen instanceof SeenChange) {
            $this->entities->detach($seen);
        }
    }

    /**
     * @param list<OpenChange> $merges
     */
    public function leaveToLanding(string $project, array $merges): void
    {
        foreach ($merges as $merge) {
            $this->entities->find(SeenChange::class, ['project' => $project, 'change' => $merge->id->value])?->leaveToLanding();
        }

        $this->entities->flush();
    }

    // Only while the listing's lock is held, because that lock dropped the loaded rows and keeps a listing from changing this one meanwhile.
    public function sendBackToReview(string $project, string $change, string $head): ?OpenChange
    {
        $seen = $this->entities->find(SeenChange::class, ['project' => $project, 'change' => $change]);
        if (true !== $seen?->sendBackToReview($head)) {
            return null;
        }

        $this->entities->flush();

        return $seen->asOpenChange();
    }

    // Detached one by one, never cleared, because a worker keeps its entity manager between listings and what another listing stored since is the truth, while the caller's own pending work must survive.
    private function forgetRowsOf(string $project): void
    {
        foreach ($this->entities->getUnitOfWork()->getIdentityMap() as $managed) {
            foreach ($managed as $entity) {
                if (($entity instanceof ListingValidator || $entity instanceof SeenChange) && $entity->project() === $project) {
                    $this->entities->detach($entity);
                }
            }
        }
    }

    /**
     * @param list<OpenChange> $open
     *
     * @return list<OpenChange>
     */
    private function forgetClosed(string $project, array $open): array
    {
        // Forgotten so a pull request that is closed and opened again is looked at as new, and the table does not grow with every pull request ever listed.
        $stillOpen = array_map(static fn (OpenChange $change): string => $change->id->value, $open);
        $closed = [];

        foreach ($this->entities->getRepository(SeenChange::class)->findBy(['project' => $project], ['change' => 'ASC']) as $seen) {
            if (!in_array($seen->change(), $stillOpen, true)) {
                $closed[] = $seen->asOpenChange();
                $this->entities->remove($seen);
            }
        }

        return $closed;
    }

    private function hasMoved(string $project, OpenChange $change): bool
    {
        $seen = $this->entities->find(SeenChange::class, ['project' => $project, 'change' => $change->id->value]);

        return null !== $seen && !$seen->asOpenChange()->head->equals($change->head);
    }

    private function recordSeen(string $project, OpenChange $change): void
    {
        $seen = $this->entities->find(SeenChange::class, ['project' => $project, 'change' => $change->id->value]);

        if (null === $seen) {
            $this->entities->persist(new SeenChange($project, $change->id->value, $change));

            return;
        }

        $seen->see($change);
    }

    // A forge that sends no validator leaves none stored, so the next listing is a full one.
    private function recordValidator(string $project, ?string $validator): void
    {
        $stored = $this->entities->find(ListingValidator::class, $project);

        if (null === $validator) {
            if (null !== $stored) {
                $this->entities->remove($stored);
            }

            return;
        }

        if (null === $stored) {
            $this->entities->persist(new ListingValidator($project, $validator));

            return;
        }

        $stored->replace($validator);
    }

    // A plain statement after the flush, because an observation of the old head may have landed since the row was read, and the flush writes no column that still reads as null. The owner's read goes too, because a push can share the update time of the head before it.
    /**
     * @param list<OpenChange> $moved
     */
    private function forgetMomentsOfTheOldHeads(string $project, array $moved): void
    {
        foreach ($moved as $change) {
            $this->entities->getConnection()->executeStatement('UPDATE watcher_seen_change SET green_since = NULL, owner_read_updated_at = NULL WHERE project = ? AND change_ref = ?', [$project, $change->id->value]);
        }
    }
}
