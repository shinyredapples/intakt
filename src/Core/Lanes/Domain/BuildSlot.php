<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

// Written only through Infrastructure\BuildSlots' single statements, because a check-then-write on a slot would let two consumers take one task.
// The unique index on the task is the backstop of "never two slots on one branch": a task is one branch and holds at most one slot.
#[ORM\Entity]
#[ORM\Table(name: 'build_slot')]
#[ORM\UniqueConstraint(name: 'build_slot_task', columns: ['task'])]
final class BuildSlot
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        private readonly int $number,
        #[ORM\Column(type: 'uuid', nullable: true)]
        private readonly ?Uuid $task = null,
    ) {
    }

    public function number(): int
    {
        return $this->number;
    }

    public function task(): ?Uuid
    {
        return $this->task;
    }
}
