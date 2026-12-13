<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\AwaitedOwnerApproval;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use Intakt\Plugin\GitHubForge\Domain\IssueComment;
use Intakt\Plugin\GitHubForge\Domain\PushApproval;
use Intakt\Plugin\GitHubForge\Domain\TaskIssue;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// The pull request's own comments under the rule a push approval follows, so the owner approves a head with the same `approve <full commit id>` line wherever Intakt asks.
final readonly class GitHubOwnerApprovals implements OwnerApprovals
{
    public function __construct(
        private GitHubIssueComments $comments,
        private WatchedRepositories $repositories,
        private PushApproval $approval,
        #[Autowire(env: 'GITHUB_OWNER_LOGIN')]
        private string $owner,
    ) {
    }

    public function approvesHead(string $project, ChangeId $change, AwaitedOwnerApproval $awaited): bool
    {
        $address = PullRequestAddress::of($change);
        if (!$address->isIn($this->repositories->addressOf($project))) {
            throw ChangeNotFound::named($change);
        }

        $comments = $this->comments->of(new TaskIssue($project, $address->number));
        $marker = sprintf(GitHubForge::VERDICT_MARKER, $awaited->round->value);
        // Only the App's own comment marks the verdict, because anyone can paste the marker into a comment of their own; without it the owner was shown nothing to approve yet. The marker only at the end, where the post puts it, as the publisher matches it, so an App comment that quotes the marker never opens the window early.
        $verdict = array_find_key($comments, static fn (IssueComment $comment): bool => $comment->byThisApp && str_ends_with(rtrim($comment->body), $marker));

        return null !== $verdict && $this->approval->isGivenIn(array_slice($comments, $verdict + 1), $this->owner, $awaited->head->hash);
    }
}
