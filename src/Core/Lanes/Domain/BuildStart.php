<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

// One row per start, never a time on the task's row, because a rework starts the same task again and each start uses the project's weekly share.
#[ORM\Entity]
#[ORM\Table(name: 'build_start')]
#[ORM\Index(name: 'build_start_started_at', columns: ['started_at'])]
final readonly class BuildStart
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        public Uuid $id,
        #[ORM\Column(length: 255)]
        public string $project,
        #[ORM\Column(name: 'started_at', type: 'utc_datetime_immutable')]
        public DateTimeImmutable $startedAt,
    ) {
    }
}
