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
        // The task the mark was written for, not a flag, because the release before the mark existed claims a slot without touching it (after a rollback of the image): only a slot still holding that task holds a build past the cap.
        #[ORM\Column(name: 'past_review_cap_task', type: 'uuid', nullable: true)]
        private ?Uuid $pastReviewCapTask = null,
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

    public function isPastTheReviewCap(): bool
    {
        return $this->task instanceof Uuid && $this->task->equals($this->pastReviewCapTask);
    }
}
