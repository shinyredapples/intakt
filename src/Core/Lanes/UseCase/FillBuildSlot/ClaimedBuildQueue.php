<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlot;
use Intakt\Plugin\WorkSource\Contract\Task;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

// Its own class, because the fill's handler is at its complexity limit and the send after the commit is one step of its own.
final readonly class ClaimedBuildQueue
{
    public function __construct(
        private MessageBusInterface $bus,
    ) {
    }

    // Only once the claim committed, so a claim rolled back or lost never leaves a build behind. A worker that stops between the commit and this send leaves the slot held without a build until ReleaseStrandedClaims frees it. The message carries the moment the slot stores, so the build can tell its own claim from a later one. A rework queues nothing yet (#4688), so its slot stays held as before.
    public function queue(SlotClaim $slotClaim, Task $task): void
    {
        if (null !== $task->reworkOf) {
            return;
        }

        try {
            $this->bus->dispatch(new BuildClaimedTask($slotClaim->project, $slotClaim->task, $slotClaim->slot, $slotClaim->claimedAt));
        }
        // Boundary: the send after the claim committed, because a slot whose build was never queued would stay held with nothing building in it. The release parks the task and queues the slot's fills, then the failure goes on to Messenger.
        catch (Throwable $failure) {
            $this->bus->dispatch(new ReleaseBuildSlot($slotClaim->project, $slotClaim->slot, $slotClaim->task, FillBuildSlotHandler::NOT_QUEUED, claimedAt: $slotClaim->claimedAt));

            throw $failure;
        }
    }
}
