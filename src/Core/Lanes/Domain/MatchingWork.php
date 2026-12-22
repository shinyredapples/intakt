<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One allowance for every word comparison of a change, because the size is measured before any limit applies and a patch written to be slow must not hold a tick up for more than about ten seconds: once it is used up, the words left count as changed, which only counts more.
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
}
