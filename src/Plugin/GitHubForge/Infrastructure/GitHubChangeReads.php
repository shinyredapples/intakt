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
        $author = self::authorOf($review);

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
        $author = self::authorOf($comment);

        if (!is_string($body) || '' === trim($body) || !is_string($commit) || null === $author || !hash_equals($head->hash, strtolower($commit))) {
            return null;
        }

        return ['review' => is_int($review) ? $review : null, 'author' => $author, 'text' => self::placeOf($comment).trim($body)];
    }

    /**
     * @param array<mixed> $written
     */
    private static function authorOf(array $written): ?string
    {
        $user = $written['user'] ?? null;
        $login = is_array($user) ? ($user['login'] ?? null) : null;

        return is_string($login) ? $login : null;
    }

    // The file and line a comment sits on, because a finding on a line says little without them.
    /**
     * @param array<mixed> $comment
     */
    private static function placeOf(array $comment): string
    {
        $path = $comment['path'] ?? null;
        $line = $comment['line'] ?? null;

        if (!is_string($path)) {
            return '';
        }

        return is_int($line) ? sprintf("On %s line %d:\n", $path, $line) : sprintf("On %s:\n", $path);
    }

    // A check that cannot answer leaves that author out, because only an account known to have write access may steer the builder.
    /**
     * @param list<string> $authors
     *
     * @return array<string, ?SteeringTrust>
     */
    private function trustOfAuthors(PullRequestAddress $pull, array $authors): array
    {
        $trust = [];

        foreach ($authors as $author) {
            $trust[strtolower($author)] ??= $this->trustOf($pull, $author);
        }

        return $trust;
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

    // A comment goes with its review, so a review with an empty summary is read as its comments; one whose review is not on the head (it moved with the code) stands alone.
    /**
     * @param list<array{id: int, author: string, body: string}>        $reviews
     * @param list<array{review: ?int, author: string, text: string}>   $comments
     * @param array<string, ?SteeringTrust>                             $trust
     *
     * @return list<HeadReview>
     */
    private function ofTrustedOthers(array $reviews, array $comments, array $trust): array
    {
        $kept = [];
        $own = [];

        foreach ($reviews as $review) {
            $answer = $trust[strtolower($review['author'])];

            if (SteeringTrust::OwnIdentity === $answer && array_any(self::OWN_MARKERS, static fn (string $marker): bool => str_contains($review['body'], $marker))) {
                $own[] = $review['id'];
            } elseif ($answer?->steers() ?? false) {
                $kept[$review['id']] = ['author' => $review['author'], 'parts' => '' === $review['body'] ? [] : [$review['body']]];
            }
        }

        $alone = [];

        foreach ($comments as $comment) {
            if (in_array($comment['review'], $own, true) || !($trust[strtolower($comment['author'])]?->steers() ?? false)) {
                continue;
            }

            if (null !== $comment['review'] && isset($kept[$comment['review']])) {
                $kept[$comment['review']]['parts'][] = $comment['text'];
            } else {
                $alone[] = new HeadReview($comment['author'], $comment['text']);
            }
        }

        $read = array_map(static fn (array $review): HeadReview => new HeadReview($review['author'], implode("\n\n", $review['parts'])), array_filter($kept, static fn (array $review): bool => [] !== $review['parts']));

        return [...array_values($read), ...$alone];
    }
}
