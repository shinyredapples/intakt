<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

// The unique index on the task backs "never two slots on one branch" because a task is one branch, so a second slot holding it must fail; BuildSlots writes it in single statements for the same reason.
#[ORM\Entity]
#[ORM\Table(name: 'build_slot')]
#[ORM\UniqueConstraint(name: 'build_slot_task', columns: ['task'])]
final readonly class BuildSlot
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        private int $number,
        #[ORM\Column(type: 'uuid', nullable: true)]
        private ?Uuid $task = null,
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
