<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

final readonly class ReviewCycleLimit
{
    public function __construct(
        public int $cycles,
    ) {
        if ($cycles < 1) {
            throw ReviewCycleLimitMustBePositive::given($cycles);
        }
    }

    public function hasRunOutAfter(int $completedCycles): bool
    {
        return $completedCycles >= $this->cycles;
    }
}
