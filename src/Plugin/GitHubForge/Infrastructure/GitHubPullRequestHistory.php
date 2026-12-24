<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\PastPullRequest;
use Intakt\Plugin\Forge\Contract\PastPullRequests;
use Intakt\Plugin\Forge\Contract\PullRequestHistory;
use Intakt\Plugin\GitHubForge\Contract\ClosingReferences;
use JsonException;
use Override;
use stdClass;

final readonly class GitHubPullRequestHistory implements PullRequestHistory
{
    public const int PAGE_SIZE = 100;
    // Enough for years of a project's pull requests, and an end all the same, because a report must not spend the installation's whole hour on one listing.
    public const int MAX_PAGES = 50;

    public function __construct(
        private PartIssueCalls $calls,
        private WatchedRepositories $repositories,
        private BudgetReserve $reserve,
        private GitHubMoments $moments,
        private ClosingReferences $closing,
    ) {
    }

    // By creation, because that order never changes while the pages are read: a new pull request only moves others to a later page, where they are listed twice and kept once.
    #[Override]
    public function of(string $project): PastPullRequests
    {
        $path = $this->repositories->addressOf($project)->path().'/pulls';
        $pulls = [];

        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $read = $this->pageOf($path, $page);

            foreach ($this->listedIn($read->body) as $listed) {
                $pull = $this->pastPullRequest($listed);
                $pulls[$pull->id->value] ??= $pull;
            }

            if (!$read->hasNextPage) {
                return new PastPullRequests(array_values($pulls), true);
            }
        }

        return new PastPullRequests(array_values($pulls), false);
    }

    // The reserve is asked before every page, because a long listing can itself use up what was above it, and a report can wait while the heads cannot.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function pageOf(string $path, int $page): IssueRead
    {
        $this->reserve->admitInformational();

        return $this->calls->read($path, ['state' => 'all', 'sort' => 'created', 'direction' => 'desc', 'per_page' => self::PAGE_SIZE, 'page' => $page]);
    }

    // Decoded as objects, because only then does an empty object stay apart from an empty list.
    /**
     * @return list<stdClass>
     *
     * @throws ForgeReadFailed
     */
    private function listedIn(string $body): array
    {
        try {
            $pulls = json_decode($body, false, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub answered a listing of pull requests with something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        if (!is_array($pulls)) {
            throw new ForgeReadFailed('GitHub answered a listing of pull requests that is not a list.');
        }

        return array_values(array_map(static fn (mixed $pull): stdClass => $pull instanceof stdClass ? $pull : throw new ForgeReadFailed('GitHub listed a pull request that is not an object.'), $pulls));
    }

    /**
     * @throws ForgeReadFailed
     */
    private function pastPullRequest(stdClass $pull): PastPullRequest
    {
        return new PastPullRequest(
            $this->addressOf($pull),
            $this->authorOf($pull),
            $this->closing->in($this->textIn($pull, 'body') ?? ''),
            $this->momentIn($pull, 'created_at') ?? throw new ForgeReadFailed('GitHub listed a pull request without the moment it was opened.'),
            $this->momentIn($pull, 'closed_at'),
            $this->momentIn($pull, 'merged_at'),
        );
    }

    /**
     * @throws ForgeReadFailed
     */
    private function addressOf(stdClass $pull): ChangeId
    {
        $id = new ChangeId($this->textIn($pull, 'html_url') ?? throw new ForgeReadFailed('GitHub listed a pull request without its address.'));

        try {
            // Only an address the forge's other reads accept, because the ledger names a pull request by it.
            PullRequestAddress::of($id);
        } catch (ChangeNotFound $invalid) {
            throw new ForgeReadFailed('GitHub listed a pull request this forge cannot read.', $invalid->getCode(), previous: $invalid);
        }

        return $id;
    }

    // Null only as GitHub gives a deleted account, because any other unreadable author would drop the pull request from a report unseen.
    /**
     * @throws ForgeReadFailed
     */
    private function authorOf(stdClass $pull): ?string
    {
        $author = $pull->user ?? null;

        if (null === $author) {
            return null;
        }

        if (!$author instanceof stdClass) {
            throw new ForgeReadFailed('GitHub listed a pull request whose author is not an account.');
        }

        return $this->textIn($author, 'login') ?? throw new ForgeReadFailed('GitHub listed a pull request whose author has no name.');
    }

    // Null for a field GitHub left empty, and a failed read for any other value, because a skipped merge or author would change the counts unseen.
    /**
     * @throws ForgeReadFailed
     */
    private function textIn(stdClass $data, string $field): ?string
    {
        $value = get_object_vars($data)[$field] ?? null;

        return null === $value || is_string($value) ? ('' === $value ? null : $value) : throw new ForgeReadFailed(sprintf('GitHub listed a pull request whose "%s" is not a text.', $field));
    }

    /**
     * @throws ForgeReadFailed
     */
    private function momentIn(stdClass $pull, string $field): ?DateTimeImmutable
    {
        $moment = $this->textIn($pull, $field);

        return null === $moment ? null : $this->moments->parse($moment);
    }
}
