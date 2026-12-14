<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

// Every run of hex digits a log names, because only git can tell a commit ID from other hex text, and a commit ID left out could name a merge the scan never read.
final readonly class LogCommitIds
{
    // Seven digits is the shortest abbreviation git prints by default; a run longer than any object format's width is kept whole, so it fails to resolve instead of hiding an ID inside it.
    private const string HEX_RUN = '/(?<![0-9a-f])[0-9a-f]{7,}(?![0-9a-f])/i';

    /**
     * @param list<string> $ids
     */
    public function __construct(
        public array $ids,
    ) {
    }

    /**
     * @param iterable<string> $texts
     */
    public static function in(iterable $texts): self
    {
        // Keyed by the ID so a log repeating one ID stays linear; the value keeps the string, as an all-digit key turns into an integer.
        $ids = [];
        foreach ($texts as $text) {
            preg_match_all(self::HEX_RUN, $text, $matches);
            foreach ($matches[0] as $match) {
                $id = strtolower($match);
                $ids[$id] ??= $id;
            }
        }

        return new self(array_values($ids));
    }

    // A prefix of a commit the check already holds names that commit, so only the others need git.
    public function outside(string ...$commits): self
    {
        return new self(array_values(array_filter($this->ids, static fn (string $id): bool => !array_any($commits, static fn (string $commit): bool => str_starts_with($commit, $id)))));
    }
}
