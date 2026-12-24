<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Domain;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The heads of one pull request in the order the ledger saw them, because only a newer head after a send-back shows that the loop reworked it.
#[Exclude]
final class LoopHeads
{
    private ?string $newest = null;
    private ?string $sentBack = null;
    /** @var array<string, true> */
    private array $seen = [];
    /** @var list<DateTimeImmutable> */
    private array $reworks = [];
    private ?DateTimeImmutable $reviewedAt = null;

    // Only a head's first row, because a later row of an earlier head is no push of the loop.
    public function saw(string $head, DateTimeImmutable $at): void
    {
        if (isset($this->seen[$head])) {
            return;
        }

        $this->seen[$head] = true;
        $this->newest = $head;

        if (null !== $this->sentBack) {
            $this->reworks[] = $at;
            $this->sentBack = null;
        }
    }

    public function wasReviewed(DateTimeImmutable $at): void
    {
        $this->reviewedAt ??= $at;
    }

    // Not for a head the branch had already left, because its newer head was no answer to this.
    public function wentBack(string $head): void
    {
        if ($head === $this->newest) {
            $this->sentBack = $head;
        }
    }

    /**
     * @return list<DateTimeImmutable>
     */
    public function reworks(): array
    {
        return $this->reworks;
    }

    // Of the first review that counted for the loop, because a report of an earlier moment must not know of a later one.
    public function reviewedAt(): ?DateTimeImmutable
    {
        return $this->reviewedAt;
    }
}
