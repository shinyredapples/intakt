<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Three states in one value, because a report must tell a real zero and a minimum apart from a figure that neither the ledger nor the forge holds.
#[Exclude]
final readonly class RecordedCount
{
    private function __construct(
        public ?int $count,
        public bool $complete,
    ) {
    }

    public static function exactly(int $count): self
    {
        return new self($count, true);
    }

    // Not recorded for a minimum of 0, because it says nothing and would read as a count.
    public static function atLeast(int $count): self
    {
        return 0 === $count ? self::notRecorded() : new self($count, false);
    }

    public static function notRecorded(): self
    {
        return new self(null, false);
    }

    // A part that is not recorded makes the sum a minimum, because the others still count.
    public static function sumOf(self ...$parts): self
    {
        $sum = array_sum(array_map(static fn (self $part): int => $part->count ?? 0, $parts));

        return array_all($parts, static fn (self $part): bool => $part->complete) ? self::exactly($sum) : self::atLeast($sum);
    }

    public function plus(int $more): self
    {
        return null === $this->count ? self::atLeast($more) : new self($this->count + $more, $this->complete);
    }

    public function asMinimum(): self
    {
        return null === $this->count ? $this : self::atLeast($this->count);
    }
}
