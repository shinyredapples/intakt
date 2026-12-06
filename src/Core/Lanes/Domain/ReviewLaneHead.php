<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

// One pushed head in the review lane's queue. It holds a review slot only while it is in review, so a head waiting for CI holds none.
#[ORM\Entity]
#[ORM\Table(name: 'review_lane_head')]
#[ORM\Index(name: 'review_lane_head_queued_at', columns: ['queued_at'])]
final readonly class ReviewLaneHead
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        public string $project,
        #[ORM\Id]
        #[ORM\Column(name: 'change_ref', length: 255)]
        public string $change,
        #[ORM\Column(length: 64)]
        public string $head,
        // The head's place in the queue, kept while it waits for CI.
        #[ORM\Column(name: 'queued_at', type: 'utc_datetime_immutable')]
        public DateTimeImmutable $queuedAt,
        // When the lane first read this head's CI as pending, never a run's own start, because a rerun keeps its first attempt's creation time.
        #[ORM\Column(name: 'pending_since', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $pendingSince = null,
        #[ORM\Column(name: 'look_again_at', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $lookAgainAt = null,
        #[ORM\Column(name: 'in_review_since', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $inReviewSince = null,
    ) {
    }
}
