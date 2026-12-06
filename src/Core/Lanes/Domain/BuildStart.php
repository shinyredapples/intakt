<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

// One build started in the build lane, kept so each project's builds of the week can be counted against its weekly share.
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
        // Null on the starts the release before this column recorded, also after a rollback of the image, so a start naming no slot ends the urgent build mark written before it (BuildSlots::holdABuildPastTheReviewCap()).
        #[ORM\Column(type: Types::BIGINT, nullable: true)]
        public ?int $slot = null,
    ) {
    }
}
