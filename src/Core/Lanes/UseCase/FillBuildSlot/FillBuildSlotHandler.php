<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Domain\ProjectsWithAShare;
use Intakt\Core\Lanes\Domain\ShareStanding;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlot;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Workflow\WorkflowInterface;
use Throwable;

#[AsCommandHandler(handles: FillBuildSlot::class)]
final readonly class FillBuildSlotHandler
{
    private const int CLAIMS_REFUSED_AT_MOST = 3;

    // The reason a parked task shows, so the Maintainer reads why its slot was given back before any build ran.
    public const string NOT_QUEUED = 'the build could not be queued';

    private UrgentWork $urgentWork;

    /**
     * @param array<int|string, int> $shares
     */
    public function __construct(
        private WorkSource $workSource,
        private BuildSlots $slots,
        private LaneTasks $tasks,
        private BuildStarts $starts,
        private EntityManagerInterface $manager,
        #[Autowire(service: 'state_machine.lane_task')]
        private WorkflowInterface $laneTask,
        #[Autowire(param: BuildServices::SLOTS)]
        private int $slotCount,
        #[Autowire(param: LanesServices::WEEKLY_SHARES)]
        private array $shares,
        private ClockInterface $clock,
        private ReviewCapAdmission $reviewCap,
        private HeadsInFlightCheck $headsInFlight,
        private MessageBusInterface $bus,
        private RolledBackClaim $rolledBack,
        private BuildHolds $holds,
    ) {
        $this->urgentWork = new UrgentWork($workSource, $holds);
    }

    // Each pick comes from nextWork(), so the work source's checks before a pick (write access, a changed item, a failure) hold for every task a slot takes. The message's project does not choose the work: every project with a share is asked, urgent work goes first and the week's standing orders the rest.
    public function __invoke(FillBuildSlot $command): void
    {
        if ($command->slot < 1 || $command->slot > $this->slotCount) {
            return;
        }

        $this->slots->open(BuildSlots::ADMISSION_SLOT);
        $this->slots->open($command->slot);
        $this->fillAgainWhenRefused($command);
    }

    // A lock wait or a deadlock says another writer was in the way, not that anybody holds the task, so the task is not passed over: the slot starts again with a fresh read and gets the same pick, a bounded number of times before Messenger retries the message.
    private function fillAgainWhenRefused(FillBuildSlot $command): void
    {
        for ($refusals = 1;; ++$refusals) {
            try {
                $this->fill($command);

                return;
            } catch (RetryableException $refused) {
                if (self::CLAIMS_REFUSED_AT_MOST === $refusals) {
                    throw $refused;
                }
            }
        }
    }

    // An outranked claim means another slot committed a start after this walk read the order, or the week turned and its standing started again from nothing. One walk per slot and one for the week turning cover the usual case; a slot that is freed and started again meanwhile can outrank the fill once more, so a fill still outranked after them gives the message back to Messenger instead of acknowledging it while eligible work waits.
    private function fill(FillBuildSlot $command): void
    {
        $contenders = ProjectsWithAShare::of($this->shares);
        $walksAtMost = $this->slotCount + 1;

        for ($walks = 0; [] !== $contenders; ++$walks) {
            if ($walksAtMost === $walks) {
                throw SlotStillOutranked::of($command->slot, $walks);
            }

            $contenders = $this->contendersLeftAfterAWalk($command->slot, $contenders);
        }
    }

    // A slot already filled asks no project, so the extra fills queued for one slot (one per project) cost nothing once one of them took it; a pause or a drain asks none either, also for urgent work.
    /**
     * @param list<string> $contenders
     *
     * @return list<string>
     */
    private function contendersLeftAfterAWalk(int $slot, array $contenders): array
    {
        if (!$this->slots->isFree($slot)) {
            return [];
        }

        return $this->holds->contendersUnlessHeld($slot, fn (): array => $this->contendersLeftAfterAWalkTheHoldsAdmit($slot, $contenders));
    }

    // A full review cap with a live mark asks no project, since every pick would be refused. With the cap full and no mark, only urgent work may start, so the walk asks the projects and keeps only those offering it. An outranked claim keeps the projects not found empty, because they still have work and the next walk orders them again by the starts committed since.
    /**
     * @param list<string> $contenders
     *
     * @return list<string>
     */
    private function contendersLeftAfterAWalkTheHoldsAdmit(int $slot, array $contenders): array
    {
        $admission = $this->reviewCap->admissionBeside($this->slots);
        if (CapAdmission::Full === $admission) {
            $this->reviewCap->staysFree($slot);

            return [];
        }

        $walk = $this->walkAsking($slot, ShareStanding::of($this->shares, $this->starts->thisWeek($this->clock->now()), $contenders)->order(), $admission);

        // Each turn takes a project away or turns one urgent pick into normal work, so the walk ends.
        while (null !== $project = $walk->nextContender()) {
            $walk = $this->afterTheTurnOf($project, $walk);
            if (!$walk instanceof Walk) {
                return $walk;
            }
        }

        return $this->reviewCap->contendersLeftAfter($walk, $contenders);
    }

    // Every contender is asked before any claim, because only its pick tells whether it offers urgent work. The contenders stay whole, because a claim that finds the cap open again hands them all to a normal walk. The holds are read before each lookup, so a pause or a drain committed while an earlier project was asked stops the next lookup and ends the walk.
    /**
     * @param list<string> $order
     */
    private function walkAsking(int $slot, array $order, CapAdmission $admission): Walk
    {
        $walk = new Walk($slot, $order, [], [], [], $admission);

        foreach ($order as $project) {
            $this->holds->stopIfHeld();
            $passedOver = new PassedOverTasks(...$this->tasks->notWaiting($project));
            $walk = $this->urgentWork->pastNormalWorkIn($walk->picking($project, $this->workSource->nextWork($project, WorkerState::Free, $passedOver)->task, $passedOver), $project);
        }

        return $walk->counted($this->openPullRequestsCounted());
    }

    // Counted after every pick, so a pull request opened while a later contender was asked still holds the new task it brings to the limit. Every configured project is counted, a weekly share of 0 or a limit of 0 too, whatever it offers, because the project page shows the newest count and would otherwise keep showing none or an old total.
    /**
     * @return array<int|string, CountedHold>
     */
    private function openPullRequestsCounted(): array
    {
        $heldAtTheLimit = [];
        foreach (array_map(strval(...), array_keys($this->shares)) as $project) {
            $heldAtTheLimit[$project] = $this->headsInFlight->holdOf($project);
        }

        return $heldAtTheLimit;
    }

    // An outranked claim hands every contender still in the walk to the next walk, because each of them still has work that the newer standing must order again; so does a claim that met a pause or a drain, because the next walk reads the hold again before it asks anyone and logs why the slot stays free. A claim held under the lock, by the room another slot took meanwhile or by a lift the ledger refused to record, ends the project's turn, because behind its held new task only new tasks wait.
    /**
     * @return Walk|list<string>
     */
    private function afterTheTurnOf(string $project, Walk $walk): Walk|array
    {
        $claim = $this->fillFromTheProject($project, $walk);

        return match (true) {
            $claim instanceof Walk => $claim,
            Claim::Lost === $claim, Claim::Held === $claim => $walk->without($project),
            Claim::Taken === $claim, Claim::TakenOnExpiringRoom === $claim => [],
            Claim::Outranked === $claim, Claim::OnHold === $claim => $walk->contenders,
            Claim::CapFull === $claim => $this->refusedByTheCap($walk->slot),
            Claim::CapOpened === $claim, Claim::CapClosed === $claim => $walk->contenders,
        };
    }

    // A slot that another worker filled meanwhile counts as taken, so no other project is asked for it. The walk's first pick is claimed first, so the work source is not asked twice for it. A project left with normal work while another still offers urgent work steps aside within this walk, with that work as its pick: a new walk would pick its lost urgent task again (a held branch keeps losing it) and never reach the other project. Past a full review cap, the pick after a lost claim passes over normal work as the walk's first picks did, so a normal rework behind the lost urgent task does not hide the next urgent one.
    private function fillFromTheProject(string $project, Walk $walk): Claim|Walk
    {
        while ($this->slots->isFree($walk->slot)) {
            $task = $walk->firstPickOf($project);
            $passedOver = $walk->passedOverBy($project);

            // A source that offers a passed-over task again would loop for ever, so the project offers nothing instead.
            if (!$task instanceof Task || $passedOver->contains($task->number) || $walk->refuses($task)) {
                return Claim::Lost;
            }

            if ($walk->holdsUrgentWorkOfAnother($project, $task)) {
                return $walk;
            }

            $claim = $this->claimedUnlessHeldAtTheLimit($project, $task, $walk);
            if (Claim::Lost !== $claim) {
                return $claim;
            }

            // A hold committed since the last lookup ends the walk before the work source is asked again.
            $this->holds->stopIfHeld();
            $passedOver = $passedOver->with($task->number);
            $walk = $this->urgentWork->pastNormalWorkIn($walk->picking($project, $this->workSource->nextWork($project, WorkerState::Free, $passedOver)->task, $passedOver), $project);
        }

        return Claim::Taken;
    }

    // The order puts work on open pull requests first, so behind a held new task only new tasks wait: a held task ends the project's turn. The recount stays in the walk the claim gets, so the claim knows whether it starts past the limit.
    private function claimedUnlessHeldAtTheLimit(string $project, Task $task, Walk $walk): Claim
    {
        $walk = $this->headsInFlight->recountedBefore($project, $task, $walk);
        if ($this->headsInFlight->holds($project, $task, $walk)) {
            return Claim::Held;
        }

        return $this->claimed(new FillBuildSlot($project, $walk->slot), $task, $walk);
    }

    // A unique index refusing the task or its branch means another slot holds it, so the claim is lost and the slot moves on; caught outside the transaction, because PostgreSQL aborts a transaction on the refusal. Any write that fails after the lift was appended (a refused slot mark, a duplicate key, a refused task transition or commit) rolls the claim back in the database only, so either catch forgets what the entity manager flushed: the lift's ledger record would otherwise stay in the identity map and collide with the next record, which SQLite gives the same position. A start on expiring room is logged only after the commit, so a claim rolled back or refused at the commit leaves no line saying it started.
    private function claimed(FillBuildSlot $fill, Task $task, Walk $walk): Claim
    {
        $this->tasks->record($fill->project, $task->number);
        $claim = Claim::Lost;
        $slotClaim = new SlotClaim($fill->project, $task->number, $fill->slot, $this->clock->now());

        try {
            $this->slots->inOneTransaction(function () use ($slotClaim, $task, $walk, &$claim): bool {
                $claim = $this->startHoldingTheSlot($slotClaim, $task, $walk);

                return $claim->isTaken();
            });
        } catch (UniqueConstraintViolationException) {
            $this->rolledBack->forgetWhatItFlushed();

            return Claim::Lost;
        }
        // Boundary: the claim's transaction, because whatever failed in it, the database rolled back what the entity manager still holds as flushed.
        catch (Throwable $failure) {
            $this->rolledBack->forgetWhatItFlushed();

            throw $failure;
        }

        if (!$claim->isTaken()) {
            return $claim;
        }

        $this->headsInFlight->logStartOnExpiringRoom($claim, $fill, $task->number);
        $this->startTheBuild($slotClaim, $task);

        return $claim;
    }

    // The admission lock comes first, so a claim never holds a branch's unique index entry while it waits for the admission row: otherwise slot 1, whose own row is the admission row, could wait on that entry while its holder waits on slot 1, a deadlock. On SQLite the lock writes nothing, so the claim is still the first statement and takes the write lock that keeps another slot's commit from landing between the read of the task and the claim. Both come before any plain read, so the standing is read after the claim before it committed, and so are the install's holds, so a pause or a drain committed after the walk's check rolls the claim back, and the review lane, whose head may have finished its CI since the walk. The lift by expiring room is recorded after the last check that can roll the claim back, so the ledger and the slot commit it together or not at all. Anything but a take rolls the slot's claim back.
    private function startHoldingTheSlot(SlotClaim $slotClaim, Task $task, Walk $walk): Claim
    {
        $fill = new FillBuildSlot($slotClaim->project, $slotClaim->slot);
        $this->slots->lockAdmission();
        if (!$this->slots->claim(Branch::of($fill->project, $task->number, $task->reworkBranch ?? BuildClaimedTask::freshBranchOf($task->number)), $slotClaim)) {
            return Claim::Lost;
        }

        $admission = $this->reviewCap->admissionBeside($this->slots);
        $refusal = $this->holds->refusal() ?? $admission->refusalOf($task, $walk);
        if ($refusal instanceof Claim) {
            return $refusal;
        }

        $laneTask = $this->tasks->locked($fill->project, $task->number);

        if (!$laneTask instanceof LaneTask || !$this->laneTask->can($laneTask, LaneTaskTransition::Start->value)) {
            return Claim::Lost;
        }

        if ($this->headsInFlight->holdsUnderTheLock($fill->project, $task, $walk)) {
            return Claim::Held;
        }

        $start = $this->confirmStillFurthestBehind($fill, $walk->admitting($task), $slotClaim->claimedAt);
        if (!$start instanceof Uuid) {
            return Claim::Outranked;
        }

        if (!$this->headsInFlight->recordsAnyLift($fill, $task, $walk)) {
            return Claim::Held;
        }

        $admission->markWhenPastTheCap($this->slots, $fill->slot, $start);

        $this->laneTask->apply($laneTask, LaneTaskTransition::Start->value);
        $this->manager->flush();

        return $this->headsInFlight->takenMarkingTheRoomItSpends($fill, $task, $walk);
    }

    // Logged here and not in the claim, because the claim rolls back and the log line is what tells a free slot beside waiting work from a lane with nothing to build.
    /**
     * @return list<string>
     */
    private function refusedByTheCap(int $slot): array
    {
        $this->reviewCap->staysFree($slot);

        return [];
    }

    // One reading of the clock, the claim's, so the start is charged to the week whose standing admitted it, also when the clock crosses into the next week between the check and the record. The row's id is what a mark past the cap names.
    /**
     * @param list<string> $contenders
     */
    private function confirmStillFurthestBehind(FillBuildSlot $fill, array $contenders, DateTimeImmutable $at): ?Uuid
    {
        if (0 !== ShareStanding::of($this->shares, $this->starts->thisWeek($at), $contenders)->positionOf($fill->project)) {
            return null;
        }

        return $this->starts->record($fill->project, $at, $fill->slot);
    }

    // Only once the claim committed, so a claim rolled back or lost never leaves a build behind. A worker that stops between the commit and this send leaves the slot held without a build. The message carries the moment the slot stores, so the build can tell its own claim from a later one. A rework queues nothing yet (#4688), so its slot stays held as before.
    private function startTheBuild(SlotClaim $slotClaim, Task $task): void
    {
        if (null !== $task->reworkOf) {
            return;
        }

        try {
            $this->bus->dispatch(new BuildClaimedTask($slotClaim->project, $slotClaim->task, $slotClaim->slot, $slotClaim->claimedAt));
        }
        // Boundary: the send after the claim committed, because a slot whose build was never queued would stay held with nothing building in it. The release parks the task and queues the slot's fills, then the failure goes on to Messenger.
        catch (Throwable $failure) {
            $this->bus->dispatch(new ReleaseBuildSlot($slotClaim->project, $slotClaim->slot, $slotClaim->task, self::NOT_QUEUED));

            throw $failure;
        }
    }
}
