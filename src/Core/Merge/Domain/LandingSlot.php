<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

// One row per project, because a conditional update of one row picks a single winner on every engine (#344, decision 4).
#[ORM\Entity]
#[ORM\Table(name: 'landing_slot')]
final readonly class LandingSlot
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        public string $project,
        #[ORM\Column(name: 'change_id', length: 255, nullable: true)]
        public ?string $change = null,
        #[ORM\Column(length: 64, nullable: true)]
        public ?string $head = null,
        #[ORM\Column(name: 'taken_at', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $takenAt = null,
        // Set once the job holds its lock, so a free lock proves death only after the worker started.
        #[ORM\Column(name: 'job_started_at', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $jobStartedAt = null,
        // Raised on every take, so two takes of the same head stay apart.
        #[ORM\Column(options: ['default' => 0])]
        public int $turn = 0,
        // The clean merge of main prepared in this turn, because only that exact commit keeps the approved head's verdicts, approval and place when the forge shows it.
        #[ORM\Column(length: 64, nullable: true)]
        public ?string $merged = null,
        // The turn that recorded the merge, because a release that knows no merge column can take the slot again and leave an old merge behind.
        #[ORM\Column(name: 'merged_turn', nullable: true)]
        public ?int $mergedTurn = null,
        // The pull request's update time when it first showed the merge, because the push of the merge moves that time and only a later one is an edit.
        #[ORM\Column(name: 'merge_shown_at', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $mergeShownAt = null,
        // The digest of the pull request's content read before the push, because an edit made before the merge is first seen would otherwise pass for the push.
        #[ORM\Column(name: 'content_before_push', length: 64, nullable: true)]
        public ?string $contentBeforePush = null,
        // The main commit the merge holds, because CI tested the head on exactly that main and only from there may main move to it.
        #[ORM\Column(name: 'merged_main', length: 64, nullable: true)]
        public ?string $mergedMain = null,
    ) {
    }

    // Null when the merge belongs to an earlier turn, so a merge left behind never speaks for the current one.
    public function mergeOfThisTurn(): ?string
    {
        return $this->mergedTurn === $this->turn ? $this->merged : null;
    }

    public function mainOfThisTurnsMerge(): ?string
    {
        return $this->mergedTurn === $this->turn ? $this->mergedMain : null;
    }

    // Exact commit only, because another merge with the same parents was never part of the approved head's turn and must be reviewed as a new head.
    public function isPreparedMerge(string $change, ?string $commit): bool
    {
        return null !== $commit && $this->change === $change && $this->mergeOfThisTurn() === $commit;
    }
}
