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
    // Each once, because a failed check and a review can both send one head back.
    /** @var array<string, true> */
    private array $reworked = [];
    /** @var list<DateTimeImmutable> */
    private array $reworks = [];
    private bool $reviewed = false;

    public function saw(string $head, DateTimeImmutable $at): void
    {
        $this->newest = $head;

        if (null === $this->sentBack || $head === $this->sentBack) {
            return;
        }

        $this->reworked[$this->sentBack] = true;
        $this->reworks[] = $at;
        $this->sentBack = null;
    }

    public function wasReviewed(): void
    {
        $this->reviewed = true;
    }

    // Not for a head the branch had already left, because its newer head was no answer to this.
    public function wentBack(string $head): void
    {
        if ($head === $this->newest && !isset($this->reworked[$head])) {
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

    public function isReviewed(): bool
    {
        return $this->reviewed;
    }
}
