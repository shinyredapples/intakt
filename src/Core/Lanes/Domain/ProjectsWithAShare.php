<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

final readonly class ProjectsWithAShare
{
    // Shares are keyed by name, and PHP turns a name made of digits into an integer key, so the names are made text again.
    /**
     * @param array<int|string, int> $shares
     *
     * @return list<string>
     */
    public static function of(array $shares): array
    {
        $shared = array_filter($shares, static fn (int $share): bool => $share > 0);

        return array_map(strval(...), array_keys($shared));
    }
}
