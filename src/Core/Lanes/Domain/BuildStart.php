<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

// One row per build a slot started, written in the claim's transaction, so a claim rolled back counts no start against the project's weekly share.
#[ORM\Entity]
#[ORM\Table(name: 'build_start')]
#[ORM\Index(name: 'build_start_started_at', columns: ['started_at'])]
final readonly class BuildStart
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        private Uuid $id,
        #[ORM\Column(length: 255)]
        private string $project,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private DateTimeImmutable $startedAt,
    ) {
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function project(): string
    {
        return $this->project;
    }

    public function startedAt(): DateTimeImmutable
    {
        return $this->startedAt;
    }
}
