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
        #[ORM\Column(name: 'on_expiring_room', options: ['default' => false])]
        private bool $onExpiringRoom = false,
        #[ORM\Column(name: 'past_review_cap_start', type: 'uuid', nullable: true)]
        public ?Uuid $pastReviewCapStart = null,
        #[ORM\Column(name: 'past_review_cap_older_starts', type: Types::BIGINT, nullable: true)]
        public ?int $pastReviewCapOlderStarts = null,
        // Microseconds since the epoch, exact on every engine, so a queued build compares its own claim with the slot's and an old copy cannot build the same task claimed again later.
        #[ORM\Column(name: 'claimed_at', type: Types::BIGINT, nullable: true)]
        public ?int $claimedAt = null,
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

    public function startedOnExpiringRoom(): bool
    {
        return $this->onExpiringRoom;
    }
}
