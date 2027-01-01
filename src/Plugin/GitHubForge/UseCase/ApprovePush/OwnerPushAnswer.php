<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\UseCase\ApprovePush;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\GitHubForge\Domain\IssueComment;
use Intakt\Plugin\GitHubForge\Domain\OwnerSendBack;
use Intakt\Plugin\GitHubForge\Domain\PushApproval;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCommentEdits;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Lazy;

// The owner's newest word on the issue about exactly one commit, by the rules of an answer on a pull request (GitHubOwnerApprovals), because the same words must decide wherever the owner writes them.
final readonly class OwnerPushAnswer
{
    public function __construct(
        private PushApproval $approval,
        private OwnerSendBack $sendBack,
        // Built when first used, so a head that needs no approval is decided on an install without GitHub settings.
        #[Lazy]
        private GitHubCommentEdits $edits,
        #[Autowire(env: 'GITHUB_OWNER_LOGIN')]
        private string $owner,
    ) {
    }

    // Only an approve after the request at that place counts, because the owner approves the diff the issue shows, not a head they never saw. A send-back counts wherever it stands, because it can only hold the push. The edits of both are read, because an account with write access can turn any comment of the owner into either within the second of its posting.
    /**
     * @param list<IssueComment> $comments
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function in(array $comments, ?int $asked, string $commit): ?OwnerDecisionKind
    {
        $answers = $this->edits->neverEditedOf(array_filter($comments, fn (IssueComment $comment): bool => $this->approves($comment, $commit) || $this->sendsBack($comment, $commit)));
        $approved = array_key_last(array_filter($answers, fn (IssueComment $comment): bool => $this->approves($comment, $commit))) ?? -1;
        $sentBack = array_key_last(array_filter($answers, fn (IssueComment $comment): bool => $this->sendsBack($comment, $commit))) ?? -1;

        return match (true) {
            $sentBack > $approved => OwnerDecisionKind::Changes,
            null !== $asked && $approved > $asked => OwnerDecisionKind::Approval,
            default => null,
        };
    }

    // The commit of the owner's newest answer to any of the commits asked about, each by the rules of in().
    /**
     * @param list<IssueComment> $comments
     * @param array<string, int> $asked    the place of each commit's request
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function newestAnswered(array $comments, array $asked): ?string
    {
        $answered = [];
        foreach ($comments as $place => $comment) {
            $commit = array_find_key($asked, fn (int $request, string $commit): bool => $this->sendsBack($comment, $commit) || ($place > $request && $this->approves($comment, $commit)));
            if (null !== $commit) {
                $answered[$place] = $commit;
            }
        }

        $newest = array_key_last($this->edits->neverEditedOf(array_intersect_key($comments, $answered)));

        return null === $newest ? null : $answered[$newest];
    }

    private function approves(IssueComment $comment, string $commit): bool
    {
        return $this->approval->isGivenIn([$comment], $this->owner, $commit);
    }

    private function sendsBack(IssueComment $comment, string $commit): bool
    {
        return null !== $this->sendBack->noteIn($comment, $this->owner, $commit);
    }
}
