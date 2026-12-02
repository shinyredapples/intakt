<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// The builds started per project in one UTC week, looked up by the exact name.
final readonly class WeeklyStarts
{
    /**
     * @param array<int|string, int> $counts
     */
    public function __construct(
        private array $counts,
    ) {
    }

    // Read with the name as text, because PHP files a name made of digits under an integer key and finds it again from the same text, never from another spelling such as "07".
    public function of(string $project): int
    {
        return $this->counts[$project] ?? 0;
    }
}
