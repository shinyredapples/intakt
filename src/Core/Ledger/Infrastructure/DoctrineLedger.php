<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Infrastructure;

use Closure;
use DateTimeZone;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\Exception\NotSupported;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\EntityManagerClosed;
use Doctrine\ORM\Query\ResultSetMappingBuilder;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\BoardLedger;
use Intakt\Core\Ledger\Contract\CurrentBuildStepRule;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerEventsAreAppendOnly;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Domain\CurrentBuildStep;
use Intakt\Core\Ledger\Domain\EventRecord;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Uid\UuidV7;

// The ledger owns the default entity manager: append flushes every pending change in it and a failed append's reset discards them, so a second entity needs its own manager or a flush of only the ledger record.
#[AsAlias(Ledger::class)]
final readonly class DoctrineLedger implements Ledger, BoardLedger
{
    // SQLite refuses an expression deeper than 1000, and each text adds one LIKE to the OR chain, so a long list is read in parts.
    private const int TEXTS_PER_QUERY = 200;

    private ?CurrentBuildSteps $currentSteps;

    // The rule is optional because a ledger built without it must act as a release before the table: it keeps nothing, and the board then reads every step stored after the mark, which is wider, never wrong.
    public function __construct(
        private ManagerRegistry $registry,
        private ClockInterface $clock,
        ?CurrentBuildStepRule $currentStep = null,
    ) {
        $this->currentSteps = $currentStep instanceof CurrentBuildStepRule ? new CurrentBuildSteps($currentStep) : null;
    }

    // Repeated here because PHP checks the attribute on the method that runs, not on the interface.
    #[NoDiscard('a failed append is only reported through the result')]
    public function append(LedgerEvent $event): AppendResult
    {
        $record = $this->recordOf($event);
        $manager = $this->registry->getManager();
        assert($manager instanceof EntityManagerInterface);

        try {
            // One transaction, so a build step is never stored without the step that shows its task.
            $manager->wrapInTransaction(function () use ($manager, $record): void {
                $manager->persist($record);
                $manager->flush();

                if ($this->currentSteps instanceof CurrentBuildSteps && LedgerEventKind::BuildStepEnded === $record->kind()) {
                    $this->currentSteps->keepAfter($manager->getConnection(), $record->position);
                }
            });
        } catch (Exception|EntityManagerClosed|LedgerEventsAreAppendOnly $failure) {
            // A failed flush closes the entity manager for every holder, and Doctrine refuses to reopen it, so the manager is reset.
            $this->registry->resetManager();

            // The failure may not be this event's, because the flush may also have written another holder's pending change.
            return AppendResult::failed('the event was not stored: '.$failure::class);
        }

        return AppendResult::appended($record->id());
    }

    public function readInOrder(): RecordedEvents
    {
        return $this->recordedEventsOf([]);
    }

    // One statement, so the rows come from one moment: every other row, and the step that shows each task; every step while one is stored after the mark (by a release without the table), because only then the kept steps may miss a task. Each part reaches its rows through the kind and position index, so old steps add no work; the rows are put in order here, because an ORDER BY makes SQLite scan the whole table to merge the parts in order.
    public function readForBoard(): RecordedEvents
    {
        $manager = $this->registry->getManager();
        assert($manager instanceof EntityManagerInterface);
        $mapping = new ResultSetMappingBuilder($manager);
        $mapping->addRootEntityFromClassMetadata(EventRecord::class, 'event');
        $shown = 'SELECT shown.position FROM ledger_current_build_step shown WHERE shown.task_key <> :mark AND shown.position IS NOT NULL';
        $mark = 'COALESCE((SELECT mark.position FROM ledger_current_build_step mark WHERE mark.task_key = :mark), 0)';
        $sql = 'SELECT '.$mapping->generateSelectClause().' FROM ('
            .'SELECT * FROM ledger_event WHERE kind < :step'
            .' UNION ALL SELECT * FROM ledger_event WHERE kind > :step'
            .' UNION ALL SELECT * FROM ledger_event WHERE kind = :step AND position IN ('.$shown.')'
            .' UNION ALL SELECT * FROM ledger_event WHERE kind = :step AND position NOT IN ('.$shown.')'
            .' AND EXISTS (SELECT 1 FROM ledger_event later WHERE later.kind = :step AND later.position > '.$mark.')'
            .') event';
        /** @var list<EventRecord> $records */
        $records = $manager->createNativeQuery($sql, $mapping)
            ->setParameters(['step' => LedgerEventKind::BuildStepEnded->value, 'mark' => CurrentBuildStep::MARK])
            ->getResult();
        usort($records, static fn (EventRecord $one, EventRecord $other): int => $one->position <=> $other->position);

        return $this->eventsOf($records);
    }

    public function readOfKind(LedgerEventKind $kind): RecordedEvents
    {
        return $this->recordedEventsOf(['kind' => $kind->value]);
    }

    // The index finds the rows, and the comparison here keeps only the exact subject, because a database collation may ignore case (MySQL's default does).
    public function readOfKindAbout(LedgerEventKind $kind, string $subject): RecordedEvents
    {
        return $this->eventsOf(array_filter($this->recordsOf(['kind' => $kind->value, 'subject' => $subject]), static fn (EventRecord $record): bool => $record->subject() === $subject));
    }

    // Compared by bytes in the query, because with one row fetched a newer row that a case-insensitive collation also matches would hide the real one; the plain comparisons keep the index usable.
    public function newestOfKindAbout(LedgerEventKind $kind, string $subject): ?RecordedEvent
    {
        $manager = $this->registry->getManager();
        assert($manager instanceof EntityManagerInterface);
        $platform = $manager->getConnection()->getDatabasePlatform();
        $mapping = new ResultSetMappingBuilder($manager);
        $mapping->addRootEntityFromClassMetadata(EventRecord::class, 'event');
        $sql = 'SELECT '.$mapping->generateSelectClause().' FROM ledger_event event'
            .' WHERE event.kind = :kind AND event.subject = :subject'
            .' AND '.$this->sameBytes('event.kind', ':kind', $platform).' AND '.$this->sameBytes('event.subject', ':subject', $platform)
            .' ORDER BY event.position DESC';

        $record = $manager->createNativeQuery($platform->modifyLimitQuery($sql, 1), $mapping)
            ->setParameters(['kind' => $kind->value, 'subject' => $subject])
            ->getOneOrNullResult();

        return $record instanceof EventRecord ? $this->eventOf($record) : null;
    }

    // An equality on the kind, because with an IN list the database sorts every matching row before the limit, while the kind and position index lets the query stop at its first row.
    public function newestOfKind(LedgerEventKind $kind): ?RecordedEvent
    {
        $manager = $this->registry->getManager();
        assert($manager instanceof EntityManagerInterface);
        $record = $manager->createQueryBuilder()->select('event')->from(EventRecord::class, 'event')
            ->where('event.kind = :kind')
            ->setParameter('kind', $kind->value)
            ->orderBy('event.position', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $record instanceof EventRecord ? $this->eventOf($record) : null;
    }

    public function readOfKindWithoutSubject(LedgerEventKind $kind): RecordedEvents
    {
        return $this->recordedEventsOf(['kind' => $kind->value, 'subject' => null]);
    }

    public function readMentioning(Mentions $texts): RecordedEvents
    {
        return $this->eventsMentioning($texts, static fn (QueryBuilder $query): QueryBuilder => $query);
    }

    public function readOfKindsMentioning(Mentions $texts, LedgerEventKind ...$kinds): RecordedEvents
    {
        if ([] === $kinds) {
            return new RecordedEvents([]);
        }

        // A caller that repeats a kind must not push the query past SQLite's parameter limit: at most one bound value per case.
        $values = array_values(array_unique(array_map(static fn (LedgerEventKind $kind): string => $kind->value, $kinds)));

        return $this->eventsMentioning($texts, static fn (QueryBuilder $query): QueryBuilder => $query->andWhere('event.kind IN (:kinds)')->setParameter('kinds', $values));
    }

    // Both mention reads share the chunking and the append order, so an event named in two chunks is kept once and the reads cannot drift apart.
    /**
     * @param Closure(QueryBuilder): QueryBuilder $narrowed
     */
    private function eventsMentioning(Mentions $texts, Closure $narrowed): RecordedEvents
    {
        $records = [];
        foreach (array_chunk([...$texts], self::TEXTS_PER_QUERY) as $chunk) {
            /** @var list<EventRecord> $found */
            $found = $narrowed($this->queryMentioningAnyOf($chunk))->getQuery()->getResult();

            foreach ($found as $record) {
                $records[$record->position] = $record;
            }
        }

        ksort($records);

        return $this->eventsOf($records);
    }

    /**
     * @param list<string> $texts
     */
    private function queryMentioningAnyOf(array $texts): QueryBuilder
    {
        $manager = $this->registry->getManager();
        assert($manager instanceof EntityManagerInterface);
        $query = $manager->createQueryBuilder()->select('event')->from(EventRecord::class, 'event');
        $mentions = [];

        foreach ($texts as $index => $text) {
            $mentions[] = "event.payload LIKE :text{$index} ESCAPE '!'";
            $query->setParameter('text'.$index, '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text).'%');
        }

        return $query->where($query->expr()->orX(...$mentions));
    }

    /**
     * @param array<string, string|null> $criteria
     */
    private function recordedEventsOf(array $criteria): RecordedEvents
    {
        return $this->eventsOf($this->recordsOf($criteria));
    }

    /**
     * @param array<string, string|null> $criteria
     *
     * @return list<EventRecord>
     */
    private function recordsOf(array $criteria): array
    {
        return $this->registry->getManager()->getRepository(EventRecord::class)->findBy($criteria, ['position' => 'ASC']);
    }

    /**
     * @param array<EventRecord> $records
     */
    private function eventsOf(array $records): RecordedEvents
    {
        return new RecordedEvents(array_values(array_filter(array_map($this->eventOf(...), array_values($records)))));
    }

    // Chosen by platform, because the supported engines have no common spelling of a byte comparison. MySQL converts both sides to utf8mb4 first, because a column may store another character set than the connection sends.
    private function sameBytes(string $column, string $parameter, AbstractPlatform $platform): string
    {
        return match (true) {
            $platform instanceof SQLitePlatform => $column.' COLLATE BINARY = '.$parameter,
            $platform instanceof PostgreSQLPlatform => $column.' COLLATE "C" = '.$parameter,
            $platform instanceof AbstractMySQLPlatform => 'CAST(CONVERT('.$column.' USING utf8mb4) AS BINARY) = CAST(CONVERT('.$parameter.' USING utf8mb4) AS BINARY)',
            default => throw NotSupported::new('newestOfKindAbout'),
        };
    }

    private function eventOf(EventRecord $record): ?RecordedEvent
    {
        $kind = $record->kind();
        if (!$kind instanceof LedgerEventKind) {
            return null;
        }

        return new RecordedEvent($record->id(), new LedgerEvent($kind, $record->payload(), $record->subject()), $record->recordedAt());
    }

    // The id takes its time from the same moment, so the id of an event carries when it was stored.
    private function recordOf(LedgerEvent $event): EventRecord
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

        return new EventRecord(new UuidV7(UuidV7::generate($now)), $event->kind->value, $event->payload, $now, $event->subject);
    }
}
