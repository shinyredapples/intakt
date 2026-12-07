<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Contract\ExpiringRoom;
use Intakt\Core\Lanes\Contract\OpenPullRequests;
use Intakt\Core\Lanes\Domain\ExpiringRoomLift;
use Intakt\Core\Lanes\Infrastructure\LedgerOpenPullRequestCounts;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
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
        private ExpiringRoom $room,
        private Ledger $ledger,
    ) {
    }

    public static function startsANewTask(Task $task): bool
    {
        return null === $task->reworkOf;
    }

    // A count that cannot be read holds the project's new tasks, because a count taken as zero would start them past the limit; so does a count whose record was refused, with no lift, because no record would show why a lift started a build past it. Counted with the limit off too, because the project page shows the newest count, and without one it would show none or a total from before the limit was turned off.
    public function holdOf(string $project): HeadsInFlightHold
    {
        $limit = $this->counts->limitOf($project);
        $open = $this->workSource->openPullRequestCount($project);
        if (null === $open) {
            if ($limit->isOff()) {
                return HeadsInFlightHold::Admits;
            }

            $this->logger->warning('No new task of project {project} starts: its open pull requests could not be counted against its limit of {limit}.', ['project' => $project, 'limit' => $limit->heads]);

            return HeadsInFlightHold::Unknown;
        }

        $counted = new OpenPullRequests($limit->heads, $open);
        $recorded = $this->counts->record($project, $counted);
        if (!$counted->holdsNewTasks()) {
            return HeadsInFlightHold::Admits;
        }

        $this->logger->info('No new task of project {project} starts: {open} open pull requests reach its limit of {limit}.', ['project' => $project, 'open' => $open, 'limit' => $limit->heads]);

        return $recorded ? HeadsInFlightHold::AtTheLimit : HeadsInFlightHold::Unknown;
    }

    // A limit of 0 never holds, so its count is not read a second time in one walk.
    public function stillHoldOf(string $project): HeadsInFlightHold
    {
        return $this->counts->limitOf($project)->isOff() ? HeadsInFlightHold::Admits : $this->holdOf($project);
    }

    // The room is the pool's, so the builds it already carries are counted over every project; an unknown room never lifts the limit.
    public function liftedByExpiringRoom(int $startedPastTheLimit): bool
    {
        return new ExpiringRoomLift($this->room->typicalBuilds())->admitsAFreshBuildBeside($startedPastTheLimit);
    }

    // Called once the claim committed, so a claim rolled back leaves neither a record nor a line saying it started; a refused append is only logged, because the slot already holds the task.
    public function recordStartOnExpiringRoom(FillBuildSlot $fill, int $task): void
    {
        $payload = json_encode(['project' => $fill->project, 'task' => $task, 'slot' => $fill->slot], JSON_THROW_ON_ERROR);
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::StartedOnExpiringRoom, $payload, $fill->project));
        if (!$appended->succeeded()) {
            $this->logger->warning('The start of task {task} of project {project} on expiring room was not recorded: {reason}', ['project' => $fill->project, 'task' => $task, 'reason' => $appended->failure]);
        }

        $this->logger->info('Task {task} of project {project} starts in build slot {slot} on expiring room, past its limit on heads in flight.', ['project' => $fill->project, 'task' => $task, 'slot' => $fill->slot]);
    }
}
