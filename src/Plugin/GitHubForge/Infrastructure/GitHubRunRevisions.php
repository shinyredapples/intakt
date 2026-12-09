<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\GitHubForge\Domain\RunRevision;

// Only a push of the head or a pull request run that names the reworked pull request and its base commit has a revision, because another pull request of the same head runs its workflows merged into a base the scan never read.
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

        $pulls = 'pull_request' === $event && is_array($run['pull_requests'] ?? null) ? $run['pull_requests'] : [];
        foreach ($pulls as $pull) {
            $base = is_array($pull) ? $this->baseOf($repository, $pull, $change) : null;
            if (null !== $base) {
                return RunRevision::mergedInto($base);
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $pull
     */
    private function baseOf(RepositoryAddress $repository, array $pull, ChangeId $change): ?string
    {
        $number = $pull['number'] ?? null;
        if (!is_int($number) || $number < 1 || $repository->pullRequest($number)->value !== $change->value) {
            return null;
        }

        $base = is_array($pull['base'] ?? null) ? ($pull['base']['sha'] ?? null) : null;

        return is_string($base) && 1 === preg_match(self::COMMIT, $base) ? strtolower($base) : null;
    }
}
