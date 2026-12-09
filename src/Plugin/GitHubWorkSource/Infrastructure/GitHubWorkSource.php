<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Infrastructure;

use Closure;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubForge\Contract\IssueHistories;
use Intakt\Plugin\GitHubForge\Contract\SteeringAccounts;
use Intakt\Plugin\GitHubForge\Contract\TrustNotChecked;
use Intakt\Plugin\GitHubWorkSource\Domain\ClosedUmbrellas;
use Intakt\Plugin\GitHubWorkSource\Domain\HeldIssue;
use Intakt\Plugin\GitHubWorkSource\Domain\IntakePlan;
use Intakt\Plugin\GitHubWorkSource\Domain\IssueReferences;
use Intakt\Plugin\GitHubWorkSource\Domain\ItemNotAsPlanned;
use Intakt\Plugin\GitHubWorkSource\Domain\OpenPullRequestWork;
use Intakt\Plugin\GitHubWorkSource\Domain\ProjectHeldByAnotherWriter;
use Intakt\Plugin\GitHubWorkSource\Domain\QueuedIssue;
use Intakt\Plugin\GitHubWorkSource\Domain\QueueOrder;
use Intakt\Plugin\GitHubWorkSource\Domain\Vouching;
use Intakt\Plugin\GitHubWorkSource\Domain\WaitingTasks;
use Intakt\Plugin\WorkSource\Contract\HeldTask;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\OpenWork;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkQueue;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Psr\Log\LoggerInterface;

final readonly class GitHubWorkSource implements WorkSource
{
    public function __construct(
        private CompleteListing $listing,
        private IssueHistories $histories,
        private SteeringAccounts $accounts,
        private IssueReferences $references,
        private IntakeStore $store,
        private PullRequestsOfTasks $pullRequests,
        private OpenWorkOfPlan $openWork,
        private LoggerInterface $logger,
        private UmbrellaClosing $umbrellas,
        private KindsOfReworks $kinds,
    ) {
    }

    // The worker's state is asked before anything else, because a worker that will not take work this tick must cost no forge call.
    public function nextWork(string $project, WorkerState $worker, PassedOverTasks $passedOver = new PassedOverTasks()): WorkPick
    {
        if (!$worker->takesWork()) {
            return WorkPick::nothing(NothingPicked::WorkerNotTakingWork);
        }

        $plan = $this->listing->planOf($project);
        if (!$plan instanceof IntakePlan) {
            return WorkPick::nothing(NothingPicked::ListingIncomplete);
        }

        // In the pick's tick, so an umbrella closes on its own once its last part is closed; each close is logged, and a refused one is tried on the next tick.
        $this->umbrellas->closeFinished($project, $plan);

        // Passed over before the kind reads, because a kind read about a task this tick will not pick could only end the tick for nothing; the pull requests of every open task are still read, because a wait through a passed-over or held task ranks the tasks it waits on.
        $ready = array_values(array_filter($plan->ready, static fn (QueuedIssue $issue): bool => !$passedOver->contains($issue->number())));
        if ([] === $ready) {
            return WorkPick::nothing(NothingPicked::NoTaskReady);
        }

        // A pull request that could not be read or ranked (a held task's, say) leaves the order of normal work unknown, so no normal task is offered; it must not hide urgent work, which goes before normal work in any order. Only the urgent ready tasks' pull requests are then read and ranked again, so one that belongs to no urgent task stays out of the read; their order counts only the waits those reads show.
        $urgent = $this->urgentOf($ready);
        $seen = new HistoriesRead($project);
        $order = $this->orderOrNone($seen, $plan, $ready) ?? ([] === $urgent ? null : $this->urgentOrderOrNone($seen, $plan, $urgent));
        if (null === $order) {
            return WorkPick::nothing(NothingPicked::ListingIncomplete);
        }

        return $this->firstStillPickable($project, $plan, $order);
    }

    public function queue(string $project): WorkQueue
    {
        $plan = $this->listing->planOf($project);
        if (!$plan instanceof IntakePlan) {
            return WorkQueue::incomplete();
        }

        $pullRequests = $this->pullRequestsOrNone($project, fn (): array => $this->pullRequests->reworksAndAllOf($project, $plan, $plan->openTasks()));
        if (null === $pullRequests) {
            return WorkQueue::incomplete();
        }

        // Only the ready tasks are ranked, because a held task is not ordered.
        $reworks = $pullRequests['reworks'];
        $kinds = $this->kindsOrNone($project, $this->ofTasks($reworks, $plan->ready));
        if (null === $kinds) {
            return WorkQueue::incomplete();
        }

        return WorkQueue::listed(
            array_map(fn (QueuedIssue $issue): Task => $this->taskOf($issue, $reworks), QueueOrder::of($plan->ready, $kinds, $this->waitingBehind($plan, $pullRequests['all']))),
            array_map(fn (HeldIssue $held): HeldTask => new HeldTask($this->taskOf($held->issue, $reworks), $held->reason), $plan->held),
        );
    }

    // Null when any read fails, like a short listing, because a report counted over part of the waits would hold the wrong number of tasks behind a hand-over.
    public function openWork(string $project): ?OpenWork
    {
        $plan = $this->listing->planOf($project);
        if (!$plan instanceof IntakePlan) {
            return null;
        }

        try {
            return $this->openWork->of($project, $plan);
        } catch (ForgeReadFailed|ForgeRateLimited|TrustNotChecked|ItemNotAsPlanned $failure) {
            $this->logger->warning('The open work of project {project} could not be read, so no report is made: {reason}', ['project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return null;
        }
    }

    // From the branch listing checked against the tick's complete listing, so a pull request the pages skipped makes the count unknown instead of lower.
    public function openPullRequestCount(string $project): ?int
    {
        $plan = $this->listing->planOf($project);
        if (!$plan instanceof IntakePlan) {
            return null;
        }

        try {
            $open = $this->pullRequests->openOf($project, $plan);
        } catch (ForgeReadFailed|ForgeRateLimited $failure) {
            $this->logger->warning('The open pull requests of project {project} could not be counted: {reason}', ['project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return null;
        }

        // Only a draft is left out, because a draft is how the owner parks a pull request; whoever opened one and whatever its branch, it is a head in flight.
        return count(array_filter($open, static fn (BranchPullRequest $pull): bool => !$pull->draft));
    }

    // The pick's own write-access check too, because a task whose author or last editor lost write access since it was listed is not picked either. A check that could not answer is a short listing.
    public function stillLists(string $project, int $number): ?bool
    {
        $plan = $this->listing->planOf($project);
        if (null === $plan) {
            return null;
        }

        $issue = $plan->listed($number);
        if (null === $issue) {
            return false;
        }

        try {
            return $this->isStillSteered($project, $issue);
        } catch (ItemNotAsPlanned|ForgeReadFailed|ForgeRateLimited|TrustNotChecked $failure) {
            $this->logger->warning('The write-access check of task #{number} of project {project} failed, so its queued build waits: {reason}', ['number' => $number, 'project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return null;
        }
    }

    public function failedForGood(string $project, int $number, string $reason): void
    {
        $this->store->failForGood($project, $number, $reason);
    }

    // The close step alone, for intakt:umbrellas:close; null when the listing came back short, because then no part can count as closed.
    public function closeFinishedUmbrellas(string $project): ?ClosedUmbrellas
    {
        $plan = $this->listing->planOf($project);

        return $plan instanceof IntakePlan ? $this->umbrellas->closeFinished($project, $plan) : null;
    }

    /**
     * @param list<QueuedIssue> $ready
     *
     * @return list<QueuedIssue>
     */
    private function urgentOf(array $ready): array
    {
        return array_values(array_filter($ready, static fn (QueuedIssue $issue): bool => TaskPriority::Urgent === $issue->priority()->asTaskPriority()));
    }

    /**
     * @param list<QueuedIssue> $ready
     *
     * @return list<QueuedIssue>|null
     */
    private function orderOrNone(HistoriesRead $seen, IntakePlan $plan, array $ready): ?array
    {
        $pullRequests = $this->pullRequestsOrNone($seen->project, fn (): array => $this->pullRequests->reworksAndAllOfIn($seen, $plan, $plan->openTasks()));
        $kinds = null === $pullRequests ? null : $this->kindsOrNone($seen->project, $this->ofTasks($pullRequests['reworks'], $ready));

        return null === $pullRequests || null === $kinds ? null : QueueOrder::of($ready, $kinds, $this->waitingBehind($plan, $pullRequests['all']));
    }

    // Nothing rather than an order from part of the pull requests, because a task whose pull request was left out would be taken for a new one and a wait on it would rank no task.
    /**
     * @param Closure(): array{reworks: array<int, BranchPullRequest>, all: array{of: array<int, list<int>>, closedBy: array<int, list<int>>}} $read
     *
     * @return array{reworks: array<int, BranchPullRequest>, all: array{of: array<int, list<int>>, closedBy: array<int, list<int>>}}|null
     */
    private function pullRequestsOrNone(string $project, Closure $read): ?array
    {
        try {
            return $read();
        } catch (ForgeReadFailed|ForgeRateLimited|TrustNotChecked $failure) {
            $this->logger->warning('The open pull requests of the tasks of project {project} could not be read, so their order is not known: {reason}', ['project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return null;
        }
    }

    /**
     * @param array<int, BranchPullRequest> $reworks
     * @param list<QueuedIssue>             $tasks
     *
     * @return array<int, BranchPullRequest>
     */
    private function ofTasks(array $reworks, array $tasks): array
    {
        return array_intersect_key($reworks, array_flip(array_map(static fn (QueuedIssue $issue): int => $issue->number(), $tasks)));
    }

    // Nothing rather than a guessed kind, because an open pull request taken for other work would be picked behind a sent back one.
    /**
     * @param array<int, BranchPullRequest> $reworks
     *
     * @return array<int, OpenPullRequestWork>|null
     */
    private function kindsOrNone(string $project, array $reworks): ?array
    {
        try {
            return $this->kinds->of($project, $reworks);
        } catch (ForgeReadFailed|ForgeRateLimited $failure) {
            $this->logger->warning('The work on the open pull requests of project {project} could not be ranked, so their order is not known: {reason}', ['project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return null;
        }
    }

    // On a read of their own, because the read for every open task may have failed on a pull request that now closes an urgent task while the branch listing still shows its old body.
    /**
     * @param list<QueuedIssue> $urgent
     *
     * @return list<QueuedIssue>|null
     */
    private function urgentOrderOrNone(HistoriesRead $seen, IntakePlan $plan, array $urgent): ?array
    {
        $pullRequests = $this->pullRequestsOrNone($seen->project, fn (): array => $this->pullRequests->urgentReworksAndAllOf($seen, $plan, $urgent));
        $kinds = null === $pullRequests ? null : $this->kindsOrNone($seen->project, $this->ofTasks($pullRequests['reworks'], $urgent));

        return null === $pullRequests || null === $kinds ? null : QueueOrder::of($urgent, $kinds, $this->waitingBehind($plan, $pullRequests['all']));
    }

    /**
     * @param list<QueuedIssue> $candidates
     */
    private function firstStillPickable(string $project, IntakePlan $plan, array $candidates): WorkPick
    {
        foreach ($candidates as $issue) {
            $steered = $this->stillSteeredOrEndOfTick($project, $issue);
            if ($steered instanceof WorkPick) {
                return $steered;
            }

            if (!$steered) {
                $this->logger->info('Task #{number} of project {project} is not picked: its author or last editor has no write access now.', ['number' => $issue->number(), 'project' => $project]);

                continue;
            }

            $pick = $this->pickWithRework($project, $issue, $plan);
            if ($pick instanceof WorkPick) {
                return $pick;
            }
        }

        return WorkPick::nothing(NothingPicked::NoTaskReady);
    }

    // A check that failed ends the tick, because skipping that task would pick one that sorts behind it.
    private function stillSteeredOrEndOfTick(string $project, QueuedIssue $issue): bool|WorkPick
    {
        try {
            return $this->isStillSteered($project, $issue);
        } catch (ItemNotAsPlanned $changed) {
            return $this->readAgainOnTheNextListing($project, $issue, $changed);
        } catch (ForgeReadFailed|ForgeRateLimited|TrustNotChecked $failure) {
            $this->logger->warning('The write-access check of task #{number} of project {project} failed, so nothing is picked: {reason}', ['number' => $issue->number(), 'project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return WorkPick::nothing(NothingPicked::TrustNotChecked);
        }
    }

    // Read again after the steering check, because a pull request opened on the task's branch during it makes the task a rework, never a fresh build.
    private function pickWithRework(string $project, QueuedIssue $issue, IntakePlan $plan): ?WorkPick
    {
        $now = $this->reworksOrNone($project, $plan, [$issue]);
        if (null === $now) {
            return WorkPick::nothing(NothingPicked::ListingIncomplete);
        }

        return $this->pickUnlessFailed($project, $this->taskOf($issue, $now), $plan);
    }

    // Nothing rather than reworks left out, because a task taken for a fresh build may have a pull request open.
    /**
     * @param list<QueuedIssue> $tasks
     *
     * @return array<int, BranchPullRequest>|null
     */
    private function reworksOrNone(string $project, IntakePlan $plan, array $tasks): ?array
    {
        try {
            return $this->pullRequests->reworksOf($project, $plan, $tasks);
        } catch (ForgeReadFailed|ForgeRateLimited|TrustNotChecked $failure) {
            $this->logger->warning('The open pull requests of the tasks of project {project} could not be read, so nothing is picked or shown: {reason}', ['project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return null;
        }
    }

    // Asked again before each pick, because access may have been withdrawn since the item was vouched. The history must still be of the planned item, because an edit in the second of the listing keeps the update time and may add a wait or change a label the plan does not hold. Its labels are vouched again too, because a label removed and applied again in that second by an account without write access leaves the label set as planned.
    private function isStillSteered(string $project, QueuedIssue $issue): bool
    {
        $steers = $this->accessAskedOncePerAccount($project);
        if (!$steers($issue->author())) {
            return false;
        }

        $history = $this->histories->of($project, $issue->number(), $issue->updatedAt());
        if (!$issue->isListedAs($history, $this->references)) {
            throw ItemNotAsPlanned::listedOtherwise($issue->number());
        }

        $vouching = Vouching::of($issue->author(), $history, $steers);
        if (!$vouching->trusted) {
            return false;
        }

        if (!$issue->isVouchedAs($vouching)) {
            throw ItemNotAsPlanned::vouchedOtherwise($issue->number());
        }

        return true;
    }

    // Nothing is picked even once the item is forgotten, because a task behind it would be picked out of order; a refused forget is only logged, because the tick is fail-closed either way.
    private function readAgainOnTheNextListing(string $project, QueuedIssue $issue, ItemNotAsPlanned $changed): WorkPick
    {
        $this->logger->warning('Task #{number} of project {project} is not the item it was planned with, so nothing is picked and the next listing reads it again: {reason}', ['number' => $issue->number(), 'project' => $project, 'reason' => $changed->getMessage(), 'exception' => $changed]);
        try {
            $this->store->forgetVouchingOf($project, $issue->number());
        } catch (ProjectHeldByAnotherWriter $held) {
            $this->logger->warning('Task #{number} of project {project} could not be forgotten, so the next listing may plan it as before: {reason}', ['number' => $issue->number(), 'project' => $project, 'reason' => $held->getMessage(), 'exception' => $held]);
        }

        return WorkPick::nothing(NothingPicked::TrustNotChecked);
    }

    // Remembered for one pick only, because the author is often the last editor and the one who applied the labels, and each ask is a forge call.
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

    // Null when the task failed for good, so the next one is tried; a refused read ends the tick, because a failure may be stored that it did not see. The pull requests were read before the failures, so a failure recorded during that forge read is still seen.
    private function pickUnlessFailed(string $project, Task $task, IntakePlan $plan): ?WorkPick
    {
        try {
            return $this->isHeldByAFailure($project, $task->number, $plan) ? null : WorkPick::picked($task);
        } catch (ProjectHeldByAnotherWriter $held) {
            $this->logger->warning('The failures of project {project} could not be read before task #{number} is picked, so nothing is picked this tick: {reason}', ['number' => $task->number, 'project' => $project, 'reason' => $held->getMessage(), 'exception' => $held]);

            return WorkPick::nothing(NothingPicked::ListingIncomplete);
        }
    }

    // Read under the lock a failure is recorded with, so a task marked failed after the plan was made is never picked. Its waits are the ones the plan resolved, because a wait on a pull request stands for the tasks that pull request closes.
    private function isHeldByAFailure(string $project, int $number, IntakePlan $plan): bool
    {
        $failures = $this->store->failuresUnderTheListingLock($project);

        return isset($failures[$number]) || array_any($plan->dependsOn[$number] ?? [], static fn (int $target): bool => isset($failures[$target]));
    }

    /**
     * @param array<int, BranchPullRequest> $reworks
     */
    private function taskOf(QueuedIssue $issue, array $reworks): Task
    {
        $rework = $reworks[$issue->number()] ?? null;

        return new Task($issue->number(), $issue->title(), $rework?->number, $rework?->branch, $issue->priority()->asTaskPriority());
    }

    // From the pull requests read now with their authors' trust and branches, never from the plan's closing links, because those keep the trust of their listing; by the rule the open-work report uses, so a wait the intake ignores ranks no task.
    /**
     * @param array{of: array<int, list<int>>, closedBy: array<int, list<int>>} $pullRequests
     *
     * @return array<int, int>
     */
    private function waitingBehind(IntakePlan $plan, array $pullRequests): array
    {
        return WaitingTasks::behind($plan->openTasks(), static fn (QueuedIssue $waiting, int $number): array => $plan->tasksAWaitStandsFor($waiting->number(), $number, $pullRequests));
    }
}
