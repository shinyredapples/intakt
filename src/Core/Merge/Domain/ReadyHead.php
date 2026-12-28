<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

// The holder keeps its row, so a replacement updates the same change.
#[ORM\Entity]
#[ORM\Table(name: 'landing_head')]
#[ORM\Index(name: 'landing_head_ready', columns: ['project', 'ready_at'])]
final readonly class ReadyHead
{
    // The hand-over the round was stored in, because the release before replaces a queued head after a rollback without touching the round, which then belongs to an earlier hand-over.
    #[ORM\Column(name: 'sent_by_round_ready_at', type: 'utc_datetime_immutable', nullable: true)]
    public ?DateTimeImmutable $sentByRoundReadyAt;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        public string $project,
        #[ORM\Id]
        #[ORM\Column(name: 'change_id', length: 255)]
        public string $change,
        #[ORM\Column(length: 64)]
        public string $head,
        #[ORM\Column(name: 'ready_at', type: 'utc_datetime_immutable')]
        public DateTimeImmutable $readyAt,
        // Null for a head a person handed over, because no review round sent it.
        #[ORM\Column(name: 'sent_by_round', length: 36, nullable: true)]
        public ?string $sentByRound = null,
    ) {
        $this->sentByRoundReadyAt = $readyAt;
    }
}
