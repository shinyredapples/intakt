<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\OpenChange;

// What the watcher knows of an open pull request, so a caller can tell a change it saw from one that came later.
final readonly class LastRead
{
    public function __construct(
        public string $project,
        public OpenChange $change,
        private ?DateTimeImmutable $listedAt,
        private ?DateTimeImmutable $ownerReadUpdatedAt,
    ) {
    }

    public function head(): ListedHead
    {
        return new ListedHead($this->project, $this->change->id->value, $this->change->head->hash);
    }

    // The listing shows only that something changed, so until the owner's decision was read at this very update time, a comment behind it is known to nobody. Equal times suffice, because the watcher keeps only a read that began well after the listed second was over.
    public function coversTheOwnersDecision(): bool
    {
        return $this->ownerReadUpdatedAt instanceof DateTimeImmutable && 0 === ($this->ownerReadUpdatedAt <=> $this->change->updatedAt);
    }

    // By the time the listing began, because what the forge got while it answered may be missing from the answer.
    public function beganAtOrAfter(DateTimeImmutable $moment): bool
    {
        return $this->listedAt instanceof DateTimeImmutable && $this->listedAt >= $moment;
    }
}
