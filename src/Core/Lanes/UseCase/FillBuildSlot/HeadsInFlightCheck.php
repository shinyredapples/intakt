<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Contract\OpenPullRequests;
use Intakt\Core\Lanes\Infrastructure\LedgerOpenPullRequestCounts;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Psr\Log\LoggerInterface;

// Holds fresh builds only: a rework or a merge of main replaces a head already counted, so a limit filled with heads that need work would otherwise hold the very builds that let them merge.
final readonly class HeadsInFlightCheck
{
    public function __construct(
        private WorkSource $workSource,
        private LedgerOpenPullRequestCounts $counts,
        private LoggerInterface $logger,
    ) {
    }

    public static function startsANewTask(Task $task): bool
    {
        return null === $task->reworkOf;
    }

    // A count that cannot be read holds the project's new tasks, because a count taken as zero would start them past the limit. Counted with the limit off too, because the project page shows the newest count, and without one it would show none or a total from before the limit was turned off.
    public function holdsNewTasksOf(string $project): bool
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
        if ($counted->holdsNewTasks()) {
            $this->logger->info('No new task of project {project} starts: {open} open pull requests reach its limit of {limit}.', ['project' => $project, 'open' => $open, 'limit' => $limit->heads]);
        }

        return $counted->holdsNewTasks();
    }

    // A limit of 0 never holds, so its count is not read a second time in one walk.
    public function stillHoldsNewTasksOf(string $project): bool
    {
        return !$this->counts->limitOf($project)->isOff() && $this->holdsNewTasksOf($project);
    }
}
