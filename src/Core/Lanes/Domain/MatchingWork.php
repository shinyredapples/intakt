<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One allowance for every word comparison of a change and another for its Markdown scan, because the size is measured before any limit applies and a patch written to be slow must not hold a tick up for more than about ten seconds: once one is used up, the words left count as changed or no line counts as moved, which only counts more.
#[Exclude]
final class MatchingWork
{
    private int $left = 10_000_000;

    public function allows(int $comparisons): bool
    {
        return $comparisons <= $this->left;
    }

    public function spend(int $comparisons): void
    {
        $this->left -= $comparisons;
    }

    // Told apart from a spent allowance, because a scan that ended exactly at its end is whole.
    public function isOverdrawn(): bool
    {
        return $this->left < 0;
    }
}
