<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Infrastructure;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\Exception\NotSupported;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\EntityManagerClosed;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\Query\ResultSetMappingBuilder;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerEventsAreAppendOnly;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Contract\Subjects;
use Intakt\Core\Ledger\Domain\EventRecord;
use Intakt\Core\Platform\Contract\RefusedCommit;
use NoDiscard;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Throwable;

// The ledger owns the default entity manager: append flushes every pending change in it and a failed append's reset discards them, so a second entity needs its own manager or a flush of only the ledger record.
#[AsAlias(Ledger::class)]
final readonly class DoctrineLedger implements Ledger
{
    private const string EVENT_COLUMNS = 'SELECT id, kind, payload, recorded_at, subject FROM ledger_event ';

    // SQLite refuses an expression deeper than 1000, and each text adds one LIKE to the OR chain, so a long list is read in parts.
    private const int TEXTS_PER_QUERY = 200;

    public function __construct(
        private ManagerRegistry $registry,
        private ClockInterface $clock,
    ) {
    }

    // Repeated here because PHP checks the attribute on the method that runs, not on the interface.
    #[NoDiscard('a failed append is only reported through the result')]
    public function append(LedgerEvent $event): AppendResult
    {
        $record = $this->recordOf($event);
        $manager = $this->manager();
        $connection = $manager->getConnection();
        $outer = $connection->getTransactionNestingLevel();

        try {
            $manager->persist($record);
            $manager->flush();
            $this->released([$record]);
            // OptimisticLockException too, because the ORM throws it for a refused commit, with the database's own failure as its previous one.
        } catch (Exception|OptimisticLockException|EntityManagerClosed|LedgerEventsAreAppendOnly $failure) {
            RefusedCommit::rollBackWhatItLeftOpen($connection, $outer);
            // A failed flush closes the entity manager for every holder, and Doctrine refuses to reopen it, so the manager is reset.
            $this->registry->resetManager();

            // The failure may not be this event's, because the flush may also have written another holder's pending change.
            $cause = $failure instanceof OptimisticLockException ? $failure->getPrevious() ?? $failure : $failure;
            $reason = 'the event was not stored: '.$cause::class;

            return $cause instanceof RetryableException ? AppendResult::lockedOut($reason) : AppendResult::failed($reason);
        }

        return AppendResult::appended($record->id());
    }

    public function readInOrder(): RecordedEvents
    {
        return $this->readRows($this->manager()->getConnection()->executeQuery(self::EVENT_COLUMNS.'ORDER BY position'));
    }

    public function readOfKind(LedgerEventKind $kind): RecordedEvents
    {
        return $this->readOfKinds($kind);
    }

    public function readOfKinds(LedgerEventKind ...$kinds): RecordedEvents
    {
        return $this->ofKinds($kinds, fn (array $values): RecordedEvents => $this->readRows($this->manager()->getConnection()->executeQuery(
            self::EVENT_COLUMNS.'WHERE kind IN (?) ORDER BY position',
            [$values],
            [ArrayParameterType::STRING],
        )));
    }

    // Each branch names kind, subject and place, so the subject index seeks the asked subjects instead of walking other rounds' rows (#4859); an unknown id compares with null and reads nothing.
    public function readOfKindsFrom(Uuid $first, Subjects $subjects, LedgerEventKind ...$kinds): RecordedEvents
    {
        $about = array_values(array_unique([...$subjects]));

        return $this->ofKinds($kinds, fn (array $values): RecordedEvents => $this->readRows($this->recordsFrom($first, $about, $values), $about));
    }

    // Released like every read (released()), which here also keeps pages from adding up to the whole kind in the entity manager.
    public function readOfKindAfter(LedgerEventKind $kind, ?Uuid $after, int $limit): RecordedEvents
    {
        $manager = $this->registry->getManager();
        assert($manager instanceof EntityManagerInterface);
        $query = $manager->createQueryBuilder()->select('event')->from(EventRecord::class, 'event')
            ->where('event.kind = :kind')
            ->setParameter('kind', $kind->value)
            ->orderBy('event.position', 'ASC')
            ->setMaxResults($limit);

        if ($after instanceof Uuid) {
            $query->andWhere('event.position > (SELECT bound.position FROM '.EventRecord::class.' bound WHERE bound.id = :after)')->setParameter('after', $after, UuidType::NAME);
        }

        return $this->eventsOf($this->loaded(static fn (): mixed => $query->getQuery()->getResult()));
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

        $query = $manager->createNativeQuery($platform->modifyLimitQuery($sql, 1), $mapping)
            ->setParameters(['kind' => $kind->value, 'subject' => $subject]);

        return $this->newestOf($this->loaded(static fn (): mixed => $query->getOneOrNullResult()));
    }

    // An equality on the kind, because with an IN list the database sorts every matching row before the limit, while the kind and position index lets the query stop at its first row.
    public function newestOfKind(LedgerEventKind $kind): ?RecordedEvent
    {
        $manager = $this->registry->getManager();
        assert($manager instanceof EntityManagerInterface);
        $query = $manager->createQueryBuilder()->select('event')->from(EventRecord::class, 'event')
            ->where('event.kind = :kind')
            ->setParameter('kind', $kind->value)
            ->orderBy('event.position', 'DESC')
            ->setMaxResults(1)
            ->getQuery();

        return $this->newestOf($this->loaded(static fn (): mixed => $query->getOneOrNullResult()));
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
        return $this->ofKinds($kinds, fn (array $values): RecordedEvents => $this->eventsMentioning($texts, static fn (QueryBuilder $query): QueryBuilder => $query->andWhere('event.kind IN (:kinds)')->setParameter('kinds', $values)));
    }

    // Bulk reads return immutable values directly because tracking and detaching every ledger row dominates a board read.
    /**
     * @param list<string>|null $about
     */
    private function readRows(Result $rows, ?array $about = null): RecordedEvents
    {
        $connection = $this->manager()->getConnection();
        $events = [];

        try {
            /** @var array{string, string, string, string, ?string} $row */
            foreach ($rows->iterateNumeric() as $row) {
                [$id, $name, $payload, $at, $subject] = $row;
                $kind = LedgerEventKind::tryFrom($name);
                // The database collation may ignore case, so check the exact subject here too.
                if (null === $kind || (null !== $about && null !== $subject && !in_array($subject, $about, true))) {
                    continue;
                }

                $uuid = $connection->convertToPHPValue($id, UuidType::NAME);
                $moment = $connection->convertToPHPValue($at, 'utc_datetime_immutable');
                assert($uuid instanceof Uuid && $moment instanceof DateTimeImmutable);
                $events[] = new RecordedEvent($uuid, new LedgerEvent($kind, $payload, $subject), $moment);
            }
        } finally {
            $rows->free();
        }

        return new RecordedEvents($events);
    }

    // Each kind bound once, so a caller that repeats a kind cannot push a query past SQLite's parameter limit, and no kind reads nothing, because an empty IN list is not valid SQL.
    /**
     * @param array<LedgerEventKind>                $kinds
     * @param Closure(list<string>): RecordedEvents $read
     */
    private function ofKinds(array $kinds, Closure $read): RecordedEvents
    {
        $values = array_values(array_unique(array_map(static fn (LedgerEventKind $kind): string => $kind->value, $kinds)));

        return [] === $values ? new RecordedEvents([]) : $read($values);
    }

    /**
     * @param list<string> $about
     * @param list<string> $kinds
     */
    private function recordsFrom(Uuid $first, array $about, array $kinds): Result
    {
        $branch = static fn (string $subject): string => '(kind IN (:kinds) AND '.$subject.' AND position >= (SELECT position FROM ledger_event WHERE id = :first))';
        $where = $branch('subject IS NULL');
        $parameters = ['kinds' => $kinds, 'first' => $first];
        $types = ['kinds' => ArrayParameterType::STRING, 'first' => UuidType::NAME];

        if ([] !== $about) {
            $where .= ' OR '.$branch('subject IN (:subjects)');
            $parameters['subjects'] = $about;
            $types['subjects'] = ArrayParameterType::STRING;
        }

        return $this->manager()->getConnection()->executeQuery(self::EVENT_COLUMNS.'WHERE '.$where.' ORDER BY position', $parameters, $types);
    }

    // Both mention reads share the chunking and the append order, so an event named in two chunks is kept once and the reads cannot drift apart.
    /**
     * @param Closure(QueryBuilder): QueryBuilder $narrowed
     */
    private function eventsMentioning(Mentions $texts, Closure $narrowed): RecordedEvents
    {
        $records = [];
        foreach (array_chunk([...$texts], self::TEXTS_PER_QUERY) as $chunk) {
            $query = $narrowed($this->queryMentioningAnyOf($chunk))->getQuery();

            foreach ($this->loaded(static fn (): mixed => $query->getResult()) as $record) {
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
     * @param array<string, string|list<string>|null> $criteria
     */
    private function recordedEventsOf(array $criteria): RecordedEvents
    {
        return $this->eventsOf($this->recordsOf($criteria));
    }

    /**
     * @param array<string, string|list<string>|null> $criteria
     *
     * @return list<EventRecord>
     */
    private function recordsOf(array $criteria): array
    {
        $repository = $this->registry->getManager()->getRepository(EventRecord::class);

        return $this->loaded(static fn (): mixed => $repository->findBy($criteria, ['position' => 'ASC']));
    }

    // A read that fails while hydrating may already have put earlier rows in the identity map, so those are released before the failure goes on; records managed before the read stay as they were. The read returns a list of records, one record or null.
    /**
     * @param Closure(): mixed $read
     *
     * @return list<EventRecord>
     */
    private function loaded(Closure $read): array
    {
        $unitOfWork = $this->manager()->getUnitOfWork();
        $before = $this->managedRecords($unitOfWork);

        try {
            $found = $read();
            // Boundary: the identity map after any failed read, because a record a failed read left managed collides with the next append (#5356); the failure is rethrown unchanged.
        } catch (Throwable $failure) {
            $this->released(array_diff_key($this->managedRecords($unitOfWork), $before));

            throw $failure;
        }

        return $this->released(array_filter(is_array($found) ? $found : [$found], static fn (mixed $record): bool => $record instanceof EventRecord));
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

    /**
     * @param list<EventRecord> $records
     */
    private function newestOf(array $records): ?RecordedEvent
    {
        return [] === $records ? null : $this->eventOf($records[0]);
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

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManager();
        assert($manager instanceof EntityManagerInterface);

        return $manager;
    }

    /**
     * @return array<int, EventRecord>
     */
    private function managedRecords(UnitOfWork $unitOfWork): array
    {
        $records = [];
        foreach ($unitOfWork->getIdentityMap()[EventRecord::class] ?? [] as $record) {
            if ($record instanceof EventRecord) {
                $records[spl_object_id($record)] = $record;
            }
        }

        return $records;
    }

    // The position is the record's identity, and a rolled-back transaction or savepoint frees it for SQLite to give the next row, so a record left in the identity map would collide with that row's flush. One with a scheduled update or removal stays, so the next flush still refuses it.
    /**
     * @param array<EventRecord> $records
     *
     * @return list<EventRecord>
     */
    private function released(array $records): array
    {
        $manager = $this->manager();
        $unitOfWork = $manager->getUnitOfWork();

        foreach ($records as $record) {
            if (!$unitOfWork->isScheduledForUpdate($record) && !$unitOfWork->isScheduledForDelete($record)) {
                $manager->detach($record);
            }
        }

        return array_values($records);
    }
}
