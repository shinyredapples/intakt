<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

// Null unless every entry of the pull request on the run names the same well-formed commit, because a base the excerpt cannot pin must not pass as one.
final readonly class PullRequestBase
{
    private const string COMMIT = '/\A(?:[0-9a-f]{40}|[0-9a-f]{64})\z/i';

    /**
     * @param array<mixed> $run
     */
    public static function of(array $run, int $number): ?string
    {
        $pulls = $run['pull_requests'] ?? null;
        $entries = array_filter(is_array($pulls) ? $pulls : [], static fn (mixed $pull): bool => is_array($pull) && $number === ($pull['number'] ?? null));
        $bases = array_values(array_unique(array_map(self::shaOf(...), $entries), SORT_REGULAR));

        return 1 === count($bases) ? $bases[0] : null;
    }

    private static function shaOf(mixed $pull): ?string
    {
        $base = is_array($pull) ? ($pull['base'] ?? null) : null;
        $sha = is_array($base) ? ($base['sha'] ?? null) : null;

        return is_string($sha) && 1 === preg_match(self::COMMIT, $sha) ? strtolower($sha) : null;
    }
}
