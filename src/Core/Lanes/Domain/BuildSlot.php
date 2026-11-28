<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

// One row per build slot holds the task in it and that task's place, so a worker started after a killed one resumes the slot from the database; a project's branch is unique among the rows, so two slots never hold one branch, whatever order their claims commit in.
#[ORM\Entity]
#[ORM\Table(name: 'lanes_build_slot')]
#[ORM\UniqueConstraint(name: 'lanes_build_slot_branch', columns: ['project', 'branch'])]
final class BuildSlot
{
    // Public and writable, because the state machine's marking store writes it.
    #[ORM\Column(length: 16, enumType: SlotPlace::class)]
    public SlotPlace $place = SlotPlace::Free;

    #[ORM\Column(nullable: true)]
    private ?string $project = null;

    #[ORM\Column(nullable: true)]
    private ?int $task = null;

    #[ORM\Column(nullable: true)]
    private ?string $branch = null;

    #[ORM\Column(nullable: true)]
    private ?string $remote = null;

    #[ORM\Column(nullable: true)]
    private ?string $image = null;

    // A small integer, because SQLite reads an INTEGER primary key as an autoincrement column, which the slot's number is not.
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::SMALLINT)]
        public readonly int $number,
    ) {
    }

    public function hold(SlotTask $task): void
    {
        $this->project = $task->lane->project;
        $this->task = $task->number;
        $this->branch = $task->branch();
        $this->remote = $task->lane->remote;
        $this->image = $task->lane->image;
    }

    public function empty(): void
    {
        $this->project = null;
        $this->task = null;
        $this->branch = null;
        $this->remote = null;
        $this->image = null;
    }

    public function heldTask(): ?SlotTask
    {
        if (null === $this->project || null === $this->task || null === $this->branch || null === $this->remote || null === $this->image) {
            return null;
        }

        return new SlotTask(new LaneProject($this->project, $this->remote, $this->image), $this->task);
    }
}
