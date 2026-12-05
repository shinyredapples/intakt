<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadReview;
use Intakt\Plugin\Forge\Contract\HeadReviews;
use Intakt\Plugin\GitHubForge\Contract\TrustNotChecked;
use Intakt\Plugin\GitHubForge\Domain\SteeringTrust;

// Apart from GitHubForge's reads of the diff, because the builder's rework input needs only the pull request's text and the reviews written on its head. Only reviews of accounts whose comments would steer count (the steering rule, asked once per author and read), because the builder acts on what they say: AGENTS.md.
final readonly class GitHubChangeReads implements HeadReviews, ChangeTexts
{
    // The hidden markers of Intakt's own reviews and verdict comments (GitHubForge), so its published findings are not read back as another reviewer's; they count only from Intakt's identities, because anyone can quote them.
    private const array OWN_MARKERS = ['<!-- intakt-review-token:', '<!-- intakt-verdict:'];
    private const array OWN_IDENTITIES = [SteeringTrust::OwnIdentity, SteeringTrust::Maintainer];

    public function __construct(
        private PullRequestReads $reads,
        private SteeringTrustCheck $trust,
    ) {
    }

    /**
     * @throws ForgeRateLimited
     */
    public function publishedOf(string $project, ChangeId $change): ChangeText
    {
        $pull = $this->reads->read(PullRequestAddress::of($change)->pullRequestPath(), $change);

        // Because a body that was never written is null on GitHub, while a title is never empty.
        $title = $pull['title'] ?? null;
        $body = $pull['body'] ?? '';

        if (!is_string($title) || !is_string($body)) {
            throw new ForgeReadFailed('GitHub answered a pull request without its title or body as text.');
        }

        return new ChangeText($title, $body);
    }

    // A review's line comments belong to its text, because a review often leaves its summary empty and says everything on the lines.
    /**
     * @throws ForgeRateLimited
     */
    public function writtenOn(string $project, ChangeId $change, CommitId $head): array
    {
        $pull = PullRequestAddress::of($change);
        $reviews = array_values(array_filter(array_map(fn (mixed $review): ?array => $this->reviewOn($review, $head), $this->reads->listed($pull->pullRequestPath().'/reviews', $change))));

        if ([] === $reviews) {
            return [];
        }

        $comments = $this->commentsByReview($this->reads->listed($pull->pullRequestPath().'/comments', $change));
        $texts = array_filter(array_map(static fn (array $review): HeadReview => self::withComments($review, $comments[$review['id']] ?? []), $reviews), static fn (HeadReview $review): bool => '' !== $review->body);

        return $this->ofTrustedOthers($pull, array_values($texts));
    }

    /**
     * @return array{id: int, author: string, body: string}|null
     */
    private function reviewOn(mixed $review, CommitId $head): ?array
    {
        if (!is_array($review)) {
            throw new ForgeReadFailed('GitHub listed a review that is not an object.');
        }

        $id = $review['id'] ?? null;
        $body = $review['body'] ?? '';
        $commit = $review['commit_id'] ?? null;
        $user = $review['user'] ?? null;
        $author = is_array($user) ? ($user['login'] ?? null) : null;

        // Because a deleted account has no user and says nothing anyone with write access stands behind.
        if (!is_int($id) || !is_string($body) || !is_string($commit) || !is_string($author) || !hash_equals($head->hash, strtolower($commit))) {
            return null;
        }

        return ['id' => $id, 'author' => $author, 'body' => $body];
    }

    /**
     * @param list<mixed> $comments
     *
     * @return array<int, list<string>>
     */
    private function commentsByReview(array $comments): array
    {
        $byReview = [];

        foreach (array_filter(array_map($this->commentOf(...), $comments)) as $comment) {
            $byReview[$comment['review']][] = $comment['text'];
        }

        return $byReview;
    }

    /**
     * @param array{id: int, author: string, body: string} $review
     * @param list<string>                                 $comments
     */
    private static function withComments(array $review, array $comments): HeadReview
    {
        return new HeadReview($review['author'], implode("\n\n", array_filter([trim($review['body']), ...$comments], static fn (string $part): bool => '' !== $part)));
    }

    /**
     * @param list<HeadReview> $reviews
     *
     * @return list<HeadReview>
     *
     * @throws ForgeReadFailed
     */
    private function ofTrustedOthers(PullRequestAddress $pull, array $reviews): array
    {
        $trust = [];
        $kept = [];

        foreach ($reviews as $review) {
            $trust[strtolower($review->author)] ??= $this->trustOf($pull, $review->author);
            $byOwnIdentity = in_array($trust[strtolower($review->author)], self::OWN_IDENTITIES, true);

            if ($trust[strtolower($review->author)]->steers() && (!$byOwnIdentity || !array_any(self::OWN_MARKERS, static fn (string $marker): bool => str_contains($review->body, $marker)))) {
                $kept[] = $review;
            }
        }

        return $kept;
    }

    /**
     * @return array{review: int, text: string}|null
     */
    private function commentOf(mixed $comment): ?array
    {
        if (!is_array($comment)) {
            throw new ForgeReadFailed('GitHub listed a review comment that is not an object.');
        }

        $review = $comment['pull_request_review_id'] ?? null;
        $body = $comment['body'] ?? null;
        $path = $comment['path'] ?? null;

        if (!is_int($review) || !is_string($body) || '' === trim($body)) {
            return null;
        }

        return ['review' => $review, 'text' => is_string($path) ? sprintf("On %s:\n%s", $path, trim($body)) : trim($body)];
    }

    // A check that cannot answer fails the read, because leaving the review out would hide what a writer asked for, and keeping it would let anyone steer.
    private function trustOf(PullRequestAddress $pull, string $author): SteeringTrust
    {
        try {
            return $this->trust->check($pull->owner.'/'.$pull->repository, $author);
        } catch (TrustNotChecked $unchecked) {
            throw new ForgeReadFailed('The write access of a reviewer could not be checked: '.$unchecked->getMessage(), previous: $unchecked);
        }
    }
}
