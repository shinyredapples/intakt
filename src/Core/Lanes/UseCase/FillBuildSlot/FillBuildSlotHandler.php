<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Domain\ProjectsWithAShare;
use Intakt\Core\Lanes\Domain\ShareStanding;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Workflow\WorkflowInterface;

#[AsCommandHandler(handles: FillBuildSlot::class)]
final readonly class FillBuildSlotHandler
{
    private const int CLAIMS_REFUSED_AT_MOST = 3;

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
    ) {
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

    // A slot already filled asks no project, so the extra fills queued for one slot (one per project) cost nothing once one of them took it; a full review cap asks none either, since every pick would be refused. An outranked claim keeps the projects not found empty, because they still have work and the next walk orders them again by the starts committed since.
    /**
     * @param list<string> $contenders
     *
     * @return list<string>
     */
    private function contendersLeftAfterAWalk(int $slot, array $contenders): array
    {
        if (!$this->slots->isFree($slot) || !$this->reviewCap->admitsABuildInto($slot)) {
            return [];
        }

        $walk = $this->walkAsking($slot, ShareStanding::of($this->shares, $this->starts->thisWeek($this->clock->now()), $contenders)->order());

        // Each turn takes a project away or turns one urgent pick into normal work, so the walk ends.
        while (null !== $project = $walk->nextContender()) {
            $walk = $this->afterTheTurnOf($project, $walk);
            if (!$walk instanceof Walk) {
                return $walk;
            }
        }

        return [];
    }

    // Every contender is asked once before any claim, because only its pick tells whether it offers urgent work.
    /**
     * @param list<string> $order
     */
    private function walkAsking(int $slot, array $order): Walk
    {
        $firstPicks = [];
        $passedOver = [];

        foreach ($order as $project) {
            $passedOver[$project] = new PassedOverTasks(...$this->tasks->notWaiting($project));
            $firstPicks[$project] = $this->workSource->nextWork($project, WorkerState::Free, $passedOver[$project])->task;
        }

        return new Walk($slot, $order, $firstPicks, $passedOver, $this->openPullRequestsCounted());
    }

    // Counted after every pick, so a pull request opened while a later contender was asked still holds the new task it brings to the limit. Every configured project is counted, a weekly share of 0 or a limit of 0 too, whatever it offers, because the project page shows the newest count and would otherwise keep showing none or an old total.
    /**
     * @return array<int|string, HeadsInFlightHold>
     */
    private function openPullRequestsCounted(): array
    {
        $heldAtTheLimit = [];
        foreach (array_map(strval(...), array_keys($this->shares)) as $project) {
            $heldAtTheLimit[$project] = $this->headsInFlight->holdOf($project);
        }

        return $heldAtTheLimit;
    }

    // An outranked claim hands every contender still in the walk to the next walk, because each of them still has work that the newer standing must order again. A claim held under the lock by the room another slot took meanwhile ends the project's turn, because behind its held new task only new tasks wait.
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
            Claim::Outranked === $claim => $walk->contenders,
            Claim::CapFull === $claim => [],
        };
    }

    // A slot that another worker filled meanwhile counts as taken, so no other project is asked for it. The walk's first pick is claimed first, so the work source is not asked twice for it. A project left with normal work while another still offers urgent work steps aside within this walk: a new walk would pick its lost urgent task again (a held branch keeps losing it) and never reach the other project.
    private function fillFromTheProject(string $project, Walk $walk): Claim|Walk
    {
        $passedOver = $walk->passedOverBy($project);
        $task = $walk->firstPickOf($project);

        while ($this->slots->isFree($walk->slot)) {
            // A source that offers a passed-over task again would loop for ever, so the project offers nothing instead.
            if (!$task instanceof Task || $passedOver->contains($task->number)) {
                return Claim::Lost;
            }

            $walk = $this->recountedBeforeANewTask($project, $task, $walk);
            if ($this->isHeldAtTheLimit($project, $task, $walk)) {
                return Claim::Lost;
            }

            if ($walk->holdsUrgentWorkOfAnother($project, $task)) {
                return $walk->steppingAside($project, $task, $passedOver);
            }

            $claim = $this->claimed(new FillBuildSlot($project, $walk->slot), $task, $walk);
            if (Claim::Lost !== $claim) {
                return $claim;
            }

            $passedOver = $passedOver->with($task->number);
            $task = $this->workSource->nextWork($project, WorkerState::Free, $passedOver)->task;
        }

        return Claim::Taken;
    }

    // The walk counted the projects in turn, so a pull request opened while a later project was counted is missing from this project's count: such a project is counted again just before the claim, after every other read of the walk. The recount stays in the walk, so the claim knows whether it starts past the limit.
    private function recountedBeforeANewTask(string $project, Task $task, Walk $walk): Walk
    {
        if (!HeadsInFlightCheck::startsANewTask($task) || HeadsInFlightHold::Admits !== $walk->holdOf($project) || $walk->countedLast($project)) {
            return $walk;
        }

        return $walk->recounted($project, $this->headsInFlight->stillHoldOf($project));
    }

    // The order puts work on open pull requests first, so behind a held new task only new tasks wait and the project offers nothing. A task the room lets past the limit is checked again under the admission lock, because another slot may start one on the same room meanwhile.
    private function isHeldAtTheLimit(string $project, Task $task, Walk $walk): bool
    {
        if (!HeadsInFlightCheck::startsANewTask($task)) {
            return false;
        }

        return match ($walk->holdOf($project)) {
            HeadsInFlightHold::Admits => false,
            HeadsInFlightHold::Unknown => true,
            HeadsInFlightHold::AtTheLimit => !$this->headsInFlight->liftedByExpiringRoom($this->slots->startedOnExpiringRoom()),
        };
    }

    // A unique index refusing the task or its branch means another slot holds it, so the claim is lost and the slot moves on; caught outside the transaction, because PostgreSQL aborts a transaction on the refusal. A start on expiring room is recorded only after the commit, so a claim rolled back or refused at the commit leaves no record of it.
    private function claimed(FillBuildSlot $fill, Task $task, Walk $walk): Claim
    {
        $this->tasks->record($fill->project, $task->number);
        $claim = Claim::Lost;

        try {
            $this->slots->inOneTransaction(function () use ($fill, $task, $walk, &$claim): bool {
                $claim = $this->startHoldingTheSlot($fill, $task, $walk);

                return Claim::Taken === $claim || Claim::TakenOnExpiringRoom === $claim;
            });
        } catch (UniqueConstraintViolationException) {
            return Claim::Lost;
        }

        if (Claim::TakenOnExpiringRoom === $claim) {
            $this->headsInFlight->recordStartOnExpiringRoom($fill, $task->number);
        }

        return $claim;
    }

    // The admission lock comes first, so a claim never holds a branch's unique index entry while it waits for the admission row: otherwise slot 1, whose own row is the admission row, could wait on that entry while its holder waits on slot 1, a deadlock. On SQLite the lock writes nothing, so the claim is still the first statement and takes the write lock that keeps another slot's commit from landing between the read of the task and the claim. Both come before any plain read, so the standing is read after the claim before it committed, and so is the review lane, whose head may have finished its CI since the walk. Anything but a take rolls the slot's claim back.
    private function startHoldingTheSlot(FillBuildSlot $fill, Task $task, Walk $walk): Claim
    {
        $this->slots->lockAdmission();
        if (!$this->slots->claim($fill->slot, Branch::of($fill->project, $task->number, $task->reworkBranch), $task->number)) {
            return Claim::Lost;
        }

        if (!$this->reviewCap->admitsABuildInto($fill->slot)) {
            return Claim::CapFull;
        }

        $laneTask = $this->tasks->locked($fill->project, $task->number);

        if (!$laneTask instanceof LaneTask || !$this->laneTask->can($laneTask, LaneTaskTransition::Start->value)) {
            return Claim::Lost;
        }

        $pastTheLimit = $this->startsPastTheLimit($fill->project, $task, $walk);
        if ($pastTheLimit && !$this->headsInFlight->liftedByExpiringRoom($this->slots->startedOnExpiringRoom())) {
            return Claim::Held;
        }

        if (!$this->confirmStillFurthestBehind($fill->project, $walk->admitting($task))) {
            return Claim::Outranked;
        }

        if ($pastTheLimit) {
            $this->slots->markStartedOnExpiringRoom($fill->slot);
        }

        $this->laneTask->apply($laneTask, LaneTaskTransition::Start->value);
        $this->manager->flush();

        return $pastTheLimit ? Claim::TakenOnExpiringRoom : Claim::Taken;
    }

    // Taken from the walk's count, its recount included, and not read again under the lock, because no claim opens a pull request; the room and the builds it carries are read again, because another slot may have started on the same room since the walk.
    private function startsPastTheLimit(string $project, Task $task, Walk $walk): bool
    {
        return HeadsInFlightCheck::startsANewTask($task) && HeadsInFlightHold::AtTheLimit === $walk->holdOf($project);
    }

    // The clock is read once, so the start is charged to the week whose standing admitted it, also when the clock crosses into the next week between the check and the record.
    /**
     * @param list<string> $contenders
     */
    private function confirmStillFurthestBehind(string $project, array $contenders): bool
    {
        $at = $this->clock->now();

        if (0 !== ShareStanding::of($this->shares, $this->starts->thisWeek($at), $contenders)->positionOf($project)) {
            return false;
        }

        $this->starts->record($project, $at);

        return true;
    }
}
