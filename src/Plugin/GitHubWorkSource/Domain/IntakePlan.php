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
     */
    public function __construct(
        public array $ready,
        public array $held,
        public array $pullRequests,
        public array $dependsOn,
        public array $openPullRequests,
        public array $closingPullRequests,
        public array $open,
    ) {
    }

    // A number the complete listing does not show open counts as closed, because only a complete listing makes a plan.
    public function isOpen(int $number): bool
    {
        return in_array($number, $this->open, true);
    }

    /**
     * @return list<QueuedIssue>
     */
    public function openTasks(): array
    {
        return [...$this->ready, ...array_map(static fn (HeldIssue $held): QueuedIssue => $held->issue, $this->held)];
    }

    // An open pull request stands for every task it is a pull request of (`$pullRequestsOf` maps each task to its open pull requests), because waiting on it is waiting on them; those come from the pull requests read now with their authors' trust and branches, as the queue reads them, and not from the plan, whose closing links keep the trust of their listing. A pull request that read finds counts as one even when the listing did not show it, because it opened after the listing. A task never waits on itself, so a wait on one of its own pull requests is no wait at all, also when that pull request closes other tasks too, as the queue ignores it.
    /**
     * @param array<int, list<int>> $pullRequestsOf
     *
     * @return list<int>
     */
    public function tasksAWaitStandsFor(int $waiting, int $number, array $pullRequestsOf): array
    {
        $standsFor = array_keys(array_filter($pullRequestsOf, static fn (array $pullRequests): bool => in_array($number, $pullRequests, true)));

        if ([] === $standsFor && !in_array($number, $this->openPullRequests, true)) {
            return $number === $waiting ? [] : [$number];
        }

        if (in_array($number, $pullRequestsOf[$waiting] ?? [], true)) {
            return [];
        }

        return $standsFor;
    }
}
