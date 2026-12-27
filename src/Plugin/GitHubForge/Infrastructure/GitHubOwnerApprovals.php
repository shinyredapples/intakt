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

        $address = PullRequestAddress::of($change);
        if (!$address->isIn($this->repositories->addressOf($project))) {
            throw ChangeNotFound::named($change);
        }

        $comments = $this->comments->of(new TaskIssue($project, $address->number));
        $reviews = $this->reviews->on($change, $head, $this->owner);
        // Every approval up to the newest dismissed review, because GitHub no longer says what that review decided, and an account other than the owner's can dismiss it, so it may have been the send-back that replaced the approval; the owner approves again.
        $voidedUntil = [] === $reviews['dismissed'] ? null : max($reviews['dismissed']);
        $decisions = [...$this->approvalsIn($comments, $change, $head), ...$this->sendBacksIn($comments, $head), ...$reviews['decisions']];
        $counting = array_filter($decisions, static fn (OwnerHeadDecision $decision): bool => !$decision->isVoidedBy($voidedUntil));

        return new NewestOwnerDecision($this->newestOf($counting), $voidedUntil);
    }

    // Only one written after the push, because an approval written before it approved nothing the owner could read there. The push is read only when such a comment exists, so a pull request without one costs no further read.
    /**
     * @param list<IssueComment> $comments
     *
     * @return list<OwnerHeadDecision>
     *
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    private function approvalsIn(array $comments, ChangeId $change, CommitId $head): array
    {
        $given = array_values(array_filter($comments, fn (IssueComment $comment): bool => $this->approval->isGivenIn([$comment], $this->owner, $head->hash)));
        $pushed = [] === $given ? null : $this->pushes->newestTo($change, $head);

        if (!$pushed instanceof DateTimeImmutable) {
            return [];
        }

        $approvals = array_map(fn (IssueComment $comment): OwnerHeadDecision => new OwnerHeadDecision(OwnerDecisionKind::Approval, $this->moments->parse($comment->postedAt)), $given);

        return array_values(array_filter($approvals, static fn (OwnerHeadDecision $approval): bool => $approval->decidedAt > $pushed));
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
