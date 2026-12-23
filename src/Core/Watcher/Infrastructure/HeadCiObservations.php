<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\SeenChange;
use Symfony\Component\Clock\ClockInterface;

// Plain guarded statements on the head read, never a flush, because a push after the CI read replaces the head and its row must not turn green for the old commit, and a refused flush would close the entity manager for the heads after it.
final readonly class HeadCiObservations
{
    // Text rather than a datetime column, as the listing's own moment, so the sub-second order of two observations is kept.
    public const string MOMENT = 'Y-m-d H:i:s.u';

    public function __construct(
        private EntityManagerInterface $entities,
        private ClockInterface $clock,
    ) {
    }

    public static function textOf(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format(self::MOMENT);
    }

    /**
     * @throws Exception
     */
    public function observe(string $project, HeadDecision $decision): void
    {
        match ($decision->admission) {
            HeadAdmission::Green => $this->green($project, $decision),
            // A red run, a pending rerun and a cancelled run end the green interval, because a rerun can turn the same head green again later.
            HeadAdmission::Pending, HeadAdmission::Red, HeadAdmission::CiCancelled => $this->notGreen($project, $decision),
            HeadAdmission::FailedBoot => null,
        };
    }

    /**
     * @throws Exception
     */
    private function green(string $project, HeadDecision $decision): void
    {
        // Kept from the first green read of this very head, because the wait is counted from then, and the release before replaces a head without clearing the moment.
        // The moment is set before its head, because MySQL evaluates the assignments left to right and must still compare the stored head.
        $this->write('UPDATE watcher_seen_change SET green_since = COALESCE(CASE WHEN green_head = head THEN green_since END, ?), green_head = head WHERE project = ? AND change_ref = ? AND head = ?', [self::textOf($this->clock->now()), ...$this->keyOf($project, $decision)]);
        $this->detached($project, $decision);
    }

    /**
     * @throws Exception
     */
    private function notGreen(string $project, HeadDecision $decision): void
    {
        $this->write('UPDATE watcher_seen_change SET green_since = NULL WHERE project = ? AND change_ref = ? AND head = ?', $this->keyOf($project, $decision));
        $this->detached($project, $decision);
    }

    /**
     * @return list<string>
     */
    private function keyOf(string $project, HeadDecision $decision): array
    {
        return [$project, $decision->change->id->value, $decision->change->head->hash];
    }

    /**
     * @param list<string> $values
     *
     * @throws Exception
     */
    private function write(string $statement, array $values): void
    {
        $this->entities->getConnection()->executeStatement($statement, $values);
    }

    // Detached, because a loaded row would keep the old moment and a later flush of this entity manager could write it back over the new one.
    private function detached(string $project, HeadDecision $decision): void
    {
        $seen = $this->entities->getUnitOfWork()->tryGetById(['project' => $project, 'change' => $decision->change->id->value], SeenChange::class);

        if ($seen instanceof SeenChange) {
            $this->entities->detach($seen);
        }
    }
}
