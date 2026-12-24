<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Whether the count is complete travels with it, because a build or call whose usage was never read would otherwise pass as one that spent nothing.
#[Exclude]
final readonly class TaskTokens
{
    private function __construct(
        public int $count,
        public bool $complete,
    ) {
    }

    public static function counted(int $count): self
    {
        return new self($count, true);
    }

    public static function atLeast(int $count): self
    {
        return new self($count, false);
    }

    public static function sumOf(self ...$parts): self
    {
        return new self(array_sum(array_column($parts, 'count')), array_all($parts, static fn (self $part): bool => $part->complete));
    }

    public function plus(self $other): self
    {
        return self::sumOf($this, $other);
    }
}
