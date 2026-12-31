<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Domain;

final readonly class IntakePlan
{
    // The waits of each ready task as the rules resolved them, a trusted pull request standing for the tasks it closes, because the pick checks later failures against those and not against the raw numbers.
    /**
     * @param list<QueuedIssue>     $ready
     * @param list<HeldIssue>       $held
     * @param array<int, int>       $pullRequests
     * @param array<int, list<int>> $dependsOn
     * @param list<int>             $openPullRequests
     * @param array<int, list<int>> $closingPullRequests
     * @param list<int>             $open
     * @param list<int>             $failed
     */
    public function __construct(
        public array $ready,
        public array $held,
        public array $pullRequests,
        public array $dependsOn,
        public array $openPullRequests,
        public array $closingPullRequests,
        public array $open,
        private array $failed = [],
    ) {
    }

    // A number the complete listing does not show open counts as closed, because only a complete listing makes a plan.
    public function isOpen(int $number): bool
    {
        return in_array($number, $this->open, true);
    }

    // Also while it is open, because a task that failed for good stays open for a person and Intakt never builds it again.
    public function hasEnded(int $number): bool
    {
        return !$this->isOpen($number) || in_array($number, $this->failed, true);
    }

    // Ready or held, because both passed the eligibility rule and only the order or a wait sets them apart.
    public function listed(int $number): ?QueuedIssue
    {
        return array_find($this->openTasks(), static fn (QueuedIssue $issue): bool => $number === $issue->number());
    }

    /**
     * @return list<QueuedIssue>
     */
    public function openTasks(): array
    {
        return [...$this->ready, ...array_map(static fn (HeldIssue $held): QueuedIssue => $held->issue, $this->held)];
    }

    // An open pull request stands for every task it is a pull request of (`$pullRequests['of']` maps each task to its open pull requests, by keyword or by branch), because waiting on it is waiting on them; those come from the pull requests read now with their authors' trust and branches, as the queue reads them, and not from the plan, whose closing links keep the trust of their listing. A pull request the later read found counts as one even when the listing did not show it open, because it may have opened or reopened after the listing. A task never waits on itself, so a wait on a pull request of the waiting task itself, one that closes it by keyword in the history just read (`$pullRequests['closedBy']`), is no wait at all, also when it closes other tasks too, as the queue ignores it; one that only sits on the waiting task's branch still stands for the other tasks it is a pull request of.
    /**
     * @param array{of: array<int, list<int>>, closedBy: array<int, list<int>>} $pullRequests
     *
     * @return list<int>
     */
    public function tasksAWaitStandsFor(int $waiting, int $number, array $pullRequests): array
    {
        $standsFor = array_keys(array_filter($pullRequests['of'], static fn (array $ofTask): bool => in_array($number, $ofTask, true)));

        if ([] === $standsFor && !in_array($number, $this->openPullRequests, true)) {
            return $number === $waiting ? [] : [$number];
        }

        if (in_array($waiting, $pullRequests['closedBy'][$number] ?? [], true)) {
            return [];
        }

        return array_values(array_diff($standsFor, [$waiting]));
    }
}
