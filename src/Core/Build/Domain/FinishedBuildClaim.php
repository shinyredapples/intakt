<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

// In the database and not a cache pool, because a deploy or cache:clear empties the pools, and a copy of the message handed out after that would build the task again. Written with one insert on the connection, so the row stays out of the entity manager.
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
final readonly class FinishedBuildClaim
{
    public const string TABLE = 'build_finished_claim';

    public function __construct(
        // A digest of project, issue, slot and claim time, because a collation that ignores case would let two projects' claims meet in a key of their names.
        #[ORM\Id]
        #[ORM\Column(length: 64)]
        private string $claim,
        #[ORM\Column(name: 'finished_at', type: 'utc_datetime_immutable')]
        private DateTimeImmutable $finishedAt,
    ) {
    }

    /**
     * @return array{claim: string, finished_at: DateTimeImmutable}
     */
    public function row(): array
    {
        return ['claim' => $this->claim, 'finished_at' => $this->finishedAt];
    }

    /**
     * @return array{finished_at: string}
     */
    public static function rowTypes(): array
    {
        return ['finished_at' => 'utc_datetime_immutable'];
    }
}
