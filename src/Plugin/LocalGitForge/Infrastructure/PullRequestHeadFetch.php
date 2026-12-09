<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\NetworkGit;
use Intakt\Core\Git\Contract\NetworkGitFailed;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Symfony\Component\Process\Exception\RuntimeException;

// Fetches a GitHub pull request's head and its base into the watched clone, because the watcher reads a new head on GitHub before any fetch outside Intakt brought it in, and a watch must need no such fetch.
final readonly class PullRequestHeadFetch
{
    // A change of a GitHub watch is its pull request's address; a local branch can never look like one, because a ref name holds no colon.
    private const string PULL_REQUEST = '#^https://github\.com/[A-Za-z0-9-]+/[A-Za-z0-9_.-]+/pull/([1-9][0-9]*)/?$#i';

    // The clone's own remote, because the watch names only the local path and the clone was made from the repository its `github` key names.
    private const string REMOTE = 'origin';

    public function __construct(
        private NetworkGit $network,
        private HardenedGit $hardened = new HardenedGit(),
    ) {
    }

    // Kept under a remote-tracking ref, so the fetched commits stay reachable while their rounds run; a change that is no pull request is left alone.
    /**
     * @throws NetworkGitFailed
     * @throws RepositoryAttributesRefused
     * @throws RuntimeException
     */
    public function fetch(LocalRepository $repository, ChangeId $change): void
    {
        $number = $this->numberOf($change);

        if (null !== $number) {
            $this->fetchRefspec($repository, sprintf('+refs/pull/%1$s/head:refs/remotes/%2$s/pull/%1$s', $number, self::REMOTE));
        }
    }

    // The remote-tracking ref of the base, because a plain fetch moves only that ref, while the local base branch stays at the commit the clone was made at and a diff against it holds every later commit of the base (#4724, 131 files for a change of 3).
    public function baseRefOf(LocalRepository $repository, ChangeId $change): ?string
    {
        return null === $this->numberOf($change) ? null : sprintf('refs/remotes/%s/%s', self::REMOTE, $repository->baseBranch);
    }

    // Into the remote-tracking ref and never into the local branch, because the clone may have that branch checked out or hold the owner's own commits on it.
    /**
     * @throws NetworkGitFailed
     * @throws RepositoryAttributesRefused
     * @throws RuntimeException
     */
    public function fetchBase(LocalRepository $repository, ChangeId $change): void
    {
        $tracking = $this->baseRefOf($repository, $change);

        if (null !== $tracking) {
            $this->fetchRefspec($repository, sprintf('+refs/heads/%s:%s', $repository->baseBranch, $tracking));
        }
    }

    private function numberOf(ChangeId $change): ?string
    {
        return 1 === preg_match(self::PULL_REQUEST, trim($change->value), $match) ? $match[1] : null;
    }

    private function fetchRefspec(LocalRepository $repository, string $refspec): void
    {
        $this->network->run($this->hardened->call($repository->path, 'fetch', '--quiet', '--no-tags', '--no-write-fetch-head', '--', self::REMOTE, $refspec));
    }
}
