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

// Fetches a GitHub pull request's head into the watched clone, because the watcher reads a new head on GitHub before any fetch outside Intakt brought it in, and a watch must need no such fetch.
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
        if (1 !== preg_match(self::PULL_REQUEST, trim($change->value), $match)) {
            return;
        }

        $refspec = sprintf('+refs/pull/%1$s/head:refs/remotes/%2$s/pull/%1$s', $match[1], self::REMOTE);
        $this->network->run($this->hardened->call($repository->path, 'fetch', '--quiet', '--no-tags', '--no-write-fetch-head', '--', self::REMOTE, $refspec));
    }
}
