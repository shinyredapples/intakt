<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Read once for the whole history, because every merge's lines are walked in memory and a git call per merge would make the gate slow.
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
     * @param list<string> $line  commits oldest first
     * @param list<string> $paths
     *
     * @return array<string, list<string>>
     */
    public function lastAdditionsOn(array $line, array $paths): array
    {
        $addedBy = [];

        // Oldest first, so a fragment deleted and added again keeps the place of its last addition, and a path that became a file by a type change takes the place of that change.
        foreach ($line as $commit) {
            foreach ($this->events[$commit] ?? [] as $path => $added) {
                if ($added && in_array($path, $paths, true)) {
                    $addedBy[$path] = $commit;
                }
            }
        }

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
     * @param list<string> $line commits oldest first
     */
    public function holdsAtTheEnd(array $line, string $path): bool
    {
        // The last change of the path along the line decides, because a first-parent line's diffs add up to its tree.
        foreach (array_reverse($line) as $commit) {
            if (isset($this->events[$commit][$path])) {
                return $this->events[$commit][$path];
            }
        }

        return false;
    }
}
