<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\NewestOwnerDecision;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use Intakt\Plugin\GitHubForge\Domain\IssueComment;
use Intakt\Plugin\GitHubForge\Domain\OwnerSendBack;
use Intakt\Plugin\GitHubForge\Domain\PushApproval;
use Intakt\Plugin\GitHubForge\Domain\TaskIssue;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// The owner's reviews and the pull request's own comments together, the comments under the rule a push approval follows, so the owner approves a head with the same `approve <full commit id>` line wherever Intakt asks.
final readonly class GitHubOwnerApprovals implements OwnerApprovals
{
    public function __construct(
        private GitHubIssueComments $comments,
        private GitHubOwnerReviews $reviews,
        private GitHubHeadPushes $pushes,
        private GitHubCommentEdits $edits,
        private WatchedRepositories $repositories,
        private PushApproval $approval,
        private OwnerSendBack $sendBack,
        private GitHubMoments $moments,
        #[Autowire(env: 'GITHUB_OWNER_LOGIN')]
        private string $owner,
    ) {
    }

    public function newestDecisionOn(string $project, ChangeId $change, CommitId $head): NewestOwnerDecision
    {
        // Before any read, because an install that names no owner has nobody whose word could count.
        if ('' === $this->owner) {
            return new NewestOwnerDecision(null);
        }

        $words = $this->wordsOn($project, $change, [$head]);
        // Read only when an approve comment exists, so a pull request without one costs no further read.
        $pushed = [] === $this->approvedAt($words['comments'], $head) ? null : $this->pushes->newestTo($change, $head);

        return $this->newestIn($words, $head, $pushed);
    }

    public function newestDecisionsOnEarlier(string $project, ChangeId $change, array $heads): array
    {
        if ('' === $this->owner) {
            return array_fill_keys(array_column($heads, 'hash'), new NewestOwnerDecision(null));
        }

        $words = $this->wordsOn($project, $change, $heads);
        $isApprovedByComment = array_any($heads, fn (CommitId $head): bool => [] !== $this->approvedAt($words['comments'], $head));
        $pushed = $isApprovedByComment ? $this->pushes->newestToEarlier($change, $heads) : [];
        $newest = [];

        foreach ($heads as $head) {
            $newest[$head->hash] = $this->newestIn($words, $head, $pushed[$head->hash] ?? null);
        }

        return $newest;
    }

    /**
     * @param non-empty-list<CommitId> $heads
     *
     * @return array{comments: list<IssueComment>, reviews: array<string, array{decisions: list<OwnerHeadDecision>, dismissed: list<DateTimeImmutable>, unplaced: list<DateTimeImmutable>}>}
     *
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    private function wordsOn(string $project, ChangeId $change, array $heads): array
    {
        $address = PullRequestAddress::of($change);
        if (!$address->isIn($this->repositories->addressOf($project))) {
            throw ChangeNotFound::named($change);
        }

        return ['comments' => $this->comments->of(new TaskIssue($project, $address->number)), 'reviews' => $this->reviews->onEach($change, $heads, $this->owner)];
    }

    /**
     * @param list<IssueComment> $comments
     *
     * @return list<DateTimeImmutable>
     */
    private function approvedAt(array $comments, CommitId $head): array
    {
        $given = array_filter($comments, fn (IssueComment $comment): bool => $this->approval->isGivenIn([$comment], $this->owner, $head->hash));

        return array_values(array_map(fn (IssueComment $comment): DateTimeImmutable => $this->moments->parse($comment->postedAt), $given));
    }

    /**
     * @param array{comments: list<IssueComment>, reviews: array<string, array{decisions: list<OwnerHeadDecision>, dismissed: list<DateTimeImmutable>, unplaced: list<DateTimeImmutable>}>} $words
     *
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    private function newestIn(array $words, CommitId $head, ?DateTimeImmutable $pushed): NewestOwnerDecision
    {
        $approvedAt = $this->approvedAt($words['comments'], $head);
        $reviews = $words['reviews'][$head->hash];
        // Every approval up to the newest dismissed review, because GitHub no longer says what that review decided, and an account other than the owner's can dismiss it, so it may have been the send-back that replaced the approval; the owner approves again.
        $voidedUntil = [] === $reviews['dismissed'] ? null : max($reviews['dismissed']);
        $decisions = [...$this->approvalsAfter($pushed, $approvedAt), ...$this->sendBacksIn($words['comments'], $head), ...$reviews['decisions']];
        $counting = array_filter($decisions, static fn (OwnerHeadDecision $decision): bool => !$decision->isVoidedBy($voidedUntil));
        $reviewed = array_filter($reviews['decisions'], static fn (OwnerHeadDecision $decision): bool => OwnerDecisionKind::Approval === $decision->kind);

        return new NewestOwnerDecision($this->newestOf($counting), $voidedUntil, [...$approvedAt, ...$reviews['unplaced'], ...array_values(array_column($reviewed, 'decidedAt'))]);
    }

    // Only one written after the push, because an approval written before it approved nothing the owner could read there.
    /**
     * @param list<DateTimeImmutable> $approvedAt
     *
     * @return list<OwnerHeadDecision>
     */
    private function approvalsAfter(?DateTimeImmutable $pushed, array $approvedAt): array
    {
        $counting = array_filter($approvedAt, static fn (DateTimeImmutable $approved): bool => $pushed instanceof DateTimeImmutable && $approved > $pushed);

        return array_values(array_map(static fn (DateTimeImmutable $approved): OwnerHeadDecision => new OwnerHeadDecision(OwnerDecisionKind::Approval, $approved), $counting));
    }

    // Whenever it was written, unlike an approval, because sending a head back early can only stop it. The edits are read only when such a comment exists, so a pull request without one costs no further read.
    /**
     * @param list<IssueComment> $comments
     *
     * @return list<OwnerHeadDecision>
     *
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    private function sendBacksIn(array $comments, CommitId $head): array
    {
        $notes = array_filter(array_map(fn (IssueComment $comment): ?string => $this->sendBack->noteIn($comment, $this->owner, $head->hash), $comments), is_string(...));
        $sentBack = [];

        foreach ($this->edits->neverEditedOf(array_intersect_key($comments, $notes)) as $place => $comment) {
            $sentBack[] = new OwnerHeadDecision(OwnerDecisionKind::Changes, $this->moments->parse($comment->postedAt), $notes[$place]);
        }

        return $sentBack;
    }

    /**
     * @param array<int, OwnerHeadDecision> $decisions
     */
    private function newestOf(array $decisions): ?OwnerHeadDecision
    {
        return array_reduce($decisions, static fn (?OwnerHeadDecision $newest, OwnerHeadDecision $decision): OwnerHeadDecision => !$newest instanceof OwnerHeadDecision || $decision->overrides($newest) ? $decision : $newest);
    }
}
