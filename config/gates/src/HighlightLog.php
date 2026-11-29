<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Parsed in one place, because the log of HEAD and the log of a merged parent's range must give a commit's additions the same way.
final readonly class HighlightLog
{
    public const string COMMIT = '/^[0-9a-f]{40,64}$/';

    public function __construct(
        private string $output,
    ) {
    }

    /**
     * @param list<string> $files
     *
     * @return array<string, list<string>>
     */
    public function lastAdditionsOf(array $files): array
    {
        // A fragment deleted and written again would otherwise keep its old commit's place, and a file in a subfolder would lend its commit to a fragment of the same name, because the log names every path ever added.
        $addedBy = array_intersect_key($this->lastAdderOfEachPath(), array_flip($files));
        $additions = [];

        foreach ($this->commits() as $commit) {
            $paths = array_keys($addedBy, $commit, true);

            if ([] !== $paths) {
                $additions[$commit] = array_map(strval(...), $paths);
            }
        }

        return $additions;
    }

    /**
     * @return array<string, string>
     */
    private function lastAdderOfEachPath(): array
    {
        $addedBy = [];
        $commit = null;

        // The log runs oldest first, so a fragment deleted and added again keeps the place of its last addition, and a path that became a file by a type change (a gitlink or a symlink before) takes the place of that change.
        foreach (explode("\n", $this->output) as $line) {
            if (1 === preg_match(self::COMMIT, rtrim($line))) {
                $commit = rtrim($line);
            } elseif ('' !== $line && null !== $commit) {
                $addedBy[$line] = $commit;
            }
        }

        return $addedBy;
    }

    /**
     * @return list<string>
     */
    private function commits(): array
    {
        return array_values(array_filter(array_map(rtrim(...), explode("\n", $this->output)), static fn (string $line): bool => 1 === preg_match(self::COMMIT, $line)));
    }
}
