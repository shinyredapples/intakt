<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\FinishLanding;

use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Merge\Domain\LandingAttempt;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\LandingReads;
use Intakt\Plugin\GitHubForge\Contract\CloseOutcome;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskCloses;

// The task Intakt's own build record names and no other, because the issues a pull request's text claims to close are untrusted.
final readonly class LandedTask
{
    public function __construct(
        private IssueOfChange $issues,
        private LandingReads $forge,
        private TaskCloses $closes,
    ) {
    }

    // The comment carries the landed commit, so a job killed right after it leaves a task a person reopened open, and a task that lands a second change is closed again.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     * @throws LandingUnfinished
     */
    public function close(LandingAttempt $landed): void
    {
        $number = $this->issues->issueOf($landed->project, new ChangeId($landed->change));
        if (null === $number || !$this->forge->taskOf($landed->project, $number)->open) {
            return;
        }

        $comment = new KeyedComment(sprintf('%s landed on `%s` as %s, so this task is closed.', $landed->change, $landed->mainBranch, $landed->head), 'landed-'.$landed->head);
        if (CloseOutcome::Busy === $this->closes->closeAsCompleted($landed->project, $number, $comment)) {
            throw LandingUnfinished::whileAnotherRuns($landed->project);
        }
    }
}
