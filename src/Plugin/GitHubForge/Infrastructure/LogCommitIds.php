<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Generator;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Collects the commit IDs, full or abbreviated, of the log lines the selection reads, because a job's checkout prints the merge it ran, and only those lines are ever downloaded.
#[Exclude]
final class LogCommitIds
{
    // Seven hex digits and up, in either case, because git abbreviates to seven and resolves an ID whatever its case.
    private const string COMMIT_ID = '/\b[0-9a-f]{7,40}\b/i';

    /** @var array<string, true> */
    private array $ids = [];

    private bool $unreadable = false;

    /**
     * @param iterable<string> $lines
     *
     * @return Generator<int, string>
     */
    public function passing(iterable $lines): Generator
    {
        foreach ($lines as $line) {
            $count = preg_match_all(self::COMMIT_ID, $line, $found);
            $this->unreadable = $this->unreadable || false === $count;
            $this->ids += array_fill_keys(array_map(strtolower(...), $found[0]), true);

            yield $line;
        }
    }

    // Null when a line could not be scanned, so the caller cannot take an unscanned line for one that names no commit.
    /**
     * @return list<string>|null
     */
    public function ids(): ?array
    {
        return $this->unreadable ? null : array_map(strval(...), array_keys($this->ids));
    }
}
