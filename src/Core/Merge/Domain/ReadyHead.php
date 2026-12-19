<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

// One head ready to land per change, the holder's included, so a newer head of the change replaces the one it supersedes and the oldest ready head is read by its time.
#[ORM\Entity]
#[ORM\Table(name: 'landing_head')]
#[ORM\Index(name: 'landing_head_ready', columns: ['project', 'ready_at'])]
final readonly class ReadyHead
{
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
    ) {
    }
}
