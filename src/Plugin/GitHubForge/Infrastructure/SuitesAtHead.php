<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

// A failed suite is explained only as the failure of its own failed run, because that run's failure is what the gate summaries read. A suite no run links is another app's check, and a suite that disagrees with its failed run (a pass, cancel, timeout or one still going) is a result of its own; neither can be named.
final class SuitesAtHead
{
    // Every listed row is checked, a repeated suite too, because a row a later one overwrote could be the failure that decides.
    /**
     * @param list<array<mixed>> $suites
     * @param list<array<mixed>> $runsAtHead
     *
     * @throws ForgeReadFailed
     */
    public static function anyUnexplained(array $suites, CommitId $head, array $runsAtHead): bool
    {
        $ofFailedRuns = array_map(static fn (array $run): mixed => $run['check_suite_id'] ?? null, array_filter($runsAtHead, static fn (array $run): bool => 'completed' === ($run['status'] ?? null) && 'failure' === ($run['conclusion'] ?? null)));

        return array_any($suites, static fn (array $suite): bool => self::isAtHead($suite, $head) && self::disagrees(self::conclusionOf($suite), in_array(self::idOf($suite), $ofFailedRuns, true)));
    }

    /**
     * @param array<mixed> $suite
     *
     * @throws ForgeReadFailed
     */
    private static function isAtHead(array $suite, CommitId $head): bool
    {
        $sha = $suite['head_sha'] ?? null;

        return is_string($sha) ? strtolower($sha) === $head->hash : throw new ForgeReadFailed('GitHub listed a check suite without its head commit.');
    }

    // Null while the suite still goes, because only a finished suite has a result of its own.
    /**
     * @param array<mixed> $suite
     *
     * @throws ForgeReadFailed
     */
    private static function conclusionOf(array $suite): ?string
    {
        $conclusion = $suite['conclusion'] ?? null;
        if ('completed' !== ($suite['status'] ?? null)) {
            return null;
        }

        return is_string($conclusion) && '' !== $conclusion ? $conclusion : throw new ForgeReadFailed('GitHub listed a completed check suite without its conclusion.');
    }

    /**
     * @param array<mixed> $suite
     *
     * @throws ForgeReadFailed
     */
    private static function idOf(array $suite): int
    {
        $id = $suite['id'] ?? null;

        return is_int($id) && $id > 0 ? $id : throw new ForgeReadFailed('GitHub listed a check suite without its id.');
    }

    private static function disagrees(?string $conclusion, bool $ofAFailedRun): bool
    {
        return $ofAFailedRun ? 'failure' !== $conclusion : !in_array($conclusion, [null, ...GitHubCiJobs::NO_FAILURE], true);
    }
}
