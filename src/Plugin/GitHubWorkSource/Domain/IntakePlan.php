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

    // The tasks a wait of the waiting task stands for: an open pull request stands for the tasks it closes (only trusted ones are in closingPullRequests), and one that closes no task, or only the waiting one, stands for no task at all.
    /**
     * @return list<int>
     */
    public function tasksAWaitStandsFor(int $waiting, int $number): array
    {
        if (!in_array($number, $this->openPullRequests, true)) {
            return $number === $waiting ? [] : [$number];
        }

        $closed = array_keys(array_filter($this->closingPullRequests, static fn (array $pullRequests): bool => in_array($number, $pullRequests, true)));

        return array_values(array_diff($closed, [$waiting]));
    }
}
