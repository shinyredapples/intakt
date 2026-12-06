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
use Psr\Log\LoggerInterface;

// Apart from GitHubForge's reads of the diff, because the builder's rework input needs only the pull request's text and what was written on its head. Only accounts whose comments would steer count (the steering rule, asked once per author and read), because the builder acts on what they say: AGENTS.md.
final readonly class GitHubChangeReads implements HeadReviews, ChangeTexts
{
    // The hidden markers of Intakt's own reviews and verdict comments (GitHubForge), so its published findings are not read back as another reviewer's; they count only from Intakt's own App, because anyone can quote them.
    private const array OWN_MARKERS = ['<!-- intakt-review-token:', '<!-- intakt-verdict:'];

    public function __construct(
        private PullRequestReads $reads,
        private SteeringTrustCheck $trust,
        private LoggerInterface $logger,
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

    // Line comments on the head count too, because a review often leaves its summary empty and says everything on the lines.
    /**
     * @throws ForgeRateLimited
     */
    public function writtenOn(string $project, ChangeId $change, CommitId $head): array
    {
        $pull = PullRequestAddress::of($change);
        $reviews = array_values(array_filter(array_map(fn (mixed $review): ?array => $this->reviewOn($review, $head), $this->reads->listed($pull->pullRequestPath().'/reviews', $change))));
        $comments = array_values(array_filter(array_map(fn (mixed $comment): ?array => $this->commentOn($comment, $head), $this->reads->listed($pull->pullRequestPath().'/comments', $change))));
        $trust = $this->trustOfAuthors($pull, [...array_column($reviews, 'author'), ...array_column($comments, 'author')]);

        return $this->ofTrustedOthers($reviews, $comments, $trust);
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
        $author = $this->authorOf($review);

        // Because a deleted account has no user and says nothing anyone with write access stands behind.
        if (!is_int($id) || !is_string($body) || !is_string($commit) || null === $author || !hash_equals($head->hash, strtolower($commit))) {
            return null;
        }

        return ['id' => $id, 'author' => $author, 'body' => trim($body)];
    }

    /**
     * @return array{review: ?int, author: string, text: string}|null
     */
    private function commentOn(mixed $comment, CommitId $head): ?array
    {
        if (!is_array($comment)) {
            throw new ForgeReadFailed('GitHub listed a review comment that is not an object.');
        }

        $review = $comment['pull_request_review_id'] ?? null;
        $body = $comment['body'] ?? null;
        $commit = $comment['commit_id'] ?? null;
        $author = $this->authorOf($comment);

        if (!is_string($body) || '' === trim($body) || !is_string($commit) || null === $author || !hash_equals($head->hash, strtolower($commit))) {
            return null;
        }

        return ['review' => is_int($review) ? $review : null, 'author' => $author, 'text' => $this->placeOf($comment).trim($body)];
    }

    /**
     * @param array<mixed> $written
     */
    private function authorOf(array $written): ?string
    {
        $user = $written['user'] ?? null;
        $login = is_array($user) ? ($user['login'] ?? null) : null;

        return is_string($login) ? $login : null;
    }

    // The file and line a comment sits on, because a finding on a line says little without them.
    /**
     * @param array<mixed> $comment
     */
    private function placeOf(array $comment): string
    {
        $path = $comment['path'] ?? null;
        $line = $comment['line'] ?? null;

        if (!is_string($path)) {
            return '';
        }

        return is_int($line) ? sprintf("On %s line %d:\n", $path, $line) : sprintf("On %s:\n", $path);
    }

    // A check that cannot answer leaves that author out for the whole read, because only an account known to have write access may steer the builder and a later answer for the same author must not let part of their text in.
    /**
     * @param list<string> $authors
     *
     * @return array<string, ?SteeringTrust>
     */
    private function trustOfAuthors(PullRequestAddress $pull, array $authors): array
    {
        $trust = [];

        foreach ($authors as $author) {
            $key = self::keyOf($author);

            if (!array_key_exists($key, $trust)) {
                $trust[$key] = $this->trustOf($pull, $author);
            }
        }

        return $trust;
    }

    // Without case, because GitHub logins are case-insensitive and the trust read and the joining must name the same account.
    private static function keyOf(string $author): string
    {
        return strtolower($author);
    }

    private function trustOf(PullRequestAddress $pull, string $author): ?SteeringTrust
    {
        try {
            return $this->trust->check($pull->owner.'/'.$pull->repository, $author);
        } catch (TrustNotChecked $unchecked) {
            $this->logger->warning('A reviewer whose write access could not be checked is left out of the rework input.', ['author' => $author, 'exception' => $unchecked]);

            return null;
        }
    }

    // Intakt's own marked reviews go with the line comments Intakt wrote on them, because its findings reach the builder through the act list; a writer's reply on such a review stays, under the writer.
    /**
     * @param list<array{id: int, author: string, body: string}>      $reviews
     * @param list<array{review: ?int, author: string, text: string}> $comments
     * @param array<string, ?SteeringTrust>                           $trust
     *
     * @return list<HeadReview>
     */
    private function ofTrustedOthers(array $reviews, array $comments, array $trust): array
    {
        $own = array_column(array_filter($reviews, static fn (array $review): bool => self::isOwn($review, $trust)), 'id');
        $others = array_filter($reviews, static fn (array $review): bool => !in_array($review['id'], $own, true) && self::steers($trust, $review['author']));
        $comments = array_filter($comments, static fn (array $comment): bool => (!in_array($comment['review'], $own, true) || SteeringTrust::OwnIdentity !== $trust[self::keyOf($comment['author'])]) && self::steers($trust, $comment['author']));

        return $this->joined(array_values($others), array_values($comments));
    }

    /**
     * @param array{id: int, author: string, body: string} $review
     * @param array<string, ?SteeringTrust>                $trust
     */
    private static function isOwn(array $review, array $trust): bool
    {
        return SteeringTrust::OwnIdentity === $trust[self::keyOf($review['author'])] && array_any(self::OWN_MARKERS, static fn (string $marker): bool => str_contains($review['body'], $marker));
    }

    /**
     * @param array<string, ?SteeringTrust> $trust
     */
    private static function steers(array $trust, string $author): bool
    {
        return $trust[self::keyOf($author)]?->steers() ?? false;
    }

    // A comment goes with its review only when the same account wrote both, so a review with an empty summary is read as its comments and a reply keeps its own author; every other comment (another account's reply, or one whose review is not on the head) stands alone.
    /**
     * @param list<array{id: int, author: string, body: string}>      $reviews
     * @param list<array{review: ?int, author: string, text: string}> $comments
     *
     * @return list<HeadReview>
     */
    private function joined(array $reviews, array $comments): array
    {
        $read = array_map(static fn (array $review): HeadReview => new HeadReview($review['author'], implode("\n\n", array_filter(
            [$review['body'], ...array_column(array_filter($comments, static fn (array $comment): bool => self::joins($comment, $review)), 'text')],
            static fn (string $part): bool => '' !== $part,
        ))), $reviews);
        $alone = array_filter($comments, static fn (array $comment): bool => !array_any($reviews, static fn (array $review): bool => self::joins($comment, $review)));

        return array_values(array_filter([...$read, ...array_map(static fn (array $comment): HeadReview => new HeadReview($comment['author'], $comment['text']), array_values($alone))], static fn (HeadReview $review): bool => '' !== $review->body));
    }

    /**
     * @param array{review: ?int, author: string, text: string} $comment
     * @param array{id: int, author: string, body: string}      $review
     */
    private static function joins(array $comment, array $review): bool
    {
        return $comment['review'] === $review['id'] && self::keyOf($comment['author']) === self::keyOf($review['author']);
    }
}
