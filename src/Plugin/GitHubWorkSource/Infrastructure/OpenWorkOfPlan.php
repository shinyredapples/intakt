<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Infrastructure;

use Closure;
use Intakt\Core\Build\Contract\SplitUmbrellas;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Plugin\GitHubForge\Contract\IssueCommentReads;
use Intakt\Plugin\GitHubForge\Contract\IssueHistories;
use Intakt\Plugin\GitHubForge\Contract\MilestoneItem;
use Intakt\Plugin\GitHubForge\Contract\MilestoneReads;
use Intakt\Plugin\GitHubForge\Contract\OpenMilestone;
use Intakt\Plugin\GitHubForge\Contract\SteeringAccounts;
use Intakt\Plugin\GitHubForge\Contract\TrustNotChecked;
use Intakt\Plugin\GitHubForge\Contract\WrittenComment;
use Intakt\Plugin\GitHubWorkSource\Domain\IntakePlan;
use Intakt\Plugin\GitHubWorkSource\Domain\IssueReferences;
use Intakt\Plugin\GitHubWorkSource\Domain\ItemNotAsPlanned;
use Intakt\Plugin\GitHubWorkSource\Domain\Priority;
use Intakt\Plugin\GitHubWorkSource\Domain\QueuedIssue;
use Intakt\Plugin\WorkSource\Contract\Milestone;
use Intakt\Plugin\WorkSource\Contract\OpenTask;
use Intakt\Plugin\WorkSource\Contract\OpenWork;
use Intakt\Plugin\WorkSource\Contract\TaskChange;
use Intakt\Plugin\WorkSource\Contract\TaskNumber;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;

// Write access is asked now and not taken from the plan, because a stored row keeps the vouching of its listing and an unchanged listing reads no history again: a writer who lost access would still add waits.
final readonly class OpenWorkOfPlan
{
    public function __construct(
        private IssueHistories $histories,
        private SteeringAccounts $accounts,
        private IssueReferences $references,
        private IssueCommentReads $comments,
        private MilestoneReads $milestones,
        private SplitUmbrellas $umbrellas,
        private ConfiguredRepositories $repositories,
        private PullRequestsOfTasks $pullRequests,
    ) {
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws TrustNotChecked
     * @throws ItemNotAsPlanned
     */
    public function of(string $project, IntakePlan $plan): OpenWork
    {
        $waitsOf = $this->trustedWaitsOf($project);
        $repository = $this->repositories->nameOf($project);
        $pullRequests = $this->pullRequests->allOf($project, $plan, $plan->openTasks());
        $pullRequestsOf = $pullRequests['of'];
        $standsFor = static fn (int $waiting, int $number): array => $plan->tasksAWaitStandsFor($waiting, $number, $pullRequests);
        $tasks = array_map(fn (QueuedIssue $issue): OpenTask => new OpenTask(
            $issue->number(),
            $issue->title(),
            $this->priorityOf($issue->priority()),
            $this->tasksTheWaitsStandFor($issue, $waitsOf($issue), $standsFor),
            $this->changesOf($repository, array_slice($pullRequestsOf[$issue->number()] ?? [], 0, 1)),
        ), $plan->openTasks());
        $numbers = array_map(static fn (OpenTask $task): int => $task->number, $tasks);

        return new OpenWork($tasks, array_map(fn (OpenMilestone $milestone): Milestone => new Milestone(
            $milestone->number,
            $milestone->title,
            $milestone->due,
            $this->tasksAmong($milestone, $numbers),
            count($milestone->openItems),
        ), $this->milestones->openOf($project)));
    }

    // Only umbrellas' comments are read, because the design counts part lines there and every other read would cost a forge call per open task.
    /**
     * @return Closure(QueuedIssue): list<int>
     */
    private function trustedWaitsOf(string $project): Closure
    {
        $steers = $this->accessAskedOncePerAccount($project);
        $umbrellas = $this->umbrellas->of($project);

        return fn (QueuedIssue $issue): array => [
            ...$this->waitsInTheBody($project, $issue, $steers),
            ...($umbrellas->contains($issue->number()) ? $this->waitsInComments($project, $issue, $steers) : []),
        ];
    }

    // Remembered for one report only, because the author of a task is often the author of its comments, and each ask is a forge call.
    /**
     * @return Closure(string): bool
     */
    private function accessAskedOncePerAccount(string $project): Closure
    {
        $answers = [];

        return function (string $account) use ($project, &$answers): bool {
            return $answers[$account] ??= $this->accounts->steers($project, $account);
        };
    }

    // The body counts only while its author and last editor have write access, and only as listed, because an edit since the listing may name other tasks.
    /**
     * @param Closure(string): bool $steers
     *
     * @return list<int>
     */
    private function waitsInTheBody(string $project, QueuedIssue $issue, Closure $steers): array
    {
        if ([] === $issue->waitsFor() || !$steers($issue->author())) {
            return [];
        }

        $history = $this->histories->of($project, $issue->number(), $issue->updatedAt());
        if (!$issue->isListedAs($history, $this->references)) {
            throw ItemNotAsPlanned::listedOtherwise($issue->number());
        }

        return $steers($history->lastEditor) ? $issue->waitsFor() : [];
    }

    // An umbrella (a task with a recorded split plan) names its parts in comments; only a person's own comment while they have write access, or one by Intakt's own App, counts, because anyone can comment and another App can post under a writer's login.
    /**
     * @param Closure(string): bool $steers
     *
     * @return list<int>
     */
    private function waitsInComments(string $project, QueuedIssue $issue, Closure $steers): array
    {
        $trusted = array_filter($this->comments->writtenOn($project, $issue->number()), static fn (WrittenComment $comment): bool => $comment->byThisApp || ($comment->byPerson && $steers($comment->author)));

        return array_merge([], ...array_map(fn (WrittenComment $comment): array => $this->references->waitsFor($comment->body), array_values($trusted)));
    }

    // Case by case and not by value, so a priority one side gains fails the static analysis instead of the report.
    private function priorityOf(Priority $priority): TaskPriority
    {
        return match ($priority) {
            Priority::Urgent => TaskPriority::Urgent,
            Priority::High => TaskPriority::High,
            Priority::Normal => TaskPriority::Normal,
            Priority::Low => TaskPriority::Low,
        };
    }

    /**
     * @param list<int>                    $waits
     * @param Closure(int, int): list<int> $standsFor
     *
     * @return list<TaskNumber>
     */
    private function tasksTheWaitsStandFor(QueuedIssue $issue, array $waits, Closure $standsFor): array
    {
        $targets = array_merge([], ...array_map(static fn (int $number): array => $standsFor($issue->number(), $number), $waits));

        return $this->numbered(array_values(array_unique($targets)));
    }

    // Spelled as the review rounds store a GitHub change, so a reader finds the round of each; a project without a GitHub repository has none.
    /**
     * @param list<int> $pullRequests
     *
     * @return list<TaskChange>
     */
    private function changesOf(?string $repository, array $pullRequests): array
    {
        if (null === $repository) {
            return [];
        }

        return array_map(static fn (int $number): TaskChange => new TaskChange(sprintf('https://github.com/%s/pull/%d', $repository, $number)), $pullRequests);
    }

    /**
     * @param list<int> $tasks
     *
     * @return list<TaskNumber>
     */
    private function tasksAmong(OpenMilestone $milestone, array $tasks): array
    {
        $items = array_map(static fn (MilestoneItem $item): int => $item->number, $milestone->openItems);

        return $this->numbered(array_values(array_intersect($items, $tasks)));
    }

    /**
     * @param list<int> $numbers
     *
     * @return list<TaskNumber>
     */
    private function numbered(array $numbers): array
    {
        return array_map(static fn (int $number): TaskNumber => new TaskNumber($number), $numbers);
    }
}
