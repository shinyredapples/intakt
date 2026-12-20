<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

// One row per project, opened on first use, because the owner's rule gives each project one landing slot (maintainer decision 4 of #344) and a conditional update of one row lets exactly one of two takes win on every engine.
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
        // Set by the landing job once it holds the project's landing lock, so a free lock with this set proves the job died.
        #[ORM\Column(name: 'job_started_at', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $jobStartedAt = null,
        // Counts every take of the slot and never goes back, so a landing job or a check that read an earlier take of the same head cannot act on a later one.
        #[ORM\Column(options: ['default' => 0])]
        public int $turn = 0,
    ) {
    }
}
