<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

// The unique indexes back "never two slots on one branch": two tasks that rework one pull request, or two pull requests on one head, share a branch, so the branch is held apart from the task, and a second slot holding either must fail on every engine. The number is a big integer, because SQLite reads a lone INTEGER primary key back as autoincrement and the migrations would then never match this mapping, and a smaller type would cap the slot count below what the configuration accepts.
#[ORM\Entity]
#[ORM\Table(name: 'build_slot')]
#[ORM\UniqueConstraint(name: 'build_slot_task', columns: ['task'])]
#[ORM\UniqueConstraint(name: 'build_slot_branch', columns: ['project', 'branch'])]
final readonly class BuildSlot
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::BIGINT)]
        private int $number,
        #[ORM\Column(type: 'uuid', nullable: true)]
        private ?Uuid $task = null,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $project = null,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $branch = null,
        // The build start of the urgent claim admitted past the review cap, not the task, because the release before this column existed frees and claims a slot again without touching it: only the start this release recorded names one build (Infrastructure\BuildSlots::holdABuildPastTheReviewCap()).
        #[ORM\Column(name: 'past_review_cap_start', type: 'uuid', nullable: true)]
        private ?Uuid $pastReviewCapStart = null,
        // How many slot-less starts the mark's project had when the mark was written, because ids of starts two processes make in one millisecond do not sort in the order they were made, and a count does not depend on either clock.
        #[ORM\Column(name: 'past_review_cap_slotless_starts', type: Types::BIGINT, nullable: true)]
        private ?int $pastReviewCapSlotlessStarts = null,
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

    public function project(): ?string
    {
        return $this->project;
    }

    public function branch(): ?string
    {
        return $this->branch;
    }

    public function pastReviewCapStart(): ?Uuid
    {
        return $this->pastReviewCapStart;
    }

    public function pastReviewCapSlotlessStarts(): ?int
    {
        return $this->pastReviewCapSlotlessStarts;
    }
}
