<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\Blocker;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\FixClaim;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\IssueHistories;
use Intakt\Plugin\GitHubForge\Contract\IssueHistory;
use Intakt\Plugin\GitHubForge\Contract\IssueReads;
use Intakt\Plugin\GitHubForge\Contract\LabelApplication;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;
use Intakt\Plugin\GitHubForge\Contract\SteeringAccounts;
use Intakt\Plugin\GitHubForge\Contract\TrustNotChecked;
use Override;

// The claim is a steering label and the mark is Intakt's own, so both are plain labels: docs/design/05-architecture/04-labels.md
final readonly class GitHubBlockerMarks implements BlockerMarks
{
    public const string CLAIM_PREFIX = 'fixes:';
    public const string MARK = 'blocker';

    public function __construct(
        private IssueReads $issues,
        private IssueHistories $histories,
        private SteeringAccounts $accounts,
        private GitHubLabelWrites $writes,
        private WatchedRepositories $repositories,
    ) {
    }

    #[Override]
    public function claimsOf(string $project, int $task): array
    {
        $issue = $this->issues->readOpen($project, $task);
        if (!$issue instanceof ListedIssue) {
            return [];
        }

        $claimed = array_values(array_filter(iterator_to_array($issue->labels, false), static fn (string $label): bool => str_starts_with($label, self::CLAIM_PREFIX) && self::CLAIM_PREFIX !== $label));
        // No history read without a claim, because almost no task claims a gate and each read is a forge call.
        if ([] === $claimed) {
            return [];
        }

        $history = $this->histories->of($project, $task, $issue->updatedAt);
        $marked = $history->currentLabels->contains(self::MARK);

        return array_values(array_map(
            static fn (string $label): FixClaim => new FixClaim($task, substr($label, strlen(self::CLAIM_PREFIX)), $marked),
            array_filter($claimed, fn (string $label): bool => $this->appliedByAWriter($project, $history, $label)),
        ));
    }

    #[Override]
    public function mark(string $project, Blocker $blocker): void
    {
        try {
            $repository = $this->repositories->addressOf($project);
            $pull = PullRequestAddress::of($blocker->change);
        } catch (ForgeReadFailed|ChangeNotFound $unknown) {
            throw new ForgeWriteFailed($unknown->getMessage(), $unknown->getCode(), previous: $unknown);
        }

        // Refused, because the claim and its trust were read for the configured repository only.
        if (!$pull->isIn($repository)) {
            throw new ForgeWriteFailed(sprintf('Pull request %s is not in the repository of project %s, so it was not marked.', $blocker->change->value, $project));
        }

        $this->writes->add($pull->issuePath(), self::MARK);
        $this->writes->add($repository->path().'/issues/'.$blocker->claim->task, self::MARK);
    }

    // Only a label still on the issue and applied last by a writer, because a label read from the listing alone names no applier.
    private function appliedByAWriter(string $project, IssueHistory $history, string $label): bool
    {
        $application = array_find($history->labels, static fn (LabelApplication $applied): bool => $label === $applied->label);
        if (!$application instanceof LabelApplication || !$history->currentLabels->contains($label)) {
            return false;
        }

        try {
            return $this->accounts->steers($project, $application->appliedBy);
        } catch (TrustNotChecked $unchecked) {
            throw new ForgeReadFailed('The claim of a gate fix was not read: '.$unchecked->getMessage(), $unchecked->getCode(), previous: $unchecked);
        }
    }
}
