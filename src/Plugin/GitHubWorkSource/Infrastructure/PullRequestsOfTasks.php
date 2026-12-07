<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Infrastructure;

use Closure;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubForge\Contract\IssueHistories;
use Intakt\Plugin\GitHubForge\Contract\IssueHistory;
use Intakt\Plugin\GitHubForge\Contract\PullRequestBranches;
use Intakt\Plugin\GitHubForge\Contract\SteeringAccounts;
use Intakt\Plugin\GitHubForge\Contract\TrustNotChecked;
use Intakt\Plugin\GitHubWorkSource\Domain\IntakePlan;
use Intakt\Plugin\GitHubWorkSource\Domain\IssueReferences;
use Intakt\Plugin\GitHubWorkSource\Domain\QueuedIssue;
use Intakt\Plugin\GitHubWorkSource\Domain\TaskBranchName;
use Intakt\Plugin\GitHubWorkSource\Domain\Vouching;

// The branches are read on every call and never kept, because a pull request opened on a task's branch since the last tick makes the task a rework of it, never a fresh build beside it.
final readonly class PullRequestsOfTasks
{
    public function __construct(
        private PullRequestBranches $branches,
        private IssueHistories $histories,
        private SteeringAccounts $accounts,
        private IssueReferences $references,
    ) {
    }

    // The lowest open pull request of each task that has one, found by closing keyword (every one the plan holds) or by branch, and only one whose author and last editor have write access now, because anyone can open a pull request on a branch named after a task, and a plan kept from an unchanged listing does not see access withdrawn since.
    /**
     * @param list<QueuedIssue> $tasks
     *
     * @return array<int, BranchPullRequest>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws TrustNotChecked
     */
    public function reworksOf(string $project, IntakePlan $plan, array $tasks): array
    {
        $open = $this->allOpenOf($project, $plan);
        $historyOf = $this->trustedHistoryReadOncePerPullRequest(new HistoriesRead($project));
        $reworks = [];
        foreach ($tasks as $task) {
            $found = array_find($this->candidatesOf($task->number(), $plan, $open), $this->countsFor($task->number(), $plan, $historyOf));
            if ($found instanceof BranchPullRequest) {
                $reworks[$task->number()] = $found;
            }
        }

        return $reworks;
    }

    // Every open pull request of each task by the same rule as its rework, lowest number first, because a wait on any of them waits on the task, as the queue holds it; with the tasks each of those closes by keyword in the history just read, because only those make a wait on it the waiting task's own, as the queue rules it.
    /**
     * @param list<QueuedIssue> $tasks
     *
     * @return array{of: array<int, list<int>>, closedBy: array<int, list<int>>}
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws TrustNotChecked
     */
    public function allOf(string $project, IntakePlan $plan, array $tasks): array
    {
        return $this->reworksAndAllOf($project, $plan, $tasks)['all'];
    }

    // Both from one read, because the queue ranks by the waits on every pull request a task has now and shows the lowest as its rework, and a second read would ask the forge twice per pull request.
    /**
     * @param list<QueuedIssue> $tasks
     *
     * @return array{reworks: array<int, BranchPullRequest>, all: array{of: array<int, list<int>>, closedBy: array<int, list<int>>}}
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws TrustNotChecked
     */
    public function reworksAndAllOf(string $project, IntakePlan $plan, array $tasks): array
    {
        return $this->reworksAndAllOfIn(new HistoriesRead($project), $plan, $tasks);
    }

    // The same read, remembering the histories it sees in the pick's own record, because the urgent tasks' read after it fails judges a history it cannot read again by the last one seen.
    /**
     * @param list<QueuedIssue> $tasks
     *
     * @return array{reworks: array<int, BranchPullRequest>, all: array{of: array<int, list<int>>, closedBy: array<int, list<int>>}}
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws TrustNotChecked
     */
    public function reworksAndAllOfIn(HistoriesRead $seen, IntakePlan $plan, array $tasks): array
    {
        $open = $this->allOpenOf($seen->project, $plan);
        $historyOf = $this->trustedHistoryReadOncePerPullRequest($seen);
        $reworks = [];
        $pullRequests = [];
        $closedBy = [];
        foreach ($tasks as $task) {
            $found = array_values(array_filter($this->candidatesOf($task->number(), $plan, $open), $this->countsFor($task->number(), $plan, $historyOf)));
            if ([] !== $found) {
                $reworks[$task->number()] = $found[0];
            }

            foreach ($found as $pull) {
                $pullRequests[$task->number()][] = $pull->number;
                $closedBy[$pull->number] ??= $this->references->closedBy($historyOf($pull)->body ?? '');
            }
        }

        return ['reworks' => $reworks, 'all' => ['of' => $pullRequests, 'closedBy' => $closedBy]];
    }

    // For the urgent tasks alone, after the read for every open task failed, which may have seen a pull request whose body now closes an urgent task while the branch listing still shows the old body. So every open pull request by an account with write access then has its history read on a branch listing of its own, and one that closes an urgent task in that history, or is on its branch, but was not found for it fails this read; the urgent tasks' candidates are read twice, which only this rare read pays. The pick's record of the histories the failed read saw is passed in, because a history that cannot be read again is then judged by the last one seen; with none seen it is let pass, because then the urgent tasks' read decided by the body the branch listing showed, as every read does. A rate limit is not let pass, because every read after it fails too.
    /**
     * @param list<QueuedIssue> $urgent
     *
     * @return array{reworks: array<int, BranchPullRequest>, all: array{of: array<int, list<int>>, closedBy: array<int, list<int>>}}
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws TrustNotChecked
     */
    public function urgentReworksAndAllOf(HistoriesRead $seen, IntakePlan $plan, array $urgent): array
    {
        $read = $this->reworksAndAllOfIn($seen, $plan, $urgent);
        $historyOf = $this->trustedHistoryReadOncePerPullRequest($seen);
        $readOrLastSeen = static function (BranchPullRequest $pull) use ($historyOf, $seen): ?IssueHistory {
            try {
                return $historyOf($pull);
            } catch (ForgeReadFailed|TrustNotChecked) {
                return $seen->lastOf($pull->number);
            }
        };
        $numbers = array_map(static fn (QueuedIssue $issue): int => $issue->number(), $urgent);
        foreach ($this->allOpenOf($seen->project, $plan) as $pull) {
            $this->closesNoneOf($pull, $readOrLastSeen, array_values(array_filter($numbers, static fn (int $task): bool => !in_array($pull->number, $read['all']['of'][$task] ?? [], true))));
        }

        return $read;
    }

    /**
     * @return list<BranchPullRequest>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function openOf(string $project, IntakePlan $plan): array
    {
        return $this->allOpenOf($project, $plan);
    }

    // Checked against the tick's complete listing, because pages that shift while they are read can skip a pull request, and a skipped one would let its task be built afresh.
    /**
     * @return list<BranchPullRequest>
     */
    private function allOpenOf(string $project, IntakePlan $plan): array
    {
        $open = $this->branches->openOf($project);
        $missing = array_diff($plan->openPullRequests, array_map(static fn (BranchPullRequest $pull): int => $pull->number, $open));
        if ([] !== $missing) {
            throw new ForgeReadFailed(sprintf('GitHub did not list the branch of open pull request #%d, which the listing of this tick shows open, so the pull requests by branch may be incomplete.', min($missing)));
        }

        return $open;
    }

    // Remembered for one call only, because a pull request is a candidate of every task it may close, the author of a pull request is often its last editor, and each read or ask is a forge call. The body is not checked against the listed one here, so the check after the urgent tasks' read sees a body that changed since the listing.
    /**
     * @return Closure(BranchPullRequest): ?IssueHistory
     */
    private function trustedHistoryReadOncePerPullRequest(HistoriesRead $seen): Closure
    {
        $answers = [];
        $steers = function (string $account) use ($seen, &$answers): bool {
            return $answers[$account] ??= $this->accounts->steers($seen->project, $account);
        };
        $histories = [];

        return function (BranchPullRequest $pull) use ($steers, $seen, &$histories): ?IssueHistory {
            if (!array_key_exists($pull->number, $histories)) {
                $histories[$pull->number] = $this->trustedHistoryOf($seen->project, $pull, $steers);
                if ($histories[$pull->number] instanceof IssueHistory) {
                    $seen->remember($pull->number, $histories[$pull->number]);
                }
            }

            return $histories[$pull->number];
        };
    }

    // The author is asked first, because the history of one whose author has no write access need not be read; its history is the one the branch listing showed, so an edit since fails the read instead of passing unchecked.
    /**
     * @param Closure(string): bool $steers
     */
    private function trustedHistoryOf(string $project, BranchPullRequest $pull, Closure $steers): ?IssueHistory
    {
        if (!$steers($pull->author)) {
            return null;
        }

        $history = $this->histories->of($project, $pull->number, $pull->updatedAt);

        return Vouching::of($pull->author, $history, $steers)->trusted ? $history : null;
    }

    // Every pull request the plan holds as closing the task, every one on its branch and every one whose body in the branch listing closes it, lowest number first, so the first that counts is the task's pull request, and a higher one stands in when a lower one lost its trust. The body decides and not the update time, because the branch listing is read after the tick's listing and an edit in the second of that listing keeps the update time. The closing ones are always among the open ones, because the listing's open pull requests were checked against them.
    /**
     * @param list<BranchPullRequest> $open
     *
     * @return list<BranchPullRequest>
     */
    private function candidatesOf(int $task, IntakePlan $plan, array $open): array
    {
        $closing = $plan->closingPullRequests[$task] ?? [];
        $candidates = array_values(array_filter($open, fn (BranchPullRequest $pull): bool => in_array($pull->number, $closing, true) || TaskBranchName::names($pull->branch, $task) || in_array($task, $this->references->closedBy($pull->body), true)));
        usort($candidates, static fn (BranchPullRequest $a, BranchPullRequest $b): int => $a->number <=> $b->number);

        return $candidates;
    }

    /**
     * @param Closure(BranchPullRequest): ?IssueHistory $historyOf
     *
     * @return Closure(BranchPullRequest): bool
     */
    private function countsFor(int $task, IntakePlan $plan, Closure $historyOf): Closure
    {
        return function (BranchPullRequest $pull) use ($historyOf, $plan, $task): bool {
            $history = $historyOf($pull);

            return $history instanceof IssueHistory && ($this->closesNow($task, $pull, $this->sameBodyAsListed($pull, $history)) || $this->notTheTasks($task, $pull, $plan));
        };
    }

    // The update times compare whole seconds, so an edit in the second of the branch listing passes the history read; its body may close a task the listed body did not make a candidate, so that edit fails the read like any other since the listing.
    private function sameBodyAsListed(BranchPullRequest $pull, IssueHistory $history): IssueHistory
    {
        if ($history->body !== $pull->body) {
            throw new ForgeReadFailed(sprintf('GitHub changed the body of pull request #%d after the branch listing, so the tasks it closes are not known until the next listing.', $pull->number));
        }

        return $history;
    }

    // A trusted pull request that is not on the task's branch must close the task in the history just read, not only in the plan, because a trusted edit between the tick's listing and the branch read can point it at another task.
    private function closesNow(int $task, BranchPullRequest $pull, IssueHistory $history): bool
    {
        return TaskBranchName::names($pull->branch, $task) || in_array($task, $this->references->closedBy($history->body), true);
    }

    // One the plan gives to the task and that no longer closes it fails the read, because the next listing settles which task it closes now; one the plan does not give to the task is simply another task's.
    private function notTheTasks(int $task, BranchPullRequest $pull, IntakePlan $plan): bool
    {
        if (in_array($pull->number, $plan->closingPullRequests[$task] ?? [], true)) {
            throw new ForgeReadFailed(sprintf('GitHub holds pull request #%d without the closing reference to #%d it was listed with, so the pull request of that task is not known until the next listing.', $pull->number, $task));
        }

        return false;
    }

    // The body is not compared with the listed one, because only the tasks it closes now matter.
    /**
     * @param Closure(BranchPullRequest): ?IssueHistory $historyOf
     * @param list<int>                                 $notFoundFor
     */
    private function closesNoneOf(BranchPullRequest $pull, Closure $historyOf, array $notFoundFor): void
    {
        $history = $historyOf($pull);

        $closed = array_find($notFoundFor, fn (int $task): bool => $history instanceof IssueHistory && $this->closesNow($task, $pull, $history));
        if (null !== $closed) {
            throw new ForgeReadFailed(sprintf('GitHub holds pull request #%d closing urgent task #%d, which the read of the urgent tasks did not find, so that task is not known until the next listing.', $pull->number, $closed));
        }
    }
}
