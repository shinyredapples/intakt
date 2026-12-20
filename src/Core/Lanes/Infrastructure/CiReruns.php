<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Domain\CiRerun;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;

// Keyed by the head's project, change and commit, so the claim is one insert the database refuses a second time, whichever turn or worker tries it.
final readonly class CiReruns
{
    public function __construct(
        private EntityManagerInterface $manager,
    ) {
    }

    public function of(ReviewLaneHead $head): ?CiRerun
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT runs, claimed_at, requested_at FROM review_lane_ci_rerun WHERE project = ? AND change_id = ? AND head = ?',
            [$head->project, $head->change, $head->head],
        );

        return false === $row ? null : $this->rerunOf($head, $row);
    }

    // False when the head's rerun was claimed already, by this turn's competitor or long ago, because the primary key refuses a second claim of the same head.
    public function claim(CiRerun $rerun): bool
    {
        try {
            $this->connection()->insert(
                'review_lane_ci_rerun',
                ['project' => $rerun->project, 'change_id' => $rerun->change, 'head' => $rerun->head, 'runs' => $rerun->runs, 'claimed_at' => $rerun->claimedAt, 'requested_at' => null],
                ['runs' => Types::JSON, 'claimed_at' => ReviewLaneHeads::UTC_INSTANT, 'requested_at' => ReviewLaneHeads::UTC_INSTANT],
            );
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    // In one transaction with the head's restarted wait, so a worker that stops between the two writes leaves neither: the claim then stays unconfirmed and the head goes back, instead of waiting on a confirmed rerun from its first pending read.
    /**
     * @param Closure(): void $restartPending
     */
    public function recordRequested(ReviewLaneHead $head, DateTimeImmutable $at, Closure $restartPending): void
    {
        $this->connection()->transactional(static function (Connection $connection) use ($head, $at, $restartPending): void {
            $connection->executeStatement(
                'UPDATE review_lane_ci_rerun SET requested_at = ? WHERE project = ? AND change_id = ? AND head = ?',
                [$at, $head->project, $head->change, $head->head],
                [ReviewLaneHeads::UTC_INSTANT],
            );
            $restartPending();
        });
    }

    private function connection(): Connection
    {
        return $this->manager->getConnection();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rerunOf(ReviewLaneHead $head, array $row): CiRerun
    {
        $connection = $this->connection();
        $runs = $connection->convertToPHPValue($row['runs'], Types::JSON);
        $claimedAt = $connection->convertToPHPValue($row['claimed_at'], ReviewLaneHeads::UTC_INSTANT);
        $requestedAt = $connection->convertToPHPValue($row['requested_at'], ReviewLaneHeads::UTC_INSTANT);
        assert($claimedAt instanceof DateTimeImmutable && (null === $requestedAt || $requestedAt instanceof DateTimeImmutable));

        return new CiRerun($head->project, $head->change, $head->head, $this->runsIn($runs), $claimedAt, $requestedAt);
    }

    // Only well-formed entries count, so a row this release did not write can only make the head go back, never wait.
    /**
     * @return list<array{id: string, attempt: int}>
     */
    private function runsIn(mixed $runs): array
    {
        $read = [];
        foreach (is_array($runs) ? $runs : [] as $run) {
            if (is_array($run) && is_string($run['id'] ?? null) && is_int($run['attempt'] ?? null)) {
                $read[] = ['id' => $run['id'], 'attempt' => $run['attempt']];
            }
        }

        return $read;
    }
}
