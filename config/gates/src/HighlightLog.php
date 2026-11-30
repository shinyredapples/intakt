<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Read once for the whole history, because every merge's lines are walked in memory and a git call per merge would make the gate slow; a line is a list of commits, oldest first.
final readonly class HighlightLog
{
    public const string COMMIT = '/^[0-9a-f]{40,64}$/';

    private const array REGULAR_MODES = ['100644', '100755'];

    /**
     * @param array<string, array<string, bool>> $events
     */
    private function __construct(
        private array $events,
    ) {
    }

    // Raw lines, because only the new mode says whether a type change left a regular file (a gitlink or a symlink is no fragment).
    public static function fromRaw(string $output): self
    {
        $events = [];
        $commit = null;

        foreach (explode("\n", $output) as $line) {
            $line = rtrim($line, "\r");

            if (1 === preg_match(self::COMMIT, $line)) {
                $commit = $line;
            } elseif (null !== $commit && 1 === preg_match('/^:\d+ (\d+) \S+ \S+ ([ATD])\t(.+)$/', $line, $change)) {
                $events[$commit][$change[3]] = 'D' !== $change[2] && in_array($change[1], self::REGULAR_MODES, true);
            }
        }

        return new self($events);
    }

    /**
     * @param list<string> $line
     * @param list<string> $paths
     *
     * @return array<string, list<string>>
     */
    public function lastAdditionsOn(array $line, array $paths): array
    {
        $addedBy = $this->lastAdderOfEachPath($line, $paths);
        $additions = [];

        foreach ($line as $commit) {
            $added = array_keys($addedBy, $commit, true);

            if ([] !== $added) {
                $additions[$commit] = array_map(strval(...), $added);
            }
        }

        return $additions;
    }

    /**
     * @param list<string> $line
     * @param list<string> $paths
     *
     * @return list<string>
     */
    public function heldAtTheEndOf(array $line, array $paths): array
    {
        $wanted = array_flip($paths);
        $held = [];

        // The last change of a path along the line decides, because a first-parent line's diffs add up to its tree.
        foreach ($line as $commit) {
            $held = [...$held, ...array_intersect_key($this->events[$commit] ?? [], $wanted)];
        }

        return array_values(array_filter($paths, static fn (string $path): bool => $held[$path] ?? false));
    }

    /**
     * @param list<string> $line
     * @param list<string> $paths
     *
     * @return array<string, string>
     */
    private function lastAdderOfEachPath(array $line, array $paths): array
    {
        $addedBy = [];

        // Oldest first, so a fragment deleted and added again keeps the place of its last addition, and a path that became a file by a type change takes the place of that change.
        foreach ($line as $commit) {
            $added = array_keys(array_filter($this->events[$commit] ?? []));
            $addedBy = [...$addedBy, ...array_fill_keys(array_intersect(array_map(strval(...), $added), $paths), $commit)];
        }

        return $addedBy;
    }
}
