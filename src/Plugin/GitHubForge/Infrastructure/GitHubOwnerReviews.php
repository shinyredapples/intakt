<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;

// The owner's own submitted reviews of single heads. GitHub ties a review to the commit it was given on, so no push time is needed to tell whether the head existed.
final readonly class GitHubOwnerReviews
{
    private const string PERSON = 'User';
    private const string APPROVED = 'APPROVED';
    private const string CHANGES_REQUESTED = 'CHANGES_REQUESTED';
    private const string DISMISSED = 'DISMISSED';
    // Neither decides, because a comment approves nothing and a pending review is not submitted yet.
    private const array UNDECIDED = ['COMMENTED', 'PENDING'];

    public function __construct(
        private PullRequestReads $reads,
        private GitHubMoments $moments,
    ) {
    }

    // By the head's commit id, from one listing. Beside each head's own the approving reviews whose commit is gone, because such a review still stands on a head nobody can name any more.
    /**
     * @param non-empty-list<CommitId> $heads
     *
     * @return array<string, array{decisions: list<OwnerHeadDecision>, dismissed: list<DateTimeImmutable>, unplaced: list<OwnerHeadDecision>}>
     *
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function onEach(ChangeId $change, array $heads, string $owner): array
    {
        $listed = array_map(static fn (mixed $review): array => is_array($review) ? $review : throw new ForgeReadFailed('GitHub listed a review that is not an object.'), $this->reads->listed(PullRequestAddress::of($change)->pullRequestPath().'/reviews', $change));
        $unplaced = $this->unplacedIn($listed, $owner);
        $reviews = [];

        foreach ($heads as $head) {
            $reviews[$head->hash] = [...$this->on($head, $listed, $owner), 'unplaced' => $unplaced];
        }

        return $reviews;
    }

    /**
     * @param list<array<mixed>> $listed
     *
     * @return list<OwnerHeadDecision>
     *
     * @throws ForgeReadFailed
     */
    private function unplacedIn(array $listed, string $owner): array
    {
        $unplaced = array_filter($listed, fn (array $review): bool => array_key_exists('commit_id', $review) && null === $review['commit_id'] && self::APPROVED === ($review['state'] ?? null) && null !== ($review['user'] ?? null) && $this->isThePerson($review['user'], $owner));

        return array_values(array_map($this->approvalBy(...), $unplaced));
    }

    /**
     * @param list<array<mixed>> $listed
     *
     * @return array{decisions: list<OwnerHeadDecision>, dismissed: list<DateTimeImmutable>}
     *
     * @throws ForgeReadFailed
     */
    private function on(CommitId $head, array $listed, string $owner): array
    {
        $decisions = [];
        $dismissed = [];

        foreach ($listed as $review) {
            if (!$this->isTheOwnersOn($review, $head, $owner)) {
                continue;
            }

            $state = $review['state'] ?? null;

            match (true) {
                self::APPROVED === $state => $decisions[] = $this->approvalBy($review),
                self::CHANGES_REQUESTED === $state => $decisions[] = new OwnerHeadDecision(OwnerDecisionKind::Changes, $this->submittedAt($review), $this->noteOf($review)),
                self::DISMISSED === $state => $dismissed[] = $this->submittedAt($review),
                in_array($state, self::UNDECIDED, true) => null,
                default => throw new ForgeReadFailed('GitHub listed a review of the owner in a state this forge does not know.'),
            };
        }

        return ['decisions' => $decisions, 'dismissed' => $dismissed];
    }

    // A null user or commit is skipped and not refused, because GitHub answers so for a deleted account or a commit that is gone, and neither is the owner's word on this head.
    /**
     * @param array<mixed> $review
     *
     * @throws ForgeReadFailed
     */
    private function isTheOwnersOn(array $review, CommitId $head, string $owner): bool
    {
        if (!array_key_exists('user', $review) || !array_key_exists('commit_id', $review)) {
            throw new ForgeReadFailed('GitHub listed a review without its author or commit.');
        }

        if (null === $review['user'] || null === $review['commit_id']) {
            return false;
        }

        $commit = is_string($review['commit_id']) ? strtolower($review['commit_id']) : throw new ForgeReadFailed('GitHub listed a review whose commit this forge cannot read.');

        // Not one an App submitted with a person's token either, where GitHub says so, as for a comment.
        return $this->isThePerson($review['user'], $owner) && null === ($review['performed_via_github_app'] ?? null) && $commit === $head->hash;
    }

    /**
     * @throws ForgeReadFailed
     */
    private function isThePerson(mixed $user, string $owner): bool
    {
        $login = is_array($user) ? ($user['login'] ?? null) : null;
        $type = is_array($user) ? ($user['type'] ?? null) : null;

        if (!is_string($login) || !is_string($type)) {
            throw new ForgeReadFailed('GitHub listed a review whose author this forge cannot read.');
        }

        return self::PERSON === $type && 0 === strcasecmp($login, $owner);
    }

    // With GitHub's id of the review, because that alone still names it once its commit is gone.
    /**
     * @param array<mixed> $review
     *
     * @throws ForgeReadFailed
     */
    private function approvalBy(array $review): OwnerHeadDecision
    {
        $id = $review['id'] ?? null;

        return is_int($id) ? new OwnerHeadDecision(OwnerDecisionKind::Approval, $this->submittedAt($review), '', (string) $id) : throw new ForgeReadFailed('GitHub listed an approving review without its id.');
    }

    /**
     * @param array<mixed> $review
     *
     * @throws ForgeReadFailed
     */
    private function submittedAt(array $review): DateTimeImmutable
    {
        $submitted = $review['submitted_at'] ?? null;

        return is_string($submitted) ? $this->moments->parse($submitted) : throw new ForgeReadFailed('GitHub listed a submitted review without its time.');
    }

    // Empty for a review that says everything on the lines, because GitHub then sends an empty or null body.
    /**
     * @param array<mixed> $review
     *
     * @throws ForgeReadFailed
     */
    private function noteOf(array $review): string
    {
        $body = $review['body'] ?? '';

        return is_string($body) ? trim($body) : throw new ForgeReadFailed('GitHub listed a review whose text is not text.');
    }
}
