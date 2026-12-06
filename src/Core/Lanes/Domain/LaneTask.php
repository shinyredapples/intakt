<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Core\Lanes\Contract\HeadWait;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'lane_task')]
#[ORM\UniqueConstraint(name: 'lane_task_project_task', columns: ['project', 'task'])]
final class LaneTask
{
    #[ORM\Column(length: 16, enumType: LaneTaskState::class)]
    private LaneTaskState $state = LaneTaskState::Waiting;

    #[ORM\Column(name: 'waits_because', type: Types::TEXT, nullable: true)]
    private ?string $waitsBecause = null;

    // Nullable, because the column stays null until the review lane records the phase of each pushed head (plan T57), and null counts as no head in flight for the review cap.
    #[ORM\Column(name: 'head_wait', length: 16, nullable: true, enumType: HeadWait::class)]
    private ?HeadWait $headWait = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        private readonly Uuid $id,
        #[ORM\Column(length: 255)]
        private readonly string $project,
        #[ORM\Column]
        private readonly int $task,
    ) {
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function project(): string
    {
        return $this->project;
    }

    public function task(): int
    {
        return $this->task;
    }

    // The marking store reads and writes the state through these two, because the column is private and Symfony's method store would need a public setter.
    public function place(): string
    {
        return $this->state->value;
    }

    // Only LaneTaskMarkingStore may call this outside tests: any other caller would skip the state machine's refusals.
    public function moveTo(string $place): void
    {
        $this->state = LaneTaskState::from($place);
    }

    // Kept on the task, because its slot goes to the next task and only this row still says why this one waits.
    public function recordWhyItWaits(string $reason): void
    {
        $this->waitsBecause = $reason;
    }

    public function whyItWaits(): ?string
    {
        return $this->waitsBecause;
    }

    public function recordTheHeadWait(?HeadWait $wait): void
    {
        $this->headWait = $wait;
    }

    public function headWait(): ?HeadWait
    {
        return $this->headWait;
    }
}
