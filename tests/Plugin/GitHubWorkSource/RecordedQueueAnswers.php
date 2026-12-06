<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\BaseConflicts;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubForge\Contract\IssueHistories;
use Intakt\Plugin\GitHubForge\Contract\IssueHistory;
use Intakt\Plugin\GitHubForge\Contract\IssueReads;
use Intakt\Plugin\GitHubForge\Contract\LabelApplication;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;
use Intakt\Plugin\GitHubForge\Contract\PullRequestBranches;
use Intakt\Plugin\GitHubForge\Contract\SteeringAccounts;

// Answers the reads intakt:queue:show makes after the listing from the recording the test environment's IssueReads serves, so the command runs on an install without GitHub: every account has write access except one whose login starts with `outsider`, every item was last edited and labeled by its author, a pull request is on the branch its recorded `head.ref` names, or on no task branch when it has none, and at its recorded `head.sha`, and it conflicts with its base only when it is recorded with `"mergeable": false`, so the labels, the waits, the closing keywords, those branches and the conflicts steer the queue.
final readonly class RecordedQueueAnswers implements IssueHistories, SteeringAccounts, PullRequestBranches, BaseConflicts
{
    private const string NO_TASK_BRANCH = 'recorded/no-task';
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string OUTSIDER = 'outsider';

    public function __construct(
        private IssueReads $issues,
    ) {
    }

    public function of(string $project, int $number, DateTimeImmutable $listedAt): IssueHistory
    {
        $item = $this->listed($project)[$number] ?? throw new ForgeReadFailed(sprintf('The recording holds no #%d.', $number));

        return new IssueHistory($item->author, array_map(static fn (string $label): LabelApplication => new LabelApplication($label, $item->author), [...$item->labels]), $item->body, $item->labels);
    }

    public function steers(string $project, string $account): bool
    {
        return !str_starts_with($account, self::OUTSIDER);
    }

    public function openOf(string $project): array
    {
        $pulls = array_filter($this->listed($project), static fn (ListedIssue $item): bool => $item->isPullRequest);
        ksort($pulls);

        $recorded = $this->pullsOfTheRecording();

        return array_values(array_map(static fn (ListedIssue $pull): BranchPullRequest => new BranchPullRequest(
            $pull->number,
            $recorded[$pull->number]['head']['ref'] ?? self::NO_TASK_BRANCH,
            $pull->author,
            $pull->updatedAt,
            $pull->body,
            'https://github.com/acme/widget/pull/'.$pull->number,
            new CommitId($recorded[$pull->number]['head']['sha'] ?? self::HEAD),
        ), $pulls));
    }

    public function conflictsWithBase(string $project, BranchPullRequest $pull): bool
    {
        return false === ($this->pullsOfTheRecording()[$pull->number]['mergeable'] ?? true);
    }

    /**
     * @return array<int, array{number: int, head?: array{ref?: string, sha?: string}, mergeable?: bool}>
     */
    private function pullsOfTheRecording(): array
    {
        $file = $_SERVER['BUILD_RECORDING'] ?? $_ENV['BUILD_RECORDING'] ?? null;
        if (!is_string($file) || !is_file($file)) {
            return [];
        }

        $pulls = [];
        /** @var list<array{number: int, head?: array{ref?: string, sha?: string}, mergeable?: bool}> $items */
        $items = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        foreach ($items as $item) {
            $pulls[$item['number']] = $item;
        }

        return $pulls;
    }

    /**
     * @return array<int, ListedIssue>
     */
    private function listed(string $project): array
    {
        $listed = [];
        foreach ($this->issues->listOpen($project, null)->issues() as $item) {
            $listed[$item->number] = $item;
        }

        return $listed;
    }
}
