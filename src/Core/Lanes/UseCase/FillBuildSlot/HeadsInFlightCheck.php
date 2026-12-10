<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Contract\ExpiringRoom;
use Intakt\Core\Lanes\Contract\OpenPullRequests;
use Intakt\Core\Lanes\Domain\ExpiringRoomLift;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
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
        private BuildSlots $slots,
    ) {
    }

    public static function startsANewTask(Task $task): bool
    {
        return null === $task->reworkOf;
    }

    // A count that cannot be read holds the project's new tasks, because a count taken as zero would start them past the limit; so does a count whose record was refused with no older count on record, and one at the limit whose record was refused, with no lift, because no record would show why a build started. A count at the limit is logged only once a task is held, because expiring room may still let it start. Counted with the limit off too, because the project page shows the newest count, and without one it would show none or a total from before the limit was turned off.
    public function holdOf(string $project): CountedHold
    {
        $limit = $this->counts->limitOf($project);
        $open = $this->workSource->openPullRequestCount($project);
        if (null === $open) {
            if ($limit->isOff()) {
                return new CountedHold(HeadsInFlightHold::Admits);
            }

            $this->logger->warning('No new task of project {project} starts: its open pull requests could not be counted against its limit of {limit}.', ['project' => $project, 'limit' => $limit->heads]);

            return new CountedHold(HeadsInFlightHold::Unknown);
        }

        $counted = new OpenPullRequests($limit->heads, $open);
        $recorded = $this->counts->record($project, $counted);
        if (!$recorded && !$limit->isOff() && (null === $this->counts->of($project)->open || $counted->holdsNewTasks())) {
            $this->logger->warning('No new task of project {project} starts: its count of {open} open pull requests against its limit of {limit} was not recorded.', ['project' => $project, 'open' => $open, 'limit' => $limit->heads]);

            return new CountedHold(HeadsInFlightHold::Unknown, $counted);
        }

        return new CountedHold($counted->holdsNewTasks() ? HeadsInFlightHold::AtTheLimit : HeadsInFlightHold::Admits, $counted);
    }

    // The walk counted the projects in turn, so a pull request opened while a later project was counted is missing from this project's count: such a project is counted again just before the claim, after every other read of the walk. The recount stays in the walk, so the claim knows whether it starts past the limit.
    public function recountedBefore(string $project, Task $task, Walk $walk): Walk
    {
        if (!self::startsANewTask($task) || HeadsInFlightHold::Admits !== $walk->holdOf($project) || $walk->countedLast($project)) {
            return $walk;
        }

        return $walk->recounted($project, $this->stillHoldOf($project, $walk));
    }

    // A task the room lets past the limit here is checked again under the admission lock, because another slot may start one on the same room meanwhile.
    public function holds(string $project, Task $task, Walk $walk): bool
    {
        if (!self::startsANewTask($task)) {
            return false;
        }

        return match ($walk->holdOf($project)) {
            HeadsInFlightHold::Admits => false,
            HeadsInFlightHold::Unknown => true,
            HeadsInFlightHold::AtTheLimit => $this->heldUnlessLifted($project, $walk),
        };
    }

    // The room and the builds it carries are read again, because another slot may have started on the same room since the walk.
    public function holdsUnderTheLock(string $project, Task $task, Walk $walk): bool
    {
        return $this->startsPastTheLimit($project, $task, $walk) && $this->heldUnlessLifted($project, $walk);
    }

    // Appended in the claim's transaction, after every check that can roll it back, so only a write that fails after it (the task transition, the slot mark or the commit) can undo it, the claim then forgetting it in the entity manager, and a commit never lands without it; a refused append holds the task, because a build past the limit must have its lift on record. A task that starts below the limit, or a rework, has no lift to record.
    public function recordsAnyLift(FillBuildSlot $fill, Task $task, Walk $walk): bool
    {
        if (!$this->startsPastTheLimit($fill->project, $task, $walk)) {
            return true;
        }

        $payload = json_encode(['project' => $fill->project, 'task' => $task->number, 'slot' => $fill->slot], JSON_THROW_ON_ERROR);
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::StartedOnExpiringRoom, $payload, $fill->project));
        if (!$appended->succeeded()) {
            $this->logger->warning('Task {task} of project {project} does not start past its limit: its lift by expiring room was not recorded: {reason}', ['project' => $fill->project, 'task' => $task->number, 'reason' => $appended->failure]);
        }

        return $appended->succeeded();
    }

    // The mark is written in the claim's transaction, so the next claim under the lock counts this build against the room, and a rollback leaves none.
    public function takenMarkingTheRoomItSpends(FillBuildSlot $fill, Task $task, Walk $walk): Claim
    {
        if (!$this->startsPastTheLimit($fill->project, $task, $walk)) {
            return Claim::Taken;
        }

        $this->slots->markStartedOnExpiringRoom($fill->slot);

        return Claim::TakenOnExpiringRoom;
    }

    // Called once the claim committed, so a claim rolled back leaves no line saying it started.
    public function logStartOnExpiringRoom(Claim $claim, FillBuildSlot $fill, int $task): void
    {
        if (Claim::TakenOnExpiringRoom !== $claim) {
            return;
        }

        $this->logger->info('Task {task} of project {project} starts in build slot {slot} on expiring room, past its limit on heads in flight.', ['project' => $fill->project, 'task' => $task, 'slot' => $fill->slot]);
    }

    // Taken from the walk's count, its recount included, and not read again under the lock, because no claim opens a pull request.
    private function startsPastTheLimit(string $project, Task $task, Walk $walk): bool
    {
        return self::startsANewTask($task) && HeadsInFlightHold::AtTheLimit === $walk->holdOf($project);
    }

    // A limit of 0 never holds, so its count is not read a second time in one walk.
    private function stillHoldOf(string $project, Walk $walk): CountedHold
    {
        return $this->counts->limitOf($project)->isOff() ? new CountedHold(HeadsInFlightHold::Admits, $walk->countOf($project)) : $this->holdOf($project);
    }

    // The room is the pool's, so the builds it already carries are counted over every slot, whatever project it builds for; an unknown room never lifts the limit. The count and the limit logged are the ones the walk carries, which decided the hold, and not the ledger's newest count, because another slot's fill may have recorded a newer one since.
    private function heldUnlessLifted(string $project, Walk $walk): bool
    {
        $started = $this->slots->startedOnExpiringRoom();
        if (new ExpiringRoomLift($this->room->typicalBuilds())->admitsAFreshBuildBeside($started)) {
            return false;
        }

        $counted = $walk->countOf($project);
        $this->logger->info('No new task of project {project} starts: {open} open pull requests reach its limit of {limit}.', ['project' => $project, 'open' => $counted?->open, 'limit' => $counted?->limit]);

        return true;
    }
}
