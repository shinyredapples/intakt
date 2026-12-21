<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Watcher\Contract\GreenHead;
use Intakt\Core\Watcher\Contract\GreenHeads;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\Domain\StartedRound;

// One query for the listing and the round of the same head, so a round started between two reads cannot pair a head with the round of another.
final readonly class StoredGreenHeads implements GreenHeads
{
    public function __construct(
        private EntityManagerInterface $entities,
    ) {
    }

    public function since(DateTimeImmutable $moment): array
    {
        $query = sprintf(
            'SELECT s.project AS project, s.change AS change, s.head AS head, s.greenSince AS greenSince, r.roundId AS roundId FROM %s s LEFT JOIN %s r WITH r.project = s.project AND r.change = s.change AND r.head = s.head AND r.stale = false WHERE s.greenSince IS NOT NULL AND s.greenSince <= :moment ORDER BY s.project ASC, s.change ASC',
            SeenChange::class,
            StartedRound::class,
        );
        /** @var list<array{project: string, change: string, head: string, greenSince: string, roundId: ?string}> $rows */
        $rows = $this->entities->createQuery($query)->setParameter('moment', HeadCiObservations::textOf($moment))->getArrayResult();
        $heads = [];

        foreach ($rows as $row) {
            $since = DateTimeImmutable::createFromFormat(HeadCiObservations::MOMENT, $row['greenSince'], new DateTimeZone('UTC'));

            if (false !== $since) {
                $heads[] = new GreenHead($row['project'], $row['change'], $row['head'], $since, $row['roundId']);
            }
        }

        return $heads;
    }
}
