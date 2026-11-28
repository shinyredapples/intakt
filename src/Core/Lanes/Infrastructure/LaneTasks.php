<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Symfony\Component\Uid\Uuid;

final readonly class LaneTasks
{
    public function __construct(
        private EntityManagerInterface $manager,
    ) {
    }

    // A task the lane has not seen yet is waiting by definition; null for one that is already building, parked, pushed or failed.
    public function waiting(string $project, int $number): ?LaneTask
    {
        $task = $this->manager->getRepository(LaneTask::class)->findOneBy(['project' => $project, 'task' => $number])
            ?? $this->added($project, $number);

        return LaneTaskState::Waiting->value === $task->place() ? $task : null;
    }

    private function added(string $project, int $number): LaneTask
    {
        $task = new LaneTask(Uuid::v7(), $project, $number);
        $this->manager->persist($task);

        return $task;
    }
}
