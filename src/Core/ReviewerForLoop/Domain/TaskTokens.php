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
        return array_reduce($parts, static fn (self $sum, self $part): self => $sum->plus($part), self::counted(0));
    }

    // Held at PHP's largest integer and then a minimum, because a sum past it would turn into a float.
    public function plus(self $other): self
    {
        $fits = $other->count <= PHP_INT_MAX - $this->count;

        return new self($fits ? $this->count + $other->count : PHP_INT_MAX, $fits && $this->complete && $other->complete);
    }

    // To the nearest token, but down for a minimum, because rounding up would promise more than is known; in whole numbers, because a float cannot hold every count.
    public function averageOver(int $tasks): self
    {
        $roundsUp = $this->complete && 2 * ($this->count % $tasks) >= $tasks;

        return new self(intdiv($this->count, $tasks) + ($roundsUp ? 1 : 0), $this->complete);
    }
}
