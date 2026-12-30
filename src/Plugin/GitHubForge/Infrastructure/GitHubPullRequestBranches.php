<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadBases;
use Intakt\Plugin\Forge\Contract\HeadConflicts;
use Intakt\Plugin\GitHubForge\Contract\BaseConflicts;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubForge\Contract\InstallationDoesNotMatchConfiguration;
use Intakt\Plugin\GitHubForge\Contract\InstallationNotReadBack;
use Intakt\Plugin\GitHubForge\Contract\InstallationTokenNotMinted;
use Intakt\Plugin\GitHubForge\Contract\PullRequestBranches;
use JsonException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

// No listing slot, because the budget reserve paces the one routine listing of each tick and intake asks this whenever it queues a task; the pick's and the review lane's conflict reads take none either, so the watcher's listing and the pick never hold each other back.
final readonly class GitHubPullRequestBranches implements PullRequestBranches, BaseConflicts, HeadConflicts, HeadBases
{
    private const int PAGE_SIZE = 100;
    // A listing of more pages than this fails, because reading on has no end a tick could wait for.
    private const int MAX_PAGES = 10;
    private const int OK = 200;
    private const int UNAUTHORIZED = 401;

    public function __construct(
        private GitHubCalls $calls,
        private CheckedInstallationTokens $tokens,
        private WatchedRepositories $repositories,
        private GitHubMoments $moments,
    ) {
    }

    public function openOf(string $project): array
    {
        $path = $this->repositories->addressOf($project)->path().'/pulls';
        $listed = [];
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $pulls = $this->pageOf($path, $page);
            foreach ($pulls as $pull) {
                $listed[$pull->number] ??= $pull;
            }

            if (count($pulls) < self::PAGE_SIZE) {
                ksort($listed);

                return array_values($listed);
            }
        }

        throw new ForgeReadFailed('GitHub lists more open pull requests than this forge reads.');
    }

    public function conflictsWithBase(string $project, BranchPullRequest $pull): bool
    {
        return $this->conflictsIn($this->openAt($this->repositories->addressOf($project)->path().'/pulls/'.$pull->number, $pull->number, $pull->head), $pull->number);
    }

    // A pull request into another branch than the default one never counts, because `mergeable` speaks of its own base, so its conflict says nothing about main.
    public function conflictsAtHead(string $project, ChangeId $change, CommitId $head): bool
    {
        ['conflicts' => $conflicts, 'intoMain' => $intoMain] = $this->standingAt($project, $change, $head);

        return $conflicts && $intoMain;
    }

    public function mergesIntoMain(string $project, ChangeId $change, CommitId $head): bool
    {
        ['conflicts' => $conflicts, 'intoMain' => $intoMain] = $this->standingAt($project, $change, $head);

        return !$conflicts && $intoMain;
    }

    // Compared with the default branch and not with the pull request's base, because main is what the mirror is behind of.
    public function newestMainIn(string $project, ChangeId $change, CommitId $head): CommitId
    {
        $repository = $this->repositories->addressOf($project);
        $answer = $this->openPullAt($repository, $change, $head);
        $main = implode('/', array_map(rawurlencode(...), explode('/', $this->text($answer, 'base', 'repo', 'default_branch'))));
        $comparison = $this->decode($this->read($repository->path().'/compare/'.$main.'...'.$head->hash, ['per_page' => 1]));

        $mergeBase = $comparison['merge_base_commit'] ?? null;
        $commit = is_array($mergeBase) ? ($mergeBase['sha'] ?? null) : null;

        // Not through text(), because its message speaks of a listed pull request.
        try {
            return new CommitId(is_string($commit) ? $commit : '');
        } catch (CommitIdMalformed $malformed) {
            throw new ForgeReadFailed('GitHub compared a head with main and named no commit id as their merge base.', previous: $malformed);
        }
    }

    /**
     * @return array{conflicts: bool, intoMain: bool}
     *
     * @throws ChangeNotFound
     */
    private function standingAt(string $project, ChangeId $change, CommitId $head): array
    {
        $answer = $this->openPullAt($this->repositories->addressOf($project), $change, $head);

        return [
            'conflicts' => $this->conflictsIn($answer, PullRequestAddress::of($change)->number),
            'intoMain' => $this->text($answer, 'base', 'ref') === $this->text($answer, 'base', 'repo', 'default_branch'),
        ];
    }

    // Only a pull request of the project's own repository, because the token must not read another repository however the change's address is spelled.
    /**
     * @return array<mixed>
     *
     * @throws ChangeNotFound
     */
    private function openPullAt(RepositoryAddress $repository, ChangeId $change, CommitId $head): array
    {
        $address = PullRequestAddress::of($change);
        if (!$address->isIn($repository)) {
            throw ChangeNotFound::named($change);
        }

        return $this->openAt($repository->path().'/pulls/'.$address->number, $address->number, $head);
    }

    /**
     * @return array<mixed>
     */
    private function openAt(string $path, int $number, CommitId $head): array
    {
        $answer = $this->decode($this->read($path, []));
        // A pull request closed since keeps its head and its last `mergeable`, so only its state tells it is no longer open work.
        if ('open' !== $this->text($answer, 'state')) {
            throw new ForgeReadFailed(sprintf('GitHub no longer shows pull request #%d open, so this read says nothing about its head.', $number));
        }

        if ($this->text($answer, 'head', 'sha') !== $head->hash) {
            throw new ForgeReadFailed(sprintf('GitHub holds pull request #%d on another head than the one asked about, so this read says nothing about that one.', $number));
        }

        return $answer;
    }

    // `mergeable` is null while GitHub still works it out, which a read starts, so the next tick usually has the answer.
    /**
     * @param array<mixed> $answer
     */
    private function conflictsIn(array $answer, int $number): bool
    {
        $mergeable = $answer['mergeable'] ?? null;

        return is_bool($mergeable) ? !$mergeable : throw new ForgeReadFailed(sprintf('GitHub has not said yet whether pull request #%d merges with its base.', $number));
    }

    /**
     * @return list<BranchPullRequest>
     */
    private function pageOf(string $path, int $page): array
    {
        $body = $this->read($path, ['state' => 'open', 'per_page' => self::PAGE_SIZE, 'page' => $page]);
        $pulls = $this->decode($body);
        // `{}` decodes to the same empty array as `[]`, so only the answer's first character tells an empty object from an empty list.
        if (!array_is_list($pulls) || !str_starts_with(ltrim($body), '[')) {
            throw new ForgeReadFailed('GitHub answered a listing of pull requests that is not a list.');
        }

        return array_map($this->pullRequestOf(...), $pulls);
    }

    // Every field is required, because a pull request whose branch or author cannot be read may be the task's and must not pass for none.
    private function pullRequestOf(mixed $pull): BranchPullRequest
    {
        if (!is_array($pull)) {
            throw new ForgeReadFailed('GitHub listed a pull request that is not an object.');
        }

        $number = $pull['number'] ?? null;
        if (!is_int($number) || $number < 1) {
            throw new ForgeReadFailed('GitHub listed a pull request without a number.');
        }

        return new BranchPullRequest($number, $this->text($pull, 'head', 'ref'), $this->text($pull, 'user', 'login'), $this->moments->parse($this->text($pull, 'updated_at')), $this->bodyOf($pull), $this->text($pull, 'html_url'), $this->headOf($pull), $this->draftOf($pull));
    }

    /**
     * @param array<mixed> $data
     */
    private function text(array $data, string ...$keys): string
    {
        $value = $data;
        foreach ($keys as $key) {
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }

        return is_string($value) && '' !== $value ? $value : throw new ForgeReadFailed(sprintf('GitHub listed a pull request without "%s".', implode('.', $keys)));
    }

    /**
     * @param array<string, int|string> $query
     *
     * @throws ForgeRateLimited
     */
    private function read(string $path, array $query): string
    {
        try {
            $response = $this->calls->asInstallation('GET', $path, ['auth_bearer' => $this->bearer(), 'query' => $query, 'headers' => ['Accept' => 'application/vnd.github+json']]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }

        // Only a whole page counts, because another 2xx such as `206 Partial Content` would list part of a page as all of it.
        if (self::OK !== $status) {
            throw new ForgeReadFailed(sprintf('GitHub answered %d to a read.', $status), previous: self::UNAUTHORIZED === $status ? new ForgeCredentialsRefused() : null);
        }

        return $body;
    }

    private function bearer(): string
    {
        try {
            return $this->tokens->current()->value;
        } catch (InstallationTokenNotMinted $notMinted) {
            throw new ForgeReadFailed('No GitHub installation token for a read.', $notMinted->getCode(), previous: $notMinted);
        } catch (InstallationNotReadBack|InstallationDoesNotMatchConfiguration $refused) {
            throw new ForgeReadFailed('No GitHub read before the installation is confirmed: '.$refused->getMessage(), $refused->getCode(), previous: $refused);
        }
    }

    // Not chained to the client's exception, because its trace holds the request options with the bearer token.
    private function unreachable(string $failure): ForgeReadFailed
    {
        return new ForgeReadFailed(sprintf('GitHub could not be reached (%s).', $failure));
    }

    /**
     * @return array<mixed>
     */
    private function decode(string $body): array
    {
        try {
            $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub answered something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        return is_array($data) ? $data : throw new ForgeReadFailed('GitHub answered JSON that is not an object or a list.');
    }

    // The key is required though GitHub answers null for a pull request without a description, because an answer that leaves the body out would pass for one that closes no task.
    /**
     * @param array<mixed> $pull
     */
    private function bodyOf(array $pull): string
    {
        $body = array_key_exists('body', $pull) ? ($pull['body'] ?? '') : null;

        return is_string($body) ? $body : throw new ForgeReadFailed('GitHub listed a pull request without "body".');
    }

    /**
     * @param array<mixed> $pull
     */
    private function headOf(array $pull): CommitId
    {
        try {
            return new CommitId($this->text($pull, 'head', 'sha'));
        } catch (CommitIdMalformed $malformed) {
            throw new ForgeReadFailed('GitHub listed a pull request whose "head.sha" is no commit id.', previous: $malformed);
        }
    }

    // Required, because a pull request whose flag cannot be read would be left out of the heads in flight or counted by a guess.
    /**
     * @param array<mixed> $pull
     */
    private function draftOf(array $pull): bool
    {
        $draft = $pull['draft'] ?? null;

        return is_bool($draft) ? $draft : throw new ForgeReadFailed('GitHub listed a pull request without "draft".');
    }
}
