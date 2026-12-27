<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

// When a pull request's branch was last pushed to a head, from GitHub's own record of the branch, because a commit's dates are written by whoever made it.
final readonly class GitHubHeadPushes
{
    // The two parts of a repository's name as GitHub spells them, because they go into an API path and `.` or `..` would lead the token elsewhere.
    private const string REPOSITORY = '#\A([A-Za-z0-9_-]+)/(?!\.+\z)([A-Za-z0-9_.-]+)\z#';

    public function __construct(
        private PullRequestReads $reads,
        private GitHubMoments $moments,
    ) {
    }

    // Null when GitHub shows no such push: the branch moved on since the listing, its fork is gone or out of the App's reach, or the record does not list the push yet.
    /**
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function newestTo(ChangeId $change, CommitId $head): ?DateTimeImmutable
    {
        $activity = $this->activityPathOf($this->reads->read(PullRequestAddress::of($change)->pullRequestPath(), $change), $head);

        if (null === $activity) {
            return null;
        }

        try {
            $listed = $this->reads->read($activity, $change);
        } catch (ChangeNotFound) {
            // The branch's record and not the pull request, which was just read, because GitHub answers 404 for a fork the App may not see.
            return null;
        }

        return $this->newestIn($listed, $head);
    }

    // Of the head's own repository, because a fork's pushes are recorded there; newest first, so the first page holds the head's last push.
    /**
     * @param array<mixed> $pull
     *
     * @throws ForgeReadFailed
     */
    private function activityPathOf(array $pull, CommitId $head): ?string
    {
        $source = is_array($pull['head'] ?? null) ? $pull['head'] : [];
        $branch = $source['ref'] ?? null;
        $commit = $source['sha'] ?? null;

        if (!is_string($branch) || '' === $branch || !is_string($commit) || !array_key_exists('repo', $source)) {
            throw new ForgeReadFailed('GitHub answered a pull request without its head branch.');
        }

        if (null === $source['repo'] || strtolower($commit) !== $head->hash) {
            return null;
        }

        $name = is_array($source['repo']) ? ($source['repo']['full_name'] ?? null) : null;

        if (!is_string($name) || 1 !== preg_match(self::REPOSITORY, $name, $repository)) {
            throw new ForgeReadFailed('GitHub answered a pull request whose head repository has no name this forge can read.');
        }

        return sprintf('/repos/%s/%s/activity?%s', $repository[1], $repository[2], http_build_query(['ref' => 'refs/heads/'.$branch, 'direction' => 'desc', 'per_page' => 100]));
    }

    /**
     * @param array<mixed> $listed
     *
     * @throws ForgeReadFailed
     */
    private function newestIn(array $listed, CommitId $head): ?DateTimeImmutable
    {
        if (!array_is_list($listed)) {
            throw new ForgeReadFailed('GitHub answered a branch\'s pushes as something other than a list.');
        }

        foreach ($listed as $entry) {
            $push = $this->pushIn($entry);

            if (strtolower($push['commit']) === $head->hash) {
                return $this->moments->parse($push['at']);
            }
        }

        return null;
    }

    /**
     * @return array{commit: string, at: string}
     *
     * @throws ForgeReadFailed
     */
    private function pushIn(mixed $entry): array
    {
        $commit = is_array($entry) ? ($entry['after'] ?? null) : null;
        $at = is_array($entry) ? ($entry['timestamp'] ?? null) : null;

        return is_string($commit) && is_string($at) ? ['commit' => $commit, 'at' => $at] : throw new ForgeReadFailed('GitHub listed a push without its commit or time.');
    }
}
