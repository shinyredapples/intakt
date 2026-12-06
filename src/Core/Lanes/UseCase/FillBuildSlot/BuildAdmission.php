<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Budget\Contract\Holds;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\ReviewCap;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Kept apart from the walk, because the owner's pause and drain and the review cap with its one urgent exception hold every project alike, whatever task it offers (docs/design/05-architecture/03-choosing-work.md, step 5).
final readonly class BuildAdmission
{
    private const array HOLDS_STOPPING_ADMISSION = [SharedHold::Pause, SharedHold::Drain];

    private ReviewCap $cap;

    public function __construct(
        private Holds $holds,
        private BuildSlots $slots,
        private LaneTasks $tasks,
        #[Autowire(param: LanesServices::REVIEW_CAP)]
        int $reviewCap,
    ) {
        $this->cap = new ReviewCap($reviewCap);
    }

    // Read before a walk, so a lane that can admit nothing asks no project for work; refusal() decides again under the admission lock.
    public function admitsNoBuild(): bool
    {
        return $this->isHeld() || (!$this->cap->admitsABuildBeside($this->tasks->headsInFlight()) && $this->slots->holdABuildPastTheReviewCap());
    }

    // Read before a task is claimed, so a full cap neither records nor claims normal work and the walk looks only for urgent work; refusal() decides again under the admission lock.
    public function refusesAtTheCap(Task $task): bool
    {
        return !$task->isUrgent() && !$this->cap->admitsABuildBeside($this->tasks->headsInFlight());
    }

    // Called inside the claim's transaction after the admission lock, so two slots never pass on one reading; the mark of an urgent build past the cap is written in that transaction and rolled back with the claim. Null admits the task. Held stops every slot (a pause, a drain, or a full cap with its one urgent build already past it), while Capped refuses only this normal task, because urgent work may still start past the cap.
    public function refusal(int $slot, Task $task): ?Claim
    {
        if ($this->isHeld()) {
            return Claim::Held;
        }

        if ($this->cap->admitsABuildBeside($this->tasks->headsInFlight())) {
            return null;
        }

        if ($this->slots->holdABuildPastTheReviewCap()) {
            return Claim::Held;
        }

        if (!$task->isUrgent()) {
            return Claim::Capped;
        }

        $this->slots->markPastTheReviewCap($slot);

        return null;
    }

    // Pause and drain stop admission alike, because which of them wins only decides the reason the guard gives; the back-offs are the start guard's to apply.
    private function isHeld(): bool
    {
        return array_any($this->holds->sharedInEffect(), static fn (SharedHold $hold): bool => in_array($hold, self::HOLDS_STOPPING_ADMISSION, true));
    }
}
