<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadReview;
use Intakt\Plugin\Forge\Contract\HeadReviews;
use Intakt\Plugin\GitHubForge\Contract\InstallationDoesNotMatchConfiguration;
use Intakt\Plugin\GitHubForge\Contract\InstallationNotReadBack;
use Intakt\Plugin\GitHubForge\Contract\InstallationTokenNotMinted;
use Intakt\Plugin\GitHubForge\Domain\RefusedCredentials;
use JsonException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

// Apart from GitHubForge's reads of the diff, because the builder's rework input needs only the pull request's text and the reviews written on its head, read through the same installation-token client.
final readonly class GitHubChangeReads implements HeadReviews, ChangeTexts
{
    private const int PAGE_SIZE = 100;
    // A listing of more pages than this fails, because reading on has no end a command could wait for.
    private const int MAX_PAGES = 10;
    private const int NOT_FOUND = 404;
    // The hidden markers of Intakt's own reviews and verdict comments (GitHubForge), so its published findings are not read back as another reviewer's.
    private const array OWN_MARKERS = ['<!-- intakt-review-token:', '<!-- intakt-verdict:'];

    public function __construct(
        private GitHubCalls $calls,
        private CheckedInstallationTokens $tokens,
    ) {
    }

    /**
     * @throws ForgeRateLimited
     */
    public function publishedOf(string $project, ChangeId $change): ChangeText
    {
        $pull = $this->read(PullRequestAddress::of($change)->pullRequestPath(), [], $change);

        // Because a body that was never written is null on GitHub, while a title is never empty.
        $title = $pull['title'] ?? null;
        $body = $pull['body'] ?? '';

        if (!is_string($title) || !is_string($body)) {
            throw new ForgeReadFailed('GitHub answered a pull request without its title or body as text.');
        }

        return new ChangeText($title, $body);
    }

    /**
     * @throws ForgeRateLimited
     */
    public function writtenOn(string $project, ChangeId $change, CommitId $head): array
    {
        $path = PullRequestAddress::of($change)->pullRequestPath().'/reviews';
        $written = [];

        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $reviews = $this->read($path, ['per_page' => self::PAGE_SIZE, 'page' => $page], $change);

            if (!array_is_list($reviews)) {
                throw new ForgeReadFailed('GitHub answered a listing of reviews that is not a list.');
            }

            $written = [...$written, ...array_filter(array_map(fn (mixed $review): ?HeadReview => $this->reviewOn($review, $head), $reviews))];

            if (count($reviews) < self::PAGE_SIZE) {
                return $written;
            }
        }

        throw new ForgeReadFailed('GitHub lists more reviews of a pull request than this forge reads.');
    }

    private function reviewOn(mixed $review, CommitId $head): ?HeadReview
    {
        if (!is_array($review)) {
            throw new ForgeReadFailed('GitHub listed a review that is not an object.');
        }

        $body = $review['body'] ?? null;
        $commit = $review['commit_id'] ?? null;
        $user = $review['user'] ?? null;
        $author = is_array($user) ? ($user['login'] ?? null) : null;

        // Because a deleted account has no user and a review without a text has an empty or null body, and neither says anything to act on.
        if (!is_string($body) || '' === trim($body) || !is_string($commit) || !is_string($author)) {
            return null;
        }

        if (!hash_equals($head->hash, strtolower($commit)) || array_any(self::OWN_MARKERS, static fn (string $marker): bool => str_contains($body, $marker))) {
            return null;
        }

        return new HeadReview($author, $body);
    }

    /**
     * @param array<string, int|string> $query
     *
     * @return array<mixed>
     *
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    private function read(string $path, array $query, ChangeId $change): array
    {
        try {
            $response = $this->calls->asInstallation('GET', $path, ['auth_bearer' => $this->bearer(), 'query' => $query, 'headers' => ['Accept' => 'application/vnd.github+json']]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }

        if (self::NOT_FOUND === $status) {
            throw ChangeNotFound::named($change);
        }

        if ($status < 200 || $status >= 300) {
            throw new ForgeReadFailed(sprintf('GitHub answered %d to a read.', $status), previous: RefusedCredentials::STATUS === $status ? new ForgeCredentialsRefused() : null);
        }

        try {
            $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub answered something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        return is_array($data) ? $data : throw new ForgeReadFailed('GitHub answered JSON that is not an object or a list.');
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
}
