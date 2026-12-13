<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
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

    public function approvesHead(string $project, ChangeId $change, CommitId $head): bool
    {
        $address = PullRequestAddress::of($change);
        if (!$address->isIn($this->repositories->addressOf($project))) {
            throw ChangeNotFound::named($change);
        }

        return $this->approval->isGivenIn($this->comments->of(new TaskIssue($project, $address->number)), $this->owner, $head->hash);
    }
}
