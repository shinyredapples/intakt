<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Budget\Contract\Holds;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Review\Contract\OwnerCapOnBuilds;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use Intakt\Plugin\Notifier\Contract\Notices;
use Intakt\Plugin\WorkSource\Contract\Task;
use Psr\Log\LoggerInterface;

// Pause and drain stop admission itself, and the owner's full queue defers the one task that would add to it; a back-off is none of them, because it refuses the model call a build makes, not the slot.
final readonly class BuildHolds
{
    // A pause wins over a drain, as in the reference loop: only the owner's resume or the expiry they chose ends a pause, so it is the reason that outlasts a drain's update.
    private const array STOPPING_BUILDS = [SharedHold::Pause, SharedHold::Drain];

    public function __construct(
        private Holds $holds,
        private LoggerInterface $logger,
        private OwnerCapOnBuilds $ownerCap,
        private Notices $notices,
    ) {
    }

    // Read before the walk and before each lookup in it (the urgent search's listing and picks past a full review cap too), so a pause or a drain committed while an earlier project was asked stops the next lookup.
    public function stopIfHeld(): void
    {
        $hold = $this->stoppingBuilds();
        if ($hold instanceof SharedHold) {
            throw new BuildsHeld($hold);
        }
    }

    // No contender while a hold keeps the slot free, from the walk's start or from any lookup in it. Logged, because a free slot beside waiting work is otherwise indistinguishable from a lane with nothing to build.
    /**
     * @param callable(): list<string> $walk
     *
     * @return list<string>
     */
    public function contendersUnlessHeld(int $slot, callable $walk): array
    {
        try {
            $this->stopIfHeld();

            return $walk();
        } catch (BuildsHeld $held) {
            $this->logger->info('A build slot stays free while a hold stops new builds.', ['slot' => $slot, 'hold' => $held->hold->value]);

            return [];
        }
    }

    // Read again inside the claim, so a hold committed after the walk's check rolls the claim back.
    public function refusal(): ?Claim
    {
        return $this->stoppingBuilds() instanceof SharedHold ? Claim::OnHold : null;
    }

    // One task and never the walk, so the slot goes to work that needs no owner. Never a rework, because it adds no request of its own. Notices keeps the notice to one for each commit that showed the need, however often the task is offered again.
    public function waitsForTheOwner(string $project, Task $task): bool
    {
        $commit = null === $task->reworkOf ? $this->ownerCap->commitThatDefers($project, $task->number) : null;
        if (null === $commit) {
            return false;
        }

        $this->logger->info('A build that needs the owner waits while the owner\'s places are taken.', ['project' => $project, 'task' => $task->number]);
        $message = sprintf('The build of task #%d of %s waits: it needs your decision, and your queue is full. It can start once a place frees.', $task->number, $project);
        $this->notices->send(new Notice(NoticeKind::Owner, $project, '#'.$task->number, 'build waits for a place '.$commit, $message));

        return true;
    }

    private function stoppingBuilds(): ?SharedHold
    {
        $inEffect = $this->holds->sharedInEffect();

        return array_find(self::STOPPING_BUILDS, static fn (SharedHold $hold): bool => in_array($hold, $inEffect, true));
    }
}
