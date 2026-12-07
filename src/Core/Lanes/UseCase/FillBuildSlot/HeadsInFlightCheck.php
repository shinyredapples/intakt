<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Budget\Contract\ExpiringRoom;
use Intakt\Core\Lanes\Contract\OpenPullRequests;
use Intakt\Core\Lanes\Domain\HeadsInFlightLimit;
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

    // A count that cannot be read holds the project's new tasks, because a count taken as zero would start them past the limit, and no room lifts it then. Counted with the limit off too, because the project page shows the newest count, and without one it would show none or a total from before the limit was turned off.
    public function holdsNewTasksOf(string $project, int $freshBuildsRunning): bool
    {
        $limit = $this->counts->limitOf($project);
        $open = $this->workSource->openPullRequestCount($project);
        if (null === $open) {
            if ($limit->isOff()) {
                return false;
            }

            $this->logger->warning('No new task of project {project} starts: its open pull requests could not be counted against its limit of {limit}.', ['project' => $project, 'limit' => $limit->heads]);

            return true;
        }

        $counted = new OpenPullRequests($limit->heads, $open);
        $this->counts->record($project, $counted);
        if (!$counted->holdsNewTasks()) {
            return false;
        }

        return !$this->roomLiftsTheLimitOf($project, $counted, $freshBuildsRunning);
    }

    // A limit of 0 never holds, so its count is not read a second time in one walk.
    public function stillHoldsNewTasksOf(string $project, int $freshBuildsRunning): bool
    {
        return !$this->counts->limitOf($project)->isOff() && $this->holdsNewTasksOf($project, $freshBuildsRunning);
    }

    // Asked again inside the claim's transaction, after the admission lock, because two slots whose walks both saw room for one more build would otherwise both start past the limit; the newest count stands, because the forge is not asked while the lock is held. The start is recorded in the same transaction, so a rolled-back claim leaves no lift on the project page.
    public function admitsUnderTheLock(string $project, int $freshBuildsRunning): bool
    {
        $counted = $this->counts->of($project);
        if (!$counted->holdsNewTasks()) {
            return true;
        }

        if (!$this->isLifted($counted, $freshBuildsRunning)) {
            return false;
        }

        $this->counts->record($project, $counted->withANewTaskStartedOnExpiringRoom());

        return true;
    }

    private function roomLiftsTheLimitOf(string $project, OpenPullRequests $counted, int $freshBuildsRunning): bool
    {
        $context = ['project' => $project, 'open' => $counted->open, 'limit' => $counted->limit];
        if ($this->isLifted($counted, $freshBuildsRunning)) {
            $this->logger->info('Expiring room lets a new task of project {project} start: {open} open pull requests reach its limit of {limit}.', $context);

            return true;
        }

        $this->logger->info('No new task of project {project} starts: {open} open pull requests reach its limit of {limit}.', $context);

        return false;
    }

    private function isLifted(OpenPullRequests $counted, int $freshBuildsRunning): bool
    {
        return new HeadsInFlightLimit($counted->limit)->isLiftedBy($this->room->inTypicalBuilds(), $counted->open ?? 0, $freshBuildsRunning);
    }
}
