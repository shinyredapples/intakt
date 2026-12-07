<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Budget\Contract\ExpiringRoom;
use Intakt\Core\Lanes\Contract\OpenPullRequests;
use Intakt\Core\Lanes\Domain\BuildsOnExpiringRoom;
use Intakt\Core\Lanes\Domain\HeadsInFlightLimit;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\LedgerOpenPullRequestCounts;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Psr\Log\LoggerInterface;

// Holds fresh builds only: a rework or a merge of main replaces a head already counted, so a limit filled with heads that need work would otherwise hold the very builds that let them merge. Expiring room lifts this limit and nothing else, because the review cap and the owner's holds are decided before a task reaches it.
final readonly class HeadsInFlightCheck
{
    public function __construct(
        private WorkSource $workSource,
        private LedgerOpenPullRequestCounts $counts,
        private ExpiringRoom $room,
        private LoggerInterface $logger,
    ) {
    }

    public static function startsANewTask(Task $task): bool
    {
        return null === $task->reworkOf;
    }

    // A count that cannot be read holds the project's new tasks, because a count taken as zero would start them past the limit, and no room lifts it then. Counted with the limit off too, because the project page shows the newest count, and without one it would show none or a total from before the limit was turned off. The count says whether a build expiring room started for the project still runs, so a later walk keeps the project page's notice while that build lasts.
    public function newTasksOf(string $project, BuildsOnExpiringRoom $running): NewTasks
    {
        $limit = $this->counts->limitOf($project);
        $open = $this->workSource->openPullRequestCount($project);
        if (null === $open) {
            if ($limit->isOff()) {
                return NewTasks::Start;
            }

            $this->logger->warning('No new task of project {project} starts: its open pull requests could not be counted against its limit of {limit}.', ['project' => $project, 'limit' => $limit->heads]);

            return NewTasks::Wait;
        }

        $counted = new OpenPullRequests($limit->heads, $open);
        $this->counts->record($project, $running->runOneOf($project) ? $counted->withANewTaskStartedOnExpiringRoom() : $counted);

        return match (true) {
            !$counted->holdsNewTasks() => NewTasks::Start,
            $this->roomLifts($running) => NewTasks::StartOnExpiringRoom,
            default => $this->waitingAtTheLimit($project, $counted),
        };
    }

    // A limit of 0 never holds, so its count is not read a second time in one walk.
    public function newTasksStillOf(string $project, BuildsOnExpiringRoom $running): NewTasks
    {
        return $this->counts->limitOf($project)->isOff() ? NewTasks::Start : $this->newTasksOf($project, $running);
    }

    // Asked again inside the claim's transaction, after the admission lock, with the builds every committed claim started on the room, because two slots, of one project or of two, whose walks both saw room for one more build would otherwise both start past their limits. The walk already found the project at its limit, so its count is not read again. The slot is marked in the same transaction, so a claim rolled back charges nothing.
    public function claimOnExpiringRoom(BuildSlots $slots, int $slot): Claim
    {
        if (!$this->roomLifts($slots->onExpiringRoom())) {
            return Claim::AtTheLimit;
        }

        $slots->markStartedOnExpiringRoom($slot);

        return Claim::TakenOnExpiringRoom;
    }

    // Recorded only once the claim committed, because a rolled-back claim must leave no lift on the project page, and the ledger's write must not share the claim's transaction.
    public function recordANewTaskStartedOnExpiringRoom(string $project, int $task): void
    {
        $counted = $this->counts->of($project);
        $this->counts->record($project, $counted->withANewTaskStartedOnExpiringRoom());
        $this->logger->info('Expiring room started task {task} of project {project} past its limit of {limit}: {open} open pull requests reach it.', ['task' => $task, 'project' => $project, 'limit' => $counted->limit, 'open' => $counted->open]);
    }

    private function roomLifts(BuildsOnExpiringRoom $running): bool
    {
        return HeadsInFlightLimit::isLiftedBy($this->room->inTypicalBuilds(), $running->inThePool());
    }

    private function waitingAtTheLimit(string $project, OpenPullRequests $counted): NewTasks
    {
        $this->logger->info('No new task of project {project} starts: {open} open pull requests reach its limit of {limit}.', ['project' => $project, 'open' => $counted->open, 'limit' => $counted->limit]);

        return NewTasks::Wait;
    }
}
