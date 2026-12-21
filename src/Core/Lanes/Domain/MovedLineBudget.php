<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One per side for the whole change, spent across every file and block, because a copy whose partner another copy already used counts.
#[Exclude]
final class MovedLineBudget
{
    /**
     * @param array<int, array<string, int>> $byFile
     * @param array<string, int>             $shared
     */
    public function __construct(
        private readonly MovedLineMatch $match,
        private array $byFile,
        private array $shared,
    ) {
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    public function leftOf(int $file, array $lines): array
    {
        $left = [];
        foreach ($lines as $line) {
            if (!$this->spend($file, $this->match->keyOf($line))) {
                $left[] = $line;
            }
        }

        return $left;
    }

    private function spend(int $file, string $key): bool
    {
        if (min($this->byFile[$file][$key] ?? 0, $this->shared[$key] ?? 0) < 1) {
            return false;
        }

        --$this->byFile[$file][$key];
        --$this->shared[$key];

        return true;
    }
}
