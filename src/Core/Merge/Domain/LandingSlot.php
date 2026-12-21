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
    ) {
    }
}
