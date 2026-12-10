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
use Symfony\Component\Process\Process;

// Fetches a GitHub pull request's head and its base into the watched clone, because the watcher reads a new head on GitHub before any fetch outside Intakt brought it in, and a watch must need no such fetch.
final readonly class PullRequestHeadFetch
{
    // A change of a GitHub watch is its pull request's address; a local branch can never look like one, because a ref name holds no colon.
    private const string PULL_REQUEST = '#^https://github\.com/[A-Za-z0-9-]+/[A-Za-z0-9_.-]+/pull/([1-9][0-9]*)/?$#i';

    // The clone's own remote, because the watch names only the local path and the clone was made from the repository its `github` key names.
    private const string REMOTE = 'origin';

    // Only the two transports NetworkGit allows; an SSH origin is fetched by nothing here, so a watch that works on such a clone today keeps working with its outside fetch job.
    private const string FETCHABLE_URL = '#^(?:https://|file://|/)#i';

    private const int CONFIG_TIMEOUT_SECONDS = 10;

    // One attempt of this length, because these calls run inside the watcher's tick, which tries a waiting head again a minute later; NetworkGit's retries (600 seconds, three attempts) would let one hanging origin hold every pull request of the tick for half an hour.
    private const int NETWORK_TIMEOUT_SECONDS = 60;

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

        // A namespace of Intakt's own, because under refs/remotes/origin a tracked branch named "pull" would block the ref and one named "pull/7" would be overwritten.
        if (null !== $number && $this->fetchesFrom($repository)) {
            $this->fetchRefspec($repository, sprintf('+refs/pull/%1$s/head:refs/intakt/pull/%1$s', $number));
        }
    }

    // The remote-tracking ref of the base, because a plain fetch moves only that ref, while the local base branch stays at the commit the clone was made at and a diff against it holds every later commit of the base (#4724, 131 files for a change of 3).
    public function baseRefOf(LocalRepository $repository, ChangeId $change): ?string
    {
        return null === $this->numberOf($change) ? null : sprintf('refs/remotes/%s/%s', self::REMOTE, $repository->baseBranch);
    }

    // Into the remote-tracking ref and never into the local branch, because the clone may have that branch checked out or hold the owner's own commits on it. Returns the commit it confirmed, so the caller diffs against that commit and never rereads a ref that a concurrent fetch may have moved since; null when it fetched nothing.
    /**
     * @throws NetworkGitFailed
     * @throws RepositoryAttributesRefused
     * @throws RuntimeException
     * @throws BaseNotCurrent
     */
    public function fetchBase(LocalRepository $repository, ChangeId $change): ?string
    {
        $tracking = $this->baseRefOf($repository, $change);

        if (null === $tracking || !$this->fetchesFrom($repository)) {
            return null;
        }

        $branch = 'refs/heads/'.$repository->baseBranch;
        $this->fetchRefspec($repository, sprintf('+%s:%s', $branch, $tracking));

        return $this->confirmCurrent($repository, $branch, $tracking);
    }

    // Checked after the fetch, because git exits 0 when it rejects a ref update (a shallow origin's "shallow update not allowed") and leaves the tracking ref at the old commit; asked over the same transport as the fetch, and never fixed by deepening, because the watched clone must not turn shallow. A base that moves between the fetch and the check differs too, which is a wait that the next try clears.
    /**
     * @throws NetworkGitFailed
     * @throws RepositoryAttributesRefused
     * @throws RuntimeException
     * @throws BaseNotCurrent
     */
    private function confirmCurrent(LocalRepository $repository, string $branch, string $tracking): string
    {
        $advertised = $this->advertisedTipOf($repository, $branch);
        $tracked = $this->trackedTipOf($repository, $tracking);

        if ('' === $advertised || $advertised !== $tracked) {
            throw BaseNotCurrent::of($tracking, $tracked, $advertised);
        }

        return $tracked;
    }

    /**
     * @throws NetworkGitFailed
     * @throws RepositoryAttributesRefused
     * @throws RuntimeException
     */
    private function advertisedTipOf(LocalRepository $repository, string $branch): string
    {
        $listing = $this->network->runOnce($this->hardened->call($repository->path, 'ls-remote', '--', self::REMOTE, $branch), self::NETWORK_TIMEOUT_SECONDS);

        return 1 === preg_match('/^([0-9a-f]{40,64})\t'.preg_quote($branch, '/').'$/m', $listing, $match) ? $match[1] : '';
    }

    /**
     * @throws RepositoryAttributesRefused
     * @throws RuntimeException
     */
    private function trackedTipOf(LocalRepository $repository, string $tracking): string
    {
        $call = $this->hardened->call($repository->path, 'rev-parse', '--verify', '--quiet', '--end-of-options', $tracking.'^{commit}');
        $process = new Process([...$call->command], $call->directory, [...$call->environment], timeout: self::CONFIG_TIMEOUT_SECONDS);
        $process->run();

        return $process->isSuccessful() ? trim($process->getOutput()) : '';
    }

    private function numberOf(ChangeId $change): ?string
    {
        return 1 === preg_match(self::PULL_REQUEST, trim($change->value), $match) ? $match[1] : null;
    }

    // Read from the clone's config, because the clone, not the watch, names where it was cloned from; as `git remote get-url` reads it, because that is the URL a fetch uses: the first of several, with `insteadOf` applied, where `git config --get` returns the last one as written.
    /**
     * @throws RepositoryAttributesRefused
     * @throws RuntimeException
     */
    private function fetchesFrom(LocalRepository $repository): bool
    {
        $call = $this->hardened->call($repository->path, 'remote', 'get-url', self::REMOTE);
        $process = new Process([...$call->command], $call->directory, [...$call->environment], timeout: self::CONFIG_TIMEOUT_SECONDS);
        $process->run();

        return $process->isSuccessful() && 1 === preg_match(self::FETCHABLE_URL, trim($process->getOutput()));
    }

    // No submodule recursion, so the fetch contacts only origin and only for the requested ref.
    /**
     * @throws NetworkGitFailed
     * @throws RepositoryAttributesRefused
     */
    private function fetchRefspec(LocalRepository $repository, string $refspec): void
    {
        $this->network->runOnce($this->hardened->call($repository->path, 'fetch', '--quiet', '--no-tags', '--no-write-fetch-head', '--no-recurse-submodules', '--', self::REMOTE, $refspec), self::NETWORK_TIMEOUT_SECONDS);
    }
}
