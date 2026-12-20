<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Review\Contract\PromptCut;

// JSON lists that each stay within the cut's ceiling, because the check requires every path and a cut list would hide the last ones from the reviewer.
final readonly class ChangedFileLists
{
    /**
     * @return non-empty-list<string>
     */
    public function of(Paths $paths): array
    {
        $lists = [];
        $entries = [];
        $bytes = 0;

        foreach ($paths as $path) {
            $entry = json_encode($path, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

            if ([] !== $entries && $bytes + 1 + strlen($entry) > PromptCut::CEILING_BYTES) {
                $lists[] = $this->listOf($entries);
                $entries = [];
            }

            $bytes = ([] === $entries ? 2 : $bytes + 1) + strlen($entry);
            $entries[] = $entry;
        }

        return [...$lists, $this->listOf($entries)];
    }

    /**
     * @param list<string> $entries
     */
    private function listOf(array $entries): string
    {
        return '['.implode(',', $entries).']';
    }
}
