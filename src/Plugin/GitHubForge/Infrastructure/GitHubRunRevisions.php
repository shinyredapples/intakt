<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\GitHubForge\Domain\RunRevision;

// Only a push of the head, or a pull request run that names the reworked pull request and whose every named pull request has that same base commit, has a revision, because a run of another pull request of the same head, or one GitHub lists for several bases, runs its workflows merged into a base the scan may never have read.
final readonly class GitHubRunRevisions
{
    private const string COMMIT = '/^[0-9a-f]{40}$/i';

    /**
     * @param array<mixed> $run
     */
    public function of(RepositoryAddress $repository, array $run, ChangeId $change): ?RunRevision
    {
        $event = $run['event'] ?? null;
        if ('push' === $event) {
            return RunRevision::pushed();
        }

        $pulls = 'pull_request' === $event && is_array($run['pull_requests'] ?? null) ? array_values($run['pull_requests']) : [];
        $bases = array_unique(array_map($this->baseOf(...), $pulls), SORT_REGULAR);
        $base = 1 === count($bases) ? reset($bases) : null;

        return $this->names($repository, $run, $change) && is_string($base) ? RunRevision::mergedInto($base) : null;
    }

    /**
     * @param array<mixed> $run
     */
    public function names(RepositoryAddress $repository, array $run, ChangeId $change): bool
    {
        $pulls = is_array($run['pull_requests'] ?? null) ? $run['pull_requests'] : [];

        return [] !== array_filter($pulls, static fn (mixed $pull): bool => is_array($pull) && is_int($pull['number'] ?? null) && $pull['number'] > 0 && $repository->pullRequest($pull['number'])->value === $change->value);
    }

    // Sorted, so the same pull requests listed in another order name the same run group.
    /**
     * @param array<mixed> $run
     *
     * @return list<mixed>
     */
    public function pullNumbersOf(array $run): array
    {
        $pulls = is_array($run['pull_requests'] ?? null) ? array_values($run['pull_requests']) : [];
        $numbers = array_map(static fn (mixed $pull): mixed => is_array($pull) ? ($pull['number'] ?? null) : null, $pulls);
        sort($numbers);

        return $numbers;
    }

    private function baseOf(mixed $pull): ?string
    {
        $base = is_array($pull) && is_array($pull['base'] ?? null) ? ($pull['base']['sha'] ?? null) : null;

        return is_string($base) && 1 === preg_match(self::COMMIT, $base) ? strtolower($base) : null;
    }
}
