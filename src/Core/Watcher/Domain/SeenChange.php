<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use LogicException;

#[ORM\Entity]
#[ORM\Table(name: 'watcher_seen_change')]
final class SeenChange
{
    // Text rather than a datetime column, because the platforms' datetime columns keep whole seconds and an update within the same second would then go unseen.
    private const string MOMENT = 'Y-m-d H:i:s.u';

    #[ORM\Column(length: 64)]
    private string $head;

    #[ORM\Column(length: 26)]
    private string $updatedAt;

    // The head the review lane took, kept apart from the listing's record so a head the lane could not take stays pending across ticks and restarts.
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $queuedHead = null;

    // The merge a listing left to its landing turn instead of making it a pending head, because only such a merge may be sent back to review when that turn ends.
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $leftToLandingHead = null;

    // The first moment the watcher read this head's CI green, written by HeadCiObservations' guarded statements; null while unknown, so a listing from before the column has no time until its next CI read.
    #[ORM\Column(length: 26, nullable: true)]
    public private(set) ?string $greenSince = null;

    // The head greenSince was measured on, because the release before replaces a head without clearing the moment, and a rollback keeps the database.
    #[ORM\Column(length: 64, nullable: true)]
    public private(set) ?string $greenHead = null;

    // When the newest listing that names this pull request began, written by SeenListings' plain statement also for an unchanged one, because a write of Intakt's own is known to be listed only by a listing that began after it.
    #[ORM\Column(length: 26, nullable: true)]
    public private(set) ?string $listedAt = null;

    // The update time at which the watcher last read the owner's decision on this head, kept as that time and not as a mark, because the release before moves the update time without clearing it, and a rollback keeps the database.
    #[ORM\Column(length: 26, nullable: true)]
    public private(set) ?string $ownerReadUpdatedAt = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        private readonly string $project,
        #[ORM\Id]
        #[ORM\Column(name: 'change_ref', length: 255)]
        private readonly string $change,
        OpenChange $seen,
    ) {
        $this->head = $seen->head->hash;
        $this->updatedAt = $this->momentOf($seen);
    }

    public static function momentIn(string $text): DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat(self::MOMENT, $text, new DateTimeZone('UTC'));

        return false === $moment ? throw new LogicException(sprintf('The seen moment "%s" is not a moment.', $text)) : $moment;
    }

    public static function textOf(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format(self::MOMENT);
    }

    public function isStillAt(OpenChange $open): bool
    {
        return $this->head === $open->head->hash && $this->updatedAt === $this->momentOf($open);
    }

    public function see(OpenChange $open): void
    {
        // A new head drops the acknowledgement, because the lane may hold a head between the acknowledged one and this one, and a push back to the acknowledged head must still replace it.
        if ($this->head !== $open->head->hash) {
            $this->queuedHead = null;
            $this->greenSince = null;
        }

        // Kept only by a listing that shows nothing new, because any other one makes the head pending unless it leaves it to its landing turn once more.
        if (!$this->isStillAt($open)) {
            // The acknowledgement of a merge left to landing goes too, because the lane kept no entry for it and would otherwise never be asked again.
            if ($this->leftToLandingHead === $open->head->hash) {
                $this->queuedHead = null;
            }

            $this->leftToLandingHead = null;
        }

        $this->head = $open->head->hash;
        $this->updatedAt = $this->momentOf($open);
    }

    public function isQueued(): bool
    {
        return $this->head === $this->queuedHead;
    }

    public function leaveToLanding(): void
    {
        $this->leftToLandingHead = $this->head;
    }

    // False for another head and for one no listing left to its landing turn since, because neither may lose what the review lane took.
    public function sendBackToReview(string $head): bool
    {
        if ($this->head !== $head || $this->leftToLandingHead !== $head) {
            return false;
        }

        $this->leftToLandingHead = null;
        $this->queuedHead = null;

        return true;
    }

    // Never called by the watcher, whose only acknowledgement is SeenListings' guarded statement; kept because without a string write static analysis narrows the mapped column to null.
    public function markQueued(string $head): void
    {
        $this->queuedHead = $head;
    }

    public function asOpenChange(): OpenChange
    {
        return new OpenChange(new ChangeId($this->change), new CommitId($this->head), self::momentIn($this->updatedAt));
    }

    public function project(): string
    {
        return $this->project;
    }

    public function change(): string
    {
        return $this->change;
    }

    private function momentOf(OpenChange $open): string
    {
        return self::textOf($open->updatedAt);
    }
}
