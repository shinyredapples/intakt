<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Generator;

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

    // Null as soon as more than $most distinct IDs remain, without reading further, so a log full of hex text costs no more memory than the limit.

    /**
     * @param iterable<string> $texts
     */
    public static function in(iterable $texts, int $most, string ...$known): ?self
    {
        // Keyed by the ID so a log repeating one ID stays linear; the value keeps the string, as an all-digit key turns into an integer.
        $ids = [];
        foreach (self::runsIn($texts) as $id) {
            if (isset($ids[$id]) || self::isAPrefixOfAny($id, $known)) {
                continue;
            }

            $ids[$id] = $id;
            if (count($ids) > $most) {
                return null;
            }
        }

        return new self(array_values($ids));
    }

    // One match at a time, so the runs after the limit are never matched.

    /**
     * @param iterable<string> $texts
     *
     * @return Generator<string>
     */
    private static function runsIn(iterable $texts): Generator
    {
        foreach ($texts as $text) {
            $offset = 0;
            while (1 === preg_match(self::HEX_RUN, $text, $match, PREG_OFFSET_CAPTURE, $offset)) {
                $offset = $match[0][1] + strlen($match[0][0]);
                yield strtolower($match[0][0]);
            }
        }
    }

    // A prefix of a commit the check already holds names that commit, so only the others need git.

    /**
     * @param array<string> $commits
     */
    private static function isAPrefixOfAny(string $id, array $commits): bool
    {
        return array_any($commits, static fn (string $commit): bool => str_starts_with($commit, $id));
    }
}
