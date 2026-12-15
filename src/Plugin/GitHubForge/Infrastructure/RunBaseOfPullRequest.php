<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\TestedBase;

// Read from the run's own entry for the pull request, because another pull request listed on the same run may target another base (docs/design/05-architecture/08-merge.md#blockers).
final readonly class RunBaseOfPullRequest
{
    // Null when GitHub lists no base, because then nothing names the tree the run tested; a base without a branch name or a full hash fails the read, because the answer is untrusted.
    /**
     * @param array<mixed> $run
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     */
    public function testedBaseOf(RepositoryAddress $repository, array $run, ChangeId $change): ?TestedBase
    {
        $address = PullRequestAddress::of($change);
        $number = $address->isIn($repository) ? $address->number : throw ChangeNotFound::named($change);
        $base = $this->sharedBaseOf($run['pull_requests'] ?? null, $number);
        if (null === $base) {
            return null;
        }

        $branch = $base['ref'] ?? null;
        $commit = $base['sha'] ?? null;

        return is_string($branch) && '' !== $branch && is_string($commit) && 1 === preg_match('/^[0-9a-f]{40}\z/', $commit)
            ? new TestedBase($branch, new CommitId($commit))
            : throw new ForgeReadFailed(sprintf('GitHub listed the base of pull request %d on a run without its branch or commit.', $number));
    }

    // Null also when another entry lists a different base, because one run tests one merge and GitHub lists every open pull request of its head branch, so the run cannot show which base it tested.
    /**
     * @return ?array<mixed>
     */
    private function sharedBaseOf(mixed $pulls, int $number): ?array
    {
        $listed = is_array($pulls) ? $pulls : [];
        $entry = array_find($listed, static fn (mixed $pull): bool => is_array($pull) && $number === ($pull['number'] ?? null));
        if (!is_array($entry) || !array_key_exists('base', $entry) || array_any($listed, static fn (mixed $pull): bool => !is_array($pull) || ($pull['base'] ?? null) !== $entry['base'])) {
            return null;
        }

        return is_array($entry['base']) ? $entry['base'] : [];
    }
}
