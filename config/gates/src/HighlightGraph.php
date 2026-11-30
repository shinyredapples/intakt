<?php

declare(strict_types=1);

namespace Intakt\Gates;

// The parents of every commit, read in one call, because the first-parent line of each merged parent is walked in memory; a line runs oldest first, like the log.
final readonly class HighlightGraph
{
    /**
     * @param array<string, list<string>> $parents
     */
    private function __construct(
        private array $parents,
    ) {
    }

    public static function fromRevList(string $output): ?self
    {
        $parents = [];

        foreach (explode("\n", trim($output)) as $line) {
            $commits = explode(' ', trim($line));

            // Anything but commit IDs is a history this reader cannot trust, so the caller refuses it.
            if ([] !== preg_grep(HighlightLog::COMMIT, $commits, PREG_GREP_INVERT)) {
                return null;
            }

            $parents[$commits[0]] = array_slice($commits, 1);
        }

        return new self($parents);
    }

    /**
     * @return list<string>
     */
    public function parentsOf(string $commit): array
    {
        return $this->parents[$commit] ?? [];
    }

    /**
     * @return list<string>
     */
    public function lineOf(string $tip): array
    {
        return $this->firstParentsUntil($tip, []);
    }

    /**
     * @return list<string>
     */
    public function rangeOf(string $base, string $tip): array
    {
        // Only the commits of the tip's line that the base cannot reach, because those are what a merge of the tip brought in.
        return $this->firstParentsUntil($tip, $this->ancestorsOf($base));
    }

    /**
     * @param array<string, true> $hidden
     *
     * @return list<string>
     */
    private function firstParentsUntil(string $tip, array $hidden): array
    {
        $line = [];

        for ($commit = $tip; null !== $commit && !isset($hidden[$commit]); $commit = $this->parents[$commit][0] ?? null) {
            $line[] = $commit;
        }

        return array_reverse($line);
    }

    /**
     * @return array<string, true>
     */
    private function ancestorsOf(string $commit): array
    {
        $seen = [$commit => true];
        $next = [$commit];

        while ([] !== $next) {
            foreach ($this->parents[array_pop($next)] ?? [] as $parent) {
                if (!isset($seen[$parent])) {
                    $seen[$parent] = true;
                    $next[] = $parent;
                }
            }
        }

        return $seen;
    }
}
