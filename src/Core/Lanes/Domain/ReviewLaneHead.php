<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Plugin\Forge\Contract\CommitId;
use Symfony\Component\Uid\Uuid;

// One pushed head waiting in the review lane's queue, one per change, so a newer head replaces the one it supersedes.
#[ORM\Entity]
#[ORM\Table(name: 'review_lane_head')]
#[ORM\UniqueConstraint(name: 'review_lane_head_change', columns: ['project', 'change_id'])]
final readonly class ReviewLaneHead
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        public Uuid $id,
        #[ORM\Column(length: 255)]
        public string $project,
        #[ORM\Column(name: 'change_id', length: 255)]
        public string $change,
        #[ORM\Column(length: 64)]
        public string $head,
        #[ORM\Column(name: 'look_again_at', type: 'utc_datetime_immutable')]
        public DateTimeImmutable $lookAgainAt,
        // Empty until a read finds CI pending, so a head whose CI never started does not age into admission.
        #[ORM\Column(name: 'pending_since', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $pendingSince,
        // Empty until a look finds CI finished, because only then can a reviewer take the head, so only then does it hold the review cap.
        #[ORM\Column(name: 'ci_finished_at', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $ciFinishedAt,
        // How many looks started at this entry, so each look takes its own number before it reads.
        #[ORM\Column(options: ['default' => 0])]
        public int $looks,
        // The number of the look that last set or emptied ciFinishedAt, because two looks can write in the other order than they read, and only the look that started later may decide the mark.
        #[ORM\Column(name: 'ci_mark_look', nullable: true)]
        public ?int $ciMarkLook,
    ) {
    }

    public function commitId(): CommitId
    {
        return new CommitId($this->head);
    }
}
