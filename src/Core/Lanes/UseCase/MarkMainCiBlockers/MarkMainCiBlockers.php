<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\MarkMainCiBlockers;

use Closure;
use Intakt\Core\Lanes\Contract\MainCiBlockers;
use Intakt\Core\Lanes\Domain\MainCiFailures;
use Intakt\Plugin\Forge\Contract\Blocker;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\DefaultBranches;
use Intakt\Plugin\Forge\Contract\FixClaim;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeBudget;
use Intakt\Plugin\Forge\Contract\ForgeBudgets;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\WorkSource\Contract\OpenTask;
use Intakt\Plugin\WorkSource\Contract\OpenWork;
use Intakt\Plugin\WorkSource\Contract\TaskChange;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

// Holds no lane lock and opens no transaction, because every step is a forge read or a label write and a slow forge must not hold a lane.
#[AsAlias(MainCiBlockers::class)]
final readonly class MarkMainCiBlockers implements MainCiBlockers
{
    public function __construct(
        private DefaultBranches $branches,
        private CiGateEvidence $evidence,
        private WorkSource $work,
        private BlockerMarks $marks,
        private ForgeBudgets $budgets,
        private LoggerInterface $logger,
    ) {
    }

    public function markIn(string $project): void
    {
        // Skipped while the forge budget is down to its reserve, because this read runs on every tick like the listing and the reserve is kept for the CI reads and writes of open work.
        if (array_any($this->budgets->thisHour(), static fn (ForgeBudget $budget): bool => $budget->reserveInForce)) {
            return;
        }

        // Apart from the read of main, because an owed issue mark that keeps failing must not hold back a new blocker, nor a failing read of main an owed mark.
        $this->attempt($project, fn () => $this->marks->finishOwed($project));
        $this->attempt($project, fn () => $this->markConfirmedFixes($project));
    }

    /**
     * @param Closure(): void $step
     */
    private function attempt(string $project, Closure $step): void
    {
        try {
            $step();
        } catch (ForgeReadFailed|ForgeRateLimited|ForgeWriteFailed $failure) {
            // Logged and not raised, because the next tick reads main's CI again and makes the mark then.
            $this->logger->warning('Blockers of project {project} were not marked: {reason}', ['project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);
        }
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function markConfirmedFixes(string $project): void
    {
        $main = $this->branches->pinnedOf($project);
        if (!$main instanceof ForgeBranch) {
            return;
        }

        $failures = new MainCiFailures($main, $this->evidence->failedGatesOnBranch($project, $main));
        // Checked before the open work is read, because main is green on almost every tick and the work listing costs forge calls.
        if ($failures->isEmpty()) {
            return;
        }

        foreach ($this->tasksWithAPullRequest($project) as $task) {
            // Per task, because one issue that cannot be read or labeled must not hold back the blockers after it. A rate limit still ends the scan, since every later call would meet it too.
            try {
                $this->markTheConfirmedClaimsOf($project, $task, $failures);
            } catch (ForgeReadFailed|ForgeWriteFailed $failure) {
                $this->logger->warning('Task {task} of project {project} was not marked as a blocker: {reason}', ['task' => $task->number, 'project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);
            }
        }
    }

    /**
     * @return list<OpenTask>
     */
    private function tasksWithAPullRequest(string $project): array
    {
        $work = $this->work->openWork($project);
        if (!$work instanceof OpenWork) {
            return [];
        }

        return array_values(array_filter($work->tasks, static fn (OpenTask $task): bool => array_first($task->changes) instanceof TaskChange));
    }

    private function markTheConfirmedClaimsOf(string $project, OpenTask $task, MainCiFailures $failures): void
    {
        $change = array_first($task->changes);
        if (!$change instanceof TaskChange) {
            return;
        }

        $confirmed = array_find($this->marks->claimsOf($project, $task->number), static fn (FixClaim $claim): bool => $failures->confirm($claim->gate));
        if (!$confirmed instanceof FixClaim) {
            return;
        }

        $this->marks->mark($project, new Blocker($confirmed, new ChangeId($change->address)));
        $this->logger->info('Marked task {task} and its pull request {change} as a blocker: the {gate} gate fails on main.', ['task' => $task->number, 'change' => $change->address, 'gate' => $confirmed->gate]);
    }
}
