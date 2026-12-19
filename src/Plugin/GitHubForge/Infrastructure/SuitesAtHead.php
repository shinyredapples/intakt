<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

// A failed suite is explained only as the failure of its own failed run, because that run's failure is what the gate summaries read. A suite no run links is another app's check, and a suite that disagrees with its failed run (a pass, cancel, timeout or one still going) is a result of its own; neither can be named.
final class SuitesAtHead
{
    /**
     * @param array<int, ?string> $conclusions suite id => conclusion, null while it still goes
     * @param list<array<mixed>>  $runsAtHead
     */
    public static function anyUnexplained(array $conclusions, array $runsAtHead): bool
    {
        $ofFailedRuns = array_map(static fn (array $run): mixed => $run['check_suite_id'] ?? null, array_filter($runsAtHead, static fn (array $run): bool => 'completed' === ($run['status'] ?? null) && 'failure' === ($run['conclusion'] ?? null)));

        return array_any($conclusions, static fn (?string $conclusion, int $suite): bool => in_array($suite, $ofFailedRuns, true) ? 'failure' !== $conclusion : !in_array($conclusion, [null, ...GitHubCiJobs::NO_FAILURE], true));
    }
}
