<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The waiting heads come oldest ready first and leave the holder out, because that is the order they take the slot in.
#[Exclude]
final readonly class LandingBoard
{
    /**
     * @param list<LandingHead> $waiting
     */
    public function __construct(
        public ?LandingHead $holder,
        public array $waiting,
    ) {
    }

    public static function empty(): self
    {
        return new self(null, []);
    }

    public function isEmpty(): bool
    {
        return !$this->holder instanceof LandingHead && [] === $this->waiting;
    }
}
