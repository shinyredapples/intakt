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
        // A token of the one claim it was written for, not a flag or the task, because the release before the mark existed frees and claims a slot without touching it (after a rollback of the image), also for the same task again. The token is a time-ordered UUID, so the start that release records for its claim is newer than the token and ends the mark (BuildSlots::holdABuildPastTheReviewCap()).
        #[ORM\Column(name: 'past_review_cap_claim', type: 'uuid', nullable: true)]
        private ?Uuid $pastReviewCapClaim = null,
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

    // The mark alone, because only the starts recorded after it can tell whether the slot still holds the build it was written for.
    public function isMarkedPastTheReviewCap(): bool
    {
        return $this->task instanceof Uuid && $this->pastReviewCapClaim instanceof Uuid;
    }
}
