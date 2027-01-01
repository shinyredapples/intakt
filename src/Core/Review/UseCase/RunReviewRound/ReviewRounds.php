<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Intakt\Core\Platform\Contract\SqliteWriteLock;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\HeadVerdict;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PublishReviewCyclesHandOver;
use Intakt\Core\Review\Contract\PublishSizeHandOver;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\RoundNotNext;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Domain\ChangeRound;
use Intakt\Core\Review\Domain\KeptPublication;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReplayProject;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\Domain\TrackedFinding;
use Intakt\Core\Review\UseCase\ReadVerdicts\RoundNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Throwable;

// The stored rounds: opened with their reviewers, and completed by whichever reviewer finishes last, because an earlier finisher finds the guard closed and a message delivered twice finds the round complete.
final readonly class ReviewRounds
{
    // Three, because each retry follows a commit of another round of the change, and more rounds than that rarely start at once.
    private const int ATTEMPTS = 3;
    // Named as keptPublicationOf() reads them, so every column read of a publication selects all it needs.
    private const string PUBLICATION_COLUMNS = 'r.publication.status AS published, r.publication.statusAt AS publishedStatusAt, r.publication.at AS publishedAt, r.publication.ownerFindings AS ownerFindings, r.publication.ownerFindingsAt AS ownerFindingsAt';

    public function __construct(
        private EntityManagerInterface $entities,
        private ClockInterface $clock,
        private StoredFindings $findings,
        private RoundLedger $ledger,
    ) {
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    public function inOneTransaction(Closure $work): mixed
    {
        return $this->attempt($work, self::ATTEMPTS);
    }

    public function open(RunReviewRound $command): ReviewRound
    {
        // Built only to refuse a path that is no directory, because a round stored for one could never be reviewed.
        $subject = $command->target->subject;
        new Checkout($subject->checkoutRoot);

        // Refused because verdicts recorded under another task or panel would read as current for a question the reviewers were never asked.
        if (!$command->target->identity->terms->describes($subject->task, $command->panel)) {
            throw IdentityNotOfRound::forTaskOrPanel();
        }

        $opened = $this->findings->openRound($subject->project, $command->round->change);
        $this->refuseAnotherNumber($command, $opened);
        $round = new ReviewRound($this->newId(), $command->target, $opened);
        $this->markAsReplayWhenItsProjectIs($round);
        // Armed with the round, so a restart that loses its queue entries finds the first deadline stored.
        $round->armPublicationRetry($this->clock->now());
        $this->addThePanelInIdOrder($round, $command->panel);

        $this->entities->persist($round);
        $this->entities->flush();

        return $round;
    }

    public function completeWhenEveryReviewerIsIn(Uuid $roundId): void
    {
        $this->withLockedRound($roundId, $this->completeAndRecordWhoReportedWhat(...));
    }

    // Public because the recovery completes a round inside its own claim, under the row lock it already holds.
    public function completeLocked(ReviewRound $round): void
    {
        $this->completeAndRecordWhoReportedWhat($round);
    }

    public function stored(string $roundId): ReviewRound
    {
        if (!Uuid::isValid($roundId)) {
            throw RoundNotFound::for($roundId);
        }

        // Cleared because a worker keeps its entity manager between messages, and the verdicts other workers stored since are the truth.
        $this->entities->clear();

        return $this->entities->find(ReviewRound::class, Uuid::fromString($roundId)) ?? throw RoundNotFound::for($roundId);
    }

    // Read as a column without clearing, because a reviewer's handler asks for it through the board while it still holds its round, and a clear would detach that round.
    public function replayMarkOf(string $roundId): ReplayMark
    {
        if (!Uuid::isValid($roundId)) {
            throw RoundNotFound::for($roundId);
        }

        /** @var list<array{replay: bool}> $rows */
        $rows = $this->entities->createQuery(sprintf('SELECT r.replay FROM %s r WHERE r.id = :id', ReviewRound::class))
            ->setParameter('id', Uuid::fromString($roundId), UuidType::NAME)
            ->getArrayResult();

        return match ($rows[0]['replay'] ?? null) {
            null => throw RoundNotFound::for($roundId),
            true => ReplayMark::Replay,
            false => ReplayMark::Live,
        };
    }

    // A forge status belongs to a commit, so only a later round that reviewed the same head speaks for it; a round of another head of the change leaves this head's status to this round. Compared as stored, because a round stores its address canonically (StoredFindings::openRound()), and an old spelling that migration Version20261122100000 left apart keeps its own numbering, which another sequence's numbers would not order.
    public function judgedAfter(ReviewRound $round): bool
    {
        /** @var list<ReviewRound> $later */
        $later = $this->entities->createQuery(sprintf('SELECT r FROM %s r WHERE r.subject.project = :project AND r.change.change = :change AND r.change.number > :number AND r.state = :judged', ReviewRound::class))
            ->setParameter('project', $round->project())
            ->setParameter('change', $round->change())
            ->setParameter('number', $round->number())
            ->setParameter('judged', RoundState::Judged->value)
            ->getResult();

        $head = $round->identity()->commits->head;

        return array_any($later, static fn (ReviewRound $other): bool => $other->identity()->commits->head->hash === $head->hash)
            || $this->canonicalRoundJudgedAt($round, $head->hash);
    }

    // In canonical form, because the watcher names the pull request as the forge lists it and a round stores it canonically (StoredFindings::openRound()). By round number as judgedAfter() orders them, not by id, because an id follows a clock that can go back and would pick a round the publication then drops as superseded.
    public function latestJudgedAt(string $project, string $change, string $head): ?ReviewRound
    {
        /** @var list<ReviewRound> $rounds */
        $rounds = $this->entities->createQuery(sprintf('SELECT r FROM %s r WHERE r.subject.project = :project AND r.change.change = :change AND r.state = :judged ORDER BY r.change.number DESC', ReviewRound::class))
            ->setParameter('project', $project)
            ->setParameter('change', ChangeAddress::canonical($change))
            ->setParameter('judged', RoundState::Judged->value)
            ->getResult();

        return array_find($rounds, static fn (ReviewRound $round): bool => $round->identity()->commits->head->hash === $head)
            ?? $this->judgedUnderAnOldSpelling($project, $change, $head);
    }

    // Newest first: the canonical sequence by number, then the rounds migration Version20261122100000 left under another spelling, which predate it and among which the highest number decides, as judgedUnderAnOldSpelling() orders them. Matched by the canonical form, because the caller may name the change as the forge lists it.
    /**
     * @return list<ReviewRound>
     */
    public function ofEverySpelling(string $project, string $change): array
    {
        // Refreshed, because a worker keeps its entity manager between messages, and a round it loaded earlier would hide the state and the publication other workers committed since.
        /** @var list<ReviewRound> $rounds */
        $rounds = $this->spellingsQuery('r', $project, $change)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return SpellingsOfChange::newestFirst($rounds, static fn (ReviewRound $round): string => $round->change(), $change);
    }

    // Across every spelling of the change, because a round left under an old spelling still published a verdict on the head.
    public function publishedSince(PublishReviewCyclesHandOver|PublishSizeHandOver $handOver, DateTimeImmutable $since): bool
    {
        return array_any($this->ofEverySpelling($handOver->project, $handOver->change), static fn (ReviewRound $round): bool => $round->headHash() === $handOver->head && ($round->publishedAt() ?? $since) > $since);
    }

    // Read publication columns once because the board places every card in the same snapshot.
    /**
     * @return array<string, array<string, array{id: Uuid, state: RoundState, published: ?HeadStatus, ownerFindings: ?OwnerFindings, ownerFindingsLeftOpen: bool}>>
     */
    public function latestPublications(): array
    {
        /** @var list<array{project: string, id: Uuid, change: string, state: RoundState, published: ?HeadStatus, publishedStatusAt: ?DateTimeImmutable, publishedAt: ?DateTimeImmutable, ownerFindings: ?OwnerFindings, ownerFindingsAt: ?DateTimeImmutable}> $rows */
        $rows = $this->entities->createQuery('SELECT r.subject.project AS project, r.id AS id, r.change.change AS change, r.state AS state, '.self::PUBLICATION_COLUMNS.' FROM '.ReviewRound::class.' r ORDER BY r.change.number DESC')->getArrayResult();

        return SpellingsOfChange::byProject($rows, fn (array $ordered): array => $this->publicationIn($ordered, $ordered[0]));
    }

    // The latest round of ofEverySpelling() as columns, because the board asks it for every card and must not load each round's diff; read from the database, so it sees what other workers committed.
    /**
     * @return array{id: Uuid, state: RoundState, published: ?HeadStatus, ownerFindings: ?OwnerFindings, ownerFindingsLeftOpen: bool}|null
     */
    public function latestPublicationOf(string $project, string $change): ?array
    {
        /** @var list<array{id: Uuid, change: string, state: RoundState, published: ?HeadStatus, publishedStatusAt: ?DateTimeImmutable, publishedAt: ?DateTimeImmutable, ownerFindings: ?OwnerFindings, ownerFindingsAt: ?DateTimeImmutable}> $rows */
        $rows = $this->spellingsQuery('r.id AS id, r.change.change AS change, r.state AS state, '.self::PUBLICATION_COLUMNS, $project, $change)->getArrayResult();
        $ofChange = SpellingsOfChange::newestFirst($rows, static fn (array $row): string => $row['change'], $change);
        $latest = array_first($ofChange);

        return null === $latest ? null : $this->publicationIn($ofChange, $latest);
    }

    // The newest judged round of the head, shaped as latestPublicationOf() shapes the latest one, with every unjudged round of the change after it, because such a round speaks for the head only once none of those can still be judged.
    /**
     * @return array{id: Uuid, state: RoundState, published: ?HeadStatus, ownerFindings: ?OwnerFindings, ownerFindingsLeftOpen: bool, unjudgedAfter: list<array{id: Uuid, state: RoundState, publishedAt: ?DateTimeImmutable}>}|null
     */
    public function judgedPublicationAt(string $project, string $change, CommitId $head): ?array
    {
        /** @var list<array{id: Uuid, change: string, identity: string, state: RoundState, published: ?HeadStatus, publishedStatusAt: ?DateTimeImmutable, publishedAt: ?DateTimeImmutable, ownerFindings: ?OwnerFindings, ownerFindingsAt: ?DateTimeImmutable}> $rows */
        $rows = $this->spellingsQuery('r.id AS id, r.change.change AS change, r.identity AS identity, r.state AS state, '.self::PUBLICATION_COLUMNS, $project, $change)->getArrayResult();
        $ofChange = SpellingsOfChange::newestFirst($rows, static fn (array $row): string => $row['change'], $change);
        $position = array_find_key($ofChange, static fn (array $row): bool => RoundState::Judged === $row['state'] && VerdictIdentity::headHashOfRecorded($row['identity']) === $head->hash);

        if (null === $position) {
            return null;
        }

        $unjudged = array_filter(array_slice($ofChange, 0, $position), static fn (array $row): bool => RoundState::Judged !== $row['state']);

        return [...$this->publicationIn($ofChange, $ofChange[$position]), 'unjudgedAfter' => array_values(array_map(static fn (array $row): array => ['id' => $row['id'], 'state' => $row['state'], 'publishedAt' => $row['publishedAt']], $unjudged))];
    }

    // The newest published round of the head in ofEverySpelling()'s order, as columns, because the status asks for every overdue green head and must not load each round's diff; read from the database, so it sees what other workers committed.
    public function verdictAt(string $project, string $change, CommitId $head): HeadVerdict
    {
        /** @var list<array{change: string, identity: string, stale: bool, published: ?HeadStatus, publishedStatusAt: ?DateTimeImmutable, publishedAt: ?DateTimeImmutable, ownerFindings: ?OwnerFindings, ownerFindingsAt: ?DateTimeImmutable}> $rows */
        $rows = $this->spellingsQuery('r.change.change AS change, r.identity AS identity, r.verdictsStale AS stale, '.self::PUBLICATION_COLUMNS, $project, $change)->getArrayResult();
        $ofChange = SpellingsOfChange::newestFirst($rows, static fn (array $row): string => $row['change'], $change);
        // Stops at the first match, because an older identity with an invalid commit fails to decode and must not hide the answer a newer round gives.
        $published = array_find($ofChange, static fn (array $row): bool => VerdictIdentity::headHashOfRecorded($row['identity']) === $head->hash && $row['publishedAt'] instanceof DateTimeImmutable);

        if (null === $published) {
            return HeadVerdict::unpublished();
        }

        $status = $this->keptPublicationOf($published)->status();

        // By the mark alone, because it is never taken back and every later publication of the round is the withdrawal, so a verdict the forge still shows from before the mark no longer counts either.
        return $published['stale'] ? HeadVerdict::withdrawn($status) : HeadVerdict::published($status);
    }

    // Compared as stored, as judgedAfter() compares them, so the rounds come as one numbered sequence.
    /**
     * @return list<ReviewRound>
     */
    public function ofChange(ReviewRound $round): array
    {
        return $this->storedAs($round->project(), $round->change());
    }

    // Every later round of the change on the round's head, because a re-review of a rejected escalation is a round no watcher started, and its approval must fall with the head's. A round left under an old spelling by migration Version20261122100000 also counts every round of the canonical sequence on its head, because new rounds, re-reviews included, are stored canonically and come after it.
    /**
     * @return list<Uuid>
     */
    public function laterOnItsHead(ReviewRound $round): array
    {
        return array_values(array_unique(array_map(static fn (ReviewRound $other): Uuid => $other->id(), $this->laterRoundsOnItsHead($round))));
    }

    // Under the round's row lock, because a stale mark or a judging delivered again writes the same row meanwhile; the owner findings' ledger line in the same transaction, so no approval is read against a publication that rolled back.
    public function recordPublication(ReviewRound $round, HeadStatus $status, OwnerFindings $ownerFindings): void
    {
        $this->withLockedRound($round->id(), function (ReviewRound $locked) use ($status, $ownerFindings): void {
            $before = $locked->publishedOwnerFindings();
            $locked->recordPublication($this->clock->now(), $status, $ownerFindings);
            $this->ledger->ownerFindingsPublished($locked, $before);
        });
    }

    // The first pause again and not the growing ones of a failed publication, because CI, a review or main may make the head ready at any time and the owner's answer waits on it.
    public function lookAgainSoon(ReviewRound $round): void
    {
        $this->withLockedRound($round->id(), fn (ReviewRound $locked) => $locked->armPublicationRetry($this->clock->now()));
    }

    // At the next watcher pass and not after the pause of the look before, because a verdict's request recorded since makes the published words untrue.
    public function lookAtOnce(ReviewRound $round): void
    {
        $this->withLockedRound($round->id(), fn (ReviewRound $locked) => $locked->bringPublicationRetryForward($this->clock->now()));
    }

    // Stored and not worked out at each watcher pass, because whether the head needs the owner costs a read of its changes.
    public function lookNoMore(ReviewRound $round): void
    {
        $this->withLockedRound($round->id(), static fn (ReviewRound $locked) => $locked->endPublicationRetries());
    }

    // Narrowed by the columns only, because the marker that tells a kept status is checked on the loaded round (ReviewRound::publishedBeforeOwnerFindingsWereKept()).
    /**
     * @return list<Uuid>
     */
    public function idsPublishedBeforeOwnerFindingsWereKept(): array
    {
        /** @var list<array{id: Uuid}> $rows */
        $rows = $this->entities->createQuery(sprintf('SELECT r.id AS id FROM %s r WHERE r.publication.at IS NOT NULL AND r.publication.status IS NOT NULL AND r.publication.ownerFindings IS NULL AND r.publication.ownerFindingsAt IS NULL ORDER BY r.id', ReviewRound::class))
            ->getArrayResult();

        return array_column($rows, 'id');
    }

    // Checked again under the round's row lock, which a publication's record takes too, so a withdrawal recorded since keeps its own owner findings instead of the recovered ones.
    public function recoverOwnerFindings(Uuid $roundId, OwnerFindings $ownerFindings): bool
    {
        $recovered = false;
        $this->withLockedRound($roundId, function (ReviewRound $locked) use ($ownerFindings, &$recovered): void {
            if ($locked->publishedBeforeOwnerFindingsWereKept()) {
                $locked->recoverOwnerFindings($ownerFindings);
                $this->recordRecoveredPublication($locked);
                $recovered = true;
            }
        });

        return $recovered;
    }

    // Narrowed by the columns only, because whether the round's ledger line is missing is read from the ledger (RoundLedger::listsOwnerFindingsOf()).
    /**
     * @return list<Uuid>
     */
    public function idsPublishedWithOpenOwnerFindings(): array
    {
        /** @var list<array{id: Uuid}> $rows */
        $rows = $this->entities->createQuery(sprintf('SELECT r.id AS id FROM %s r WHERE r.publication.ownerFindings = :open ORDER BY r.id', ReviewRound::class))
            ->setParameter('open', OwnerFindings::Open->value)
            ->getArrayResult();

        return array_column($rows, 'id');
    }

    // Under the round's row lock, and only while its kept owner findings are still open, because a publication recorded since replaced them and wrote its own line.
    public function listUnlistedOwnerFindings(Uuid $roundId): bool
    {
        $listed = false;
        $this->withLockedRound($roundId, function (ReviewRound $locked) use (&$listed): void {
            $listed = OwnerFindings::Open === $locked->publishedOwnerFindings() && $this->recordRecoveredPublication($locked);
        });

        return $listed;
    }

    /**
     * @param Closure(ReviewRound): mixed $work
     */
    public function withLockedRound(Uuid $roundId, Closure $work): void
    {
        // Cleared so the lock reads the reviewers other workers stored, not the ones this worker loaded earlier.
        $this->entities->clear();

        $this->inOneTransaction(function () use ($roundId, $work): void {
            $round = $this->entities->find(ReviewRound::class, $roundId, LockMode::PESSIMISTIC_WRITE);

            if ($round instanceof ReviewRound) {
                $work($round);
            }
        });
    }

    // The round's row, then its change's row, in a judging's order, because a hand-over is written under the change's lock.
    /**
     * @param Closure(ReviewRound): mixed $work
     */
    public function withLockedRoundAndChange(Uuid $roundId, Closure $work): void
    {
        $this->withLockedRound($roundId, function (ReviewRound $round) use ($work): void {
            $this->findings->lockChangeOf($round);
            $work($round);
        });
    }

    /**
     * @return list<Finding>
     */
    public function openFindingsOf(ReviewRound $round): array
    {
        return $this->findings->openFor($round);
    }

    /**
     * @return list<Finding>
     */
    public function closedFindingsOf(ReviewRound $round): array
    {
        return $this->findings->closedFor($round);
    }

    /**
     * @return list<TrackedFinding>
     */
    public function recordedFindingsBefore(ReviewRound $round): array
    {
        return $this->findings->recordedBefore($round);
    }

    // The task and the whole diff each stored round of the change before this one reviewed, by its number, so the scope a round applied can be worked out again without storing it; the first of a number, as ofChange() orders them.
    /**
     * @return array<int, ChangeUnderReview>
     */
    public function changesUnderReviewBefore(ReviewRound $round): array
    {
        $changes = [];

        foreach ($this->ofChange($round) as $stored) {
            if ($stored->number() < $round->number()) {
                $changes[$stored->number()] ??= new ChangeUnderReview($stored->project(), $stored->task(), $stored->diff());
            }
        }

        return $changes;
    }

    // Skipped once a later round of the head was published, because the watcher takes the head's newest publication line as the one in force, and a recovered older round appended after it would replace the newer round's findings with obsolete ones; the later round's own line, or its own recovery, speaks for the head. The check holds only because the caller (OwnerFindingsRecovery) holds the change's publication lock, which a publication of any round of the change holds through its record; this round's row lock alone does not stop another round's publication. For a round left under an old spelling, the later rounds include the canonical sequence's (laterRoundsOnItsHead()), because those are stored canonically and come after it.
    private function recordRecoveredPublication(ReviewRound $locked): bool
    {
        if (array_any($this->laterRoundsOnItsHead($locked), static fn (ReviewRound $other): bool => $other->publishedAt() instanceof DateTimeImmutable)) {
            return false;
        }

        $this->ledger->ownerFindingsPublished($locked, null);

        return true;
    }

    /**
     * @return list<ReviewRound>
     */
    private function laterRoundsOnItsHead(ReviewRound $round): array
    {
        return [
            ...array_filter($this->ofChange($round), static fn (ReviewRound $other): bool => $other->number() > $round->number() && $other->sharesHeadWith($round)),
            ...array_filter($this->canonicalSequenceAfterAnOldSpelling($round), static fn (ReviewRound $other): bool => $other->sharesHeadWith($round)),
        ];
    }

    /**
     * @param list<array{id: Uuid, state: RoundState, published: ?HeadStatus, publishedStatusAt: ?DateTimeImmutable, publishedAt: ?DateTimeImmutable, ownerFindings: ?OwnerFindings, ownerFindingsAt: ?DateTimeImmutable}> $ofChange
     * @param array{id: Uuid, state: RoundState, published: ?HeadStatus, publishedStatusAt: ?DateTimeImmutable, publishedAt: ?DateTimeImmutable, ownerFindings: ?OwnerFindings, ownerFindingsAt: ?DateTimeImmutable}       $row
     *
     * @return array{id: Uuid, state: RoundState, published: ?HeadStatus, ownerFindings: ?OwnerFindings, ownerFindingsLeftOpen: bool}
     */
    private function publicationIn(array $ofChange, array $row): array
    {
        $kept = $this->keptPublicationOf($row);
        // Of any round, because a head listed again brings back the open findings of an earlier round of that head.
        $leftOpen = array_any($ofChange, fn (array $other): bool => OwnerFindings::Open === $this->keptPublicationOf($other)->ownerFindings());

        return ['id' => $row['id'], 'state' => $row['state'], 'published' => $kept->status(), 'ownerFindings' => $kept->ownerFindings(), 'ownerFindingsLeftOpen' => $leftOpen];
    }

    // Whether or not the round's verdicts were marked stale since, because the forge still shows the kept status until the withdrawal is published, and that publication keeps its own.
    /**
     * @param array{published: ?HeadStatus, publishedStatusAt: ?DateTimeImmutable, publishedAt: ?DateTimeImmutable, ownerFindings: ?OwnerFindings, ownerFindingsAt: ?DateTimeImmutable} $row
     */
    private function keptPublicationOf(array $row): KeptPublication
    {
        return new KeptPublication($row['publishedAt'], $row['published'], $row['publishedStatusAt'], $row['ownerFindings'], $row['ownerFindingsAt']);
    }

    // Narrowed to the change's own spellings, because the read runs for every open pull request on each watcher pass and must not grow with the project's history. Any other address is stored as its canonical form; a pull request spelling holds /pull/<n> in its path, and SpellingsOfChange::newestFirst() drops /pull/123 for /pull/12. A substring search instead of LIKE, because SQLite's LIKE stops at a NUL byte, which the canonical form trims from a stored spelling.
    private function spellingsQuery(string $select, string $project, string $change): Query
    {
        $number = ChangeAddress::pullRequestNumber($change);
        $spelling = null === $number ? 'r.change.change = :change' : 'LOCATE(:change, r.change.change) > 0';

        return $this->entities->createQuery(sprintf('SELECT %s FROM %s r WHERE r.subject.project = :project AND %s ORDER BY r.change.number DESC', $select, ReviewRound::class, $spelling))
            ->setParameter('project', $project)
            ->setParameter('change', null === $number ? ChangeAddress::canonical($change) : '/pull/'.$number);
    }

    /**
     * @return list<ReviewRound>
     */
    private function storedAs(string $project, string $change): array
    {
        /** @var list<ReviewRound> $rounds */
        $rounds = $this->entities->createQuery(sprintf('SELECT r FROM %s r WHERE r.subject.project = :project AND r.change.change = :change ORDER BY r.change.number ASC', ReviewRound::class))
            ->setParameter('project', $project)
            ->setParameter('change', $change)
            ->getResult();

        return $rounds;
    }

    // Empty for a round whose sequence is the canonical one, because ofChange() already lists it and its numbers order it.
    /**
     * @return list<ReviewRound>
     */
    private function canonicalSequenceAfterAnOldSpelling(ReviewRound $round): array
    {
        $canonical = ChangeAddress::canonical($round->change());

        if ($canonical === $round->change()) {
            return [];
        }

        $sequence = $this->storedAs($round->project(), $canonical);

        // Because a database that compares addresses without letter case keeps both spellings in one sequence, the canonical list then holds the round itself.
        return array_any($sequence, static fn (ReviewRound $other): bool => $other->id()->equals($round->id())) ? [] : $sequence;
    }

    // A round left under an old spelling predates every round of the canonical sequence, whose numbers do not compare with its own, so any judged canonical round of the same head supersedes it. The judged ones are read again from the database, because a worker keeps its entity manager and may hold a round from before another worker judged it.
    private function canonicalRoundJudgedAt(ReviewRound $round, string $head): bool
    {
        if ([] === $this->canonicalSequenceAfterAnOldSpelling($round)) {
            return false;
        }

        /** @var list<ReviewRound> $rounds */
        $rounds = $this->entities->createQuery(sprintf('SELECT r FROM %s r WHERE r.subject.project = :project AND r.change.change = :change AND r.state = :judged', ReviewRound::class))
            ->setParameter('project', $round->project())
            ->setParameter('change', ChangeAddress::canonical($round->change()))
            ->setParameter('judged', RoundState::Judged->value)
            ->getResult();

        return array_any($rounds, static fn (ReviewRound $other): bool => $other->identity()->commits->head->hash === $head);
    }

    // Only when the canonical sequence never judged this head, because a round that migration Version20261122100000 left under another spelling is the only verdict the head has; numbers of those sequences do not compare with each other, so the highest number decides among them and an id never does.
    private function judgedUnderAnOldSpelling(string $project, string $change, string $head): ?ReviewRound
    {
        $canonical = ChangeAddress::canonical($change);

        /** @var list<ReviewRound> $rounds */
        $rounds = $this->entities->createQuery(sprintf('SELECT r FROM %s r WHERE r.subject.project = :project AND r.change.change != :change AND r.state = :judged ORDER BY r.change.number DESC', ReviewRound::class))
            ->setParameter('project', $project)
            ->setParameter('change', $canonical)
            ->setParameter('judged', RoundState::Judged->value)
            ->getResult();

        // Matched by the canonical form of the stored address, as the migration grouped them, so an alias with a suffix is found and a local branch that differs only in case is not; the address is compared first so an unrelated round with a malformed historical identity is never read.
        return array_find($rounds, static fn (ReviewRound $round): bool => ChangeAddress::canonical($round->change()) === $canonical
            && $round->identity()->commits->head->hash === $head);
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    private function attempt(Closure $work, int $attemptsLeft): mixed
    {
        try {
            return $this->once($work);
        } catch (RetryableException $failure) {
            // Not retried inside a caller's transaction, because only the outermost one can start over from a fresh snapshot.
            if (1 === $attemptsLeft || $this->entities->getConnection()->isTransactionActive()) {
                throw $failure;
            }

            // Rethrown because a failed flush closes the entity manager, and a retry on it would fail with EntityManagerClosed and hide this failure.
            if (!$this->entities->isOpen()) {
                throw $failure;
            }

            // The whole transaction again, because on SQLite a transaction that read before another writer committed cannot write at all, and only a new one sees that commit.
            return $this->attempt($work, $attemptsLeft - 1);
        }
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    private function once(Closure $work): mixed
    {
        // The connection's transaction rather than wrapInTransaction, because that closes the entity manager when the work fails, and a worker handles its next message with the same one.
        try {
            return $this->entities->getConnection()->transactional(function () use ($work): mixed {
                SqliteWriteLock::takeFirst($this->entities->getConnection(), 'change_findings', 'rounds');
                $result = $work();
                $this->entities->flush();

                return $result;
            });
            // Boundary: clears the entity manager and rethrows because rolled-back entities and their database ids would collide with the next transaction.
        } catch (Throwable $failure) {
            $this->entities->clear();

            throw $failure;
        }
    }

    // In the transaction that records the verdicts, so the ledger holds which reviewer reported which finding exactly for the rounds whose findings were recorded.
    private function completeAndRecordWhoReportedWhat(ReviewRound $round): void
    {
        foreach ($this->findings->completeWhenEveryReviewerIsIn($round) as $reported) {
            $this->ledger->reviewerFindingsRecorded($reported);
        }
    }

    // Thrown inside the transaction, so the number taken is rolled back with it.
    private function refuseAnotherNumber(RunReviewRound $command, ChangeRound $opened): void
    {
        $expected = $command->round->number;

        if (null !== $expected && $expected !== $opened->number) {
            throw RoundNotNext::for($expected, $opened->number);
        }
    }

    private function newId(): UuidV7
    {
        return new UuidV7(UuidV7::generate($this->clock->now()));
    }

    private function markAsReplayWhenItsProjectIs(ReviewRound $round): void
    {
        if ($this->entities->find(ReplayProject::class, $round->project()) instanceof ReplayProject) {
            $round->markAsReplay();
        }
    }

    // The ids are sorted before they are handed out in panel order, because a stored round lists its reviewers by id and an id taken at a clock time that went back would sort before the one taken just before it.
    private function addThePanelInIdOrder(ReviewRound $round, Panel $panel): void
    {
        $ids = array_map($this->newId(...), $panel->reviewers);
        usort($ids, static fn (UuidV7 $one, UuidV7 $other): int => $one->compare($other));

        foreach ($panel->reviewers as $position => $member) {
            $round->addReviewer($ids[$position], $member);
        }
    }
}
