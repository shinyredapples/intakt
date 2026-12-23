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

    // The merge of main last sent back to review, because a late second delivery of that request must not undo what the review lane took since.
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $sentBackHead = null;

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

    public function isStillAt(OpenChange $open): bool
    {
        return $this->head === $open->head->hash && $this->updatedAt === $this->momentOf($open);
    }

    public function see(OpenChange $open): void
    {
        // A new head drops the acknowledgement, because the lane may hold a head between the acknowledged one and this one, and a push back to the acknowledged head must still replace it.
        if ($this->head !== $open->head->hash) {
            $this->queuedHead = null;
        }

        $this->head = $open->head->hash;
        $this->updatedAt = $this->momentOf($open);
    }

    public function isQueued(): bool
    {
        return $this->head === $this->queuedHead;
    }

    // False when nothing is left to send back: another head is listed by now, or this one was sent back before.
    public function sendBackToReview(string $head): bool
    {
        if ($this->head !== $head || $this->sentBackHead === $head) {
            return false;
        }

        $this->sentBackHead = $head;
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
        $moment = DateTimeImmutable::createFromFormat(self::MOMENT, $this->updatedAt, new DateTimeZone('UTC'));

        return new OpenChange(new ChangeId($this->change), new CommitId($this->head), false === $moment ? throw new LogicException(sprintf('The seen moment "%s" is not a moment.', $this->updatedAt)) : $moment);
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
        return $open->updatedAt->setTimezone(new DateTimeZone('UTC'))->format(self::MOMENT);
    }
}
