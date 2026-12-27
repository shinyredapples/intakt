<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Contract\HeadsForReviewers;
use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Core\Lanes\Domain\AdmittedHead;
use Intakt\Core\Lanes\Domain\AdmittedHeadTakenOutsideRoundTransaction;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\MissedCiStart;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use NoDiscard;
use Override;
use PDO;
use PgSql\Connection as PgSqlConnection;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Uid\Uuid;
use Throwable;

// Every write is one plain conditional statement, so two turns that read the same row never overwrite each other's facts, on SQLite, PostgreSQL, MySQL and MariaDB alike.
#[AsAlias(HeadsForReviewers::class)]
final readonly class ReviewLaneHeads implements HeadsForReviewers
{
    public const string UTC_INSTANT = 'utc_datetime_immutable';
    // Each lost attempt means a competing turn inserted or took the change's head meanwhile, so a few attempts cover every real interleaving and an endless race still fails loudly.
    private const int QUEUE_ATTEMPTS = 3;
    // Only ever raised, like ci_mark_look, because two looks can write in the other order than they read; look numbers start at 1, so 0 means no look found a run.
    public const string RUN_SEEN = 'run_seen_look = CASE WHEN run_seen_look < ? THEN ? ELSE run_seen_look END';
    // Every pending, finished or red look raises run_seen_look, so a look that found a run since the entry was read always changes it.
    private const string NO_RUN_SEEN_SINCE = 'run_seen_look = ?';
    private const string DUE = 'look_again_at <= ? AND handed_over_at IS NULL';
    private const string DUE_ORDER = 'look_again_at, id';
    // Far below the parameter limit of any driver, like ClosedChangeHeads::BATCH, so a project holding many changes never makes its admission fail.
    private const int BATCH = 500;
    private const string COLUMNS = 'id, project, change_id, head, look_again_at, pending_since, ci_finished_at, looks, ci_mark_look, no_runs_since, ci_read_at, ci_nudged_at, handed_over_at, run_seen_look, blocker, boot_failure, held_by, waits_for_main';

    public function __construct(
        private EntityManagerInterface $manager,
    ) {
    }

    // A head for a change in review has no queued row, because the review took it out, so it is inserted as the change's next turn.
    public function queue(PushedHead $pushed, DateTimeImmutable $at): void
    {
        $attempt = 1;
        while (!$this->tryToQueue($pushed, $at, $attempt)) {
            ++$attempt;
        }
    }

    // A queued entry of any commit must survive a re-queue, so the insert is conditional on the change having no entry. An entry of the same commit that is not due (a send-back parks it until a push) is made due, because the caller read that commit finished; one handed over stays handed over.
    public function queueUnlessQueued(PushedHead $pushed, DateTimeImmutable $at): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET look_again_at = ? WHERE project = ? AND change_id = ? AND head = ? AND look_again_at > ? AND handed_over_at IS NULL',
            [$at, $pushed->project, $pushed->change->value, $pushed->head->hash, $at],
            [self::UTC_INSTANT, Types::STRING, Types::STRING, Types::STRING, self::UTC_INSTANT],
        );
        $this->insertUnlessQueued(new StartingEntry($pushed, $at));
    }

    public function isHandedOver(PushedHead $pushed): bool
    {
        return false !== $this->connection()->fetchOne(
            'SELECT 1 FROM review_lane_head WHERE project = ? AND change_id = ? AND head = ? AND handed_over_at IS NOT NULL',
            [$pushed->project, $pushed->change->value, $pushed->head->hash],
        );
    }

    public function queued(string $project, ChangeId $change): ?ReviewLaneHead
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT '.self::COLUMNS.' FROM review_lane_head WHERE project = ? AND change_id = ?',
            [$project, $change->value],
        );

        return false === $row ? null : $this->headOf($row);
    }

    // Inside a transaction only: the write changes nothing and takes the lock every push's replacement needs, because SQLite has no locking read, so the entry read after it stays the change's entry until the commit. A change without an entry has no row to hold outside SQLite, so its caller looks again after the commit.
    public function heldForWriting(string $project, ChangeId $change): ?ReviewLaneHead
    {
        $this->connection()->executeStatement('UPDATE review_lane_head SET head = head WHERE project = ? AND change_id = ?', [$project, $change->value]);

        return $this->queued($project, $change);
    }

    // Earliest first, so a head that has waited longest for its look is looked at first; a head handed over waits for the Maintainer or a new head, not for a look.
    /**
     * @return list<ReviewLaneHead>
     */
    public function due(DateTimeImmutable $now): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT '.self::COLUMNS.' FROM review_lane_head WHERE '.self::DUE.' ORDER BY '.self::DUE_ORDER,
            [$now],
            [self::UTC_INSTANT],
        );

        return array_map($this->headOf(...), $rows);
    }

    // Narrowed in the query, before any look, so a project's admission reads no other project's CI and no head of a change the caller does not hold.
    /**
     * @param list<ChangeId> $changes
     *
     * @return list<ReviewLaneHead>
     */
    public function dueIn(string $project, array $changes, DateTimeImmutable $now): array
    {
        $rows = array_merge(...array_map(
            fn (array $batch): array => $this->connection()->fetchAllAssociative(
                'SELECT '.self::COLUMNS.' FROM review_lane_head WHERE project = ? AND change_id IN (?) AND '.self::DUE,
                [$project, $batch, $now],
                [Types::STRING, ArrayParameterType::STRING, self::UTC_INSTANT],
            ),
            array_chunk(array_map(static fn (ChangeId $change): string => $change->value, $changes), self::BATCH),
        ));
        $due = array_map($this->headOf(...), $rows);

        // Sorted here because each batch is ordered only within itself, and due() promises DUE_ORDER; version 7 ids sort by their bytes as the column does.
        usort($due, static fn (ReviewLaneHead $one, ReviewLaneHead $other): int => [$one->lookAgainAt, $one->id->toBinary()] <=> [$other->lookAgainAt, $other->id->toBinary()]);

        return $due;
    }

    // pending_since is written only while empty, so a later turn, whatever its read found, never moves the first pending read; the look's number moves on every time, so a missed-start guard sees each pending look.
    public function recordPending(ReviewLaneHead $queued, DateTimeImmutable $at, int $look): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET pending_since = COALESCE(pending_since, ?), '.self::RUN_SEEN.' WHERE id = ?',
            [$at, $look, $look, $queued->id],
            [self::UTC_INSTANT, Types::INTEGER, Types::INTEGER, UuidType::NAME],
        );
    }

    // Moved only by the look that asked for a rerun of the failed jobs, because the head then waits on a new run, and a wait that kept the first pending read would admit it by age before the rerun finished. Also after a later look started, because the rerun was asked for either way.
    public function restartPending(ReviewLaneHead $queued, DateTimeImmutable $at): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET pending_since = ? WHERE id = ? AND handed_over_at IS NULL',
            [$at, $queued->id],
            [self::UTC_INSTANT, UuidType::NAME],
        );
    }

    // By id, so a head a push replaced since is not taken for the one looked at.
    public function current(ReviewLaneHead $queued): ?ReviewLaneHead
    {
        return array_first(array_map($this->headOf(...), $this->connection()->fetchAllAssociative(
            'SELECT '.self::COLUMNS.' FROM review_lane_head WHERE id = ? AND handed_over_at IS NULL',
            [$queued->id],
            [UuidType::NAME],
        )));
    }

    // The increment and its read-back share one transaction, so the increment's row lock holds the number until it is read back and two looks never take the same one; null when a replacement or a review took the entry away.
    public function startLook(ReviewLaneHead $queued): ?int
    {
        return $this->connection()->transactional(static function (Connection $connection) use ($queued): ?int {
            if (0 === $connection->executeStatement('UPDATE review_lane_head SET looks = looks + 1 WHERE id = ?', [$queued->id], [UuidType::NAME])) {
                return null;
            }

            $number = $connection->fetchOne('SELECT looks FROM review_lane_head WHERE id = ?', [$queued->id], [UuidType::NAME]);

            return is_numeric($number) ? (int) $number : null;
        });
    }

    // Keyed by the entry's id, so a replaced head is never marked; true only when this write set the moment, the first green of the entry.
    public function recordFinished(ReviewLaneHead $queued, DateTimeImmutable $at, int $look): bool
    {
        return $this->connection()->transactional(new FirstGreenWrite($queued, $at, $look)(...));
    }

    // By id, so an entry a push replaced since the look keeps its own unmarked start.
    public function recordBlocker(ReviewLaneHead $queued): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET blocker = ? WHERE id = ?',
            [true, $queued->id],
            [Types::BOOLEAN, UuidType::NAME],
        );
    }

    // Only while no later look started, so an older look never names the blocker again after a newer one handed the head on.
    public function recordHold(ReviewLaneHead $red, int $look, ChangeId $blocker): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET held_by = ? WHERE id = ? AND looks = ?',
            [$blocker->value, $red->id, $look],
            [Types::STRING, UuidType::NAME, Types::INTEGER],
        );
    }

    // Only by the latest look and while the entry still names the merged blocker, so of two looks that read the same hold only one hands it on.
    #[NoDiscard]
    public function claimBlockerMerge(ReviewLaneHead $held, int $look): bool
    {
        return 1 === $this->connection()->executeStatement(
            'UPDATE review_lane_head SET held_by = NULL WHERE id = ? AND looks = ? AND held_by = ? AND handed_over_at IS NULL',
            [$held->id, $look, $held->heldBy],
            [UuidType::NAME, Types::INTEGER, Types::STRING],
        );
    }

    // Keyed by the entry's id like recordFinished(), so a red look at a replaced head never takes the newer head's finished CI away, and a red look that started earlier never takes away what a later look found green.
    public function recordFailed(ReviewLaneHead $queued, int $look): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET ci_finished_at = NULL, ci_mark_look = ?, '.self::RUN_SEEN.' WHERE id = ? AND (ci_mark_look IS NULL OR ci_mark_look < ?)',
            [$look, $look, $look, $queued->id, $look],
            [Types::INTEGER, Types::INTEGER, Types::INTEGER, UuidType::NAME, Types::INTEGER],
        );
    }

    // Written only while empty, like recordPending(), so the missed-start time counts from the first look that found no run.
    public function recordNoRuns(ReviewLaneHead $queued, DateTimeImmutable $at): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET no_runs_since = ? WHERE id = ? AND no_runs_since IS NULL',
            [$at, $queued->id],
            [self::UTC_INSTANT, UuidType::NAME],
        );
    }

    // Taken before the pull request is read, only while the head is not handed over, no later look started and no turn nudged or holds a claim younger than MissedCiStart::READ_CLAIM_LAPSES_AFTER_SECONDS, so of two turns that found the head without runs only one reads, an older look never reads after a newer one, and a turn that died while reading holds the read up only until its claim lapses.
    public function claimRead(ReviewLaneHead $queued, int $look, DateTimeImmutable $at): bool
    {
        return 1 === $this->connection()->executeStatement(
            'UPDATE review_lane_head SET ci_read_at = ? WHERE id = ? AND looks = ? AND handed_over_at IS NULL AND ci_nudged_at IS NULL AND (ci_read_at IS NULL OR ci_read_at <= ?)',
            [$at, $queued->id, $look, $at->modify(sprintf('-%d seconds', MissedCiStart::READ_CLAIM_LAPSES_AFTER_SECONDS))],
            [self::UTC_INSTANT, UuidType::NAME, Types::INTEGER, self::UTC_INSTANT],
        );
    }

    // Given back only while it is still this turn's claim, because a read that failed is no read, and the next turn reads again.
    public function releaseRead(ReviewLaneHead $queued, DateTimeImmutable $claimedAt): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET ci_read_at = NULL WHERE id = ? AND ci_read_at = ?',
            [$queued->id, $claimedAt],
            [UuidType::NAME, self::UTC_INSTANT],
        );
    }

    // Set right before the nudge, after the read, so a turn that dies while reading never counts as having nudged; only while this turn still holds the read and no look found a run since the entry was read, because that look decides. A newer look that also found no runs does not stop it.
    public function claimNudge(ReviewLaneHead $read, DateTimeImmutable $claimedAt, DateTimeImmutable $at): bool
    {
        return 1 === $this->connection()->executeStatement(
            'UPDATE review_lane_head SET ci_nudged_at = ? WHERE id = ? AND ci_nudged_at IS NULL AND ci_read_at = ? AND '.self::NO_RUN_SEEN_SINCE,
            [$at, $read->id, $claimedAt, $read->runSeenLook],
            [self::UTC_INSTANT, UuidType::NAME, self::UTC_INSTANT, Types::INTEGER],
        );
    }

    // Guarded like claimNudge(), because a look that found a run decides about a merged, closed or unread pull request too.
    public function handOverAfterRead(ReviewLaneHead $read, DateTimeImmutable $claimedAt, DateTimeImmutable $at): bool
    {
        return 1 === $this->connection()->executeStatement(
            'UPDATE review_lane_head SET handed_over_at = ? WHERE id = ? AND handed_over_at IS NULL AND ci_read_at = ? AND '.self::NO_RUN_SEEN_SINCE,
            [$at, $read->id, $claimedAt, $read->runSeenLook],
            [self::UTC_INSTANT, UuidType::NAME, self::UTC_INSTANT, Types::INTEGER],
        );
    }

    // Only while no later look started at the entry, because a later look may have found the run the nudge started, and that look decides.
    public function handOver(ReviewLaneHead $queued, int $look, DateTimeImmutable $at): bool
    {
        return 1 === $this->connection()->executeStatement(
            'UPDATE review_lane_head SET handed_over_at = ? WHERE id = ? AND looks = ? AND handed_over_at IS NULL',
            [$at, $queued->id, $look],
            [self::UTC_INSTANT, UuidType::NAME, Types::INTEGER],
        );
    }

    // Only the entry of exactly this commit, so a head a push replaced is never handed over from a read of the old one.
    public function handOverCommit(PushedHead $pushed, DateTimeImmutable $at): bool
    {
        return 1 === $this->connection()->executeStatement(
            'UPDATE review_lane_head SET handed_over_at = ? WHERE project = ? AND change_id = ? AND head = ? AND handed_over_at IS NULL',
            [$at, $pushed->project, $pushed->change->value, $pushed->head->hash],
            [self::UTC_INSTANT, Types::STRING, Types::STRING, Types::STRING],
        );
    }

    // Oldest hand-over first, so the head that has waited longest for the Maintainer is listed first.
    /**
     * @return list<ReviewLaneHead>
     */
    public function handedOver(): array
    {
        $rows = $this->connection()->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM review_lane_head WHERE handed_over_at IS NOT NULL ORDER BY handed_over_at, id');

        return array_map($this->headOf(...), $rows);
    }

    // Earliest hand-back first: every one parks its head for the same interval, so the due time orders them like their hand-back time.
    /**
     * @return list<ReviewLaneHead>
     */
    public function handedBackAfterFailedBoot(): array
    {
        $rows = $this->connection()->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM review_lane_head WHERE boot_failure IS NOT NULL AND handed_over_at IS NULL ORDER BY look_again_at, id');

        return array_map($this->headOf(...), $rows);
    }

    // Empties the missed-start times with the hand-over, so the returned head gets a fresh ten minutes, one read and one nudge, and is due at once; a new id, as a replacement gets, so a turn that read the entry before the hand-over starts no look at it and never hands it over again from its old nudge time.
    public function returnHandedOver(string $project, ChangeId $change, DateTimeImmutable $at): bool
    {
        return 1 === $this->connection()->executeStatement(
            'UPDATE review_lane_head SET id = ?, handed_over_at = NULL, no_runs_since = NULL, ci_read_at = NULL, ci_nudged_at = NULL, look_again_at = ? WHERE project = ? AND change_id = ? AND handed_over_at IS NOT NULL',
            [Uuid::v7(), $at, $project, $change->value],
            [UuidType::NAME, self::UTC_INSTANT, Types::STRING, Types::STRING],
        );
    }

    // Commits only when the work says it is done, so a hand-over whose record the ledger refused, or that an exception cut off, never leaves the head out of the queue without its record.
    /**
     * @param Closure(): bool $work
     */
    public function atomically(Closure $work): bool
    {
        $connection = $this->connection();
        $connection->beginTransaction();

        try {
            $done = $work();
            // Boundary: rolls back the transaction this method opened and rethrows, because no failure may leave it open.
        } catch (Throwable $failure) {
            $connection->rollBack();

            throw $failure;
        }

        $done ? $connection->commit() : $connection->rollBack();

        return $done;
    }

    // Install-wide, because the reviewers the review cap protects review the heads of every project; a head handed over waits for the Maintainer, for neither CI nor a reviewer.
    /**
     * @return list<HeadWait>
     */
    public function waits(): array
    {
        return array_map(
            fn (array $queued): HeadWait => match (true) {
                null === $queued['ci_finished_at'] => HeadWait::ForCi,
                true === $this->connection()->convertToPHPValue($queued['waits_for_main'], Types::BOOLEAN) => HeadWait::ForMain,
                default => HeadWait::ForReviewer,
            },
            $this->connection()->fetchAllAssociative('SELECT ci_finished_at, waits_for_main FROM review_lane_head WHERE handed_over_at IS NULL'),
        );
    }

    // Only the entry of exactly this commit, so a head pushed since holds the review cap on its own CI.
    public function startWaitForMain(PushedHead $waiting): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET waits_for_main = ? WHERE project = ? AND change_id = ? AND head = ?',
            [true, $waiting->project, $waiting->change->value, $waiting->head->hash],
            [Types::BOOLEAN, Types::STRING, Types::STRING, Types::STRING],
        );
    }

    // Only a marked entry, because every settled head asks on every tick and most of them never waited.
    public function endWaitForMain(PushedHead $waited): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET waits_for_main = ? WHERE project = ? AND change_id = ? AND head = ? AND waits_for_main = ?',
            [false, $waited->project, $waited->change->value, $waited->head->hash, true],
            [Types::BOOLEAN, Types::STRING, Types::STRING, Types::STRING, Types::BOOLEAN],
        );
    }

    #[Override]
    #[NoDiscard]
    public function waitIn(string $project): bool
    {
        return false !== $this->connection()->fetchOne('SELECT 1 FROM review_lane_head WHERE project = ? AND ci_finished_at IS NOT NULL AND handed_over_at IS NULL', [$project]);
    }

    // Keyed by the entry's id, which every replacement renews, so a turn that read a replaced entry leaves the newer one alone, even when the same head was pushed again.
    public function lookAgainAt(ReviewLaneHead $queued, DateTimeImmutable $at): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET look_again_at = ? WHERE id = ?',
            [$at, $queued->id],
            [self::UTC_INSTANT, UuidType::NAME],
        );
    }

    // Removes the entry only while it is still the queued one and not handed over, so a newer head queued meanwhile stays for the next turn, and a head another turn handed over after this one read it waits for the Maintainer.
    public function takeForReview(ReviewLaneHead $queued): bool
    {
        return 1 === $this->connection()->executeStatement(
            'DELETE FROM review_lane_head WHERE id = ? AND handed_over_at IS NULL',
            [$queued->id],
            [UuidType::NAME],
        );
    }

    // Removes the entry only while no later look started at it, so a look that found a rerun green or still running after this one read red decides; a replaced, handed-over or taken entry matches no row either.
    public function sendBack(ReviewLaneHead $red, int $look): bool
    {
        return 1 === $this->connection()->executeStatement(
            'DELETE FROM review_lane_head WHERE id = ? AND looks = ? AND handed_over_at IS NULL',
            [$red->id, $look],
            [UuidType::NAME, Types::INTEGER],
        );
    }

    // Matches the rows sendBack() removes, so a look that would send nothing back publishes nothing about the head either.
    public function isLatestLook(ReviewLaneHead $queued, int $look): bool
    {
        return false !== $this->connection()->fetchOne(
            'SELECT 1 FROM review_lane_head WHERE id = ? AND looks = ? AND handed_over_at IS NULL',
            [$queued->id, $look],
            [UuidType::NAME, Types::INTEGER],
        );
    }

    // Clears the finished mark of exactly this commit, but a due entry keeps its time and one parked later (a failed boot's send-back of this commit) is due by then, because only the lane's own look sends a red head back with its failed-job count; that send-back replaces a failed boot's hand-back, so the reason goes with the parking.
    public function clearFinishedMarkDueBy(PushedHead $red, DateTimeImmutable $by): void
    {
        $this->clearMark($red, 'look_again_at = CASE WHEN look_again_at > ? THEN ? ELSE look_again_at END, boot_failure = NULL', [[$by, self::UTC_INSTANT], [$by, self::UTC_INSTANT]]);
    }

    // Clears the finished mark, parks the head and keeps the reason in the same statement, so the Maintainer never finds a parked head without its reason. Only the entry of exactly this commit, so a head pushed since keeps its own mark, due time and no old reason; parked, the next look moves out of reach until a push replaces the entry, and ci_mark_look takes the latest look's number, so a look that started before this hand-back cannot write its older result back. A change without any entry gets one parked with the reason first, because the round start took the head's entry and nobody would own the head otherwise (issue #5419); an entry of a newer head keeps the insert out.
    public function handBackFailedBoot(PushedHead $failed, DateTimeImmutable $lookAgainAt, string $reason): void
    {
        $this->insertUnlessQueued(new StartingEntry($failed, $lookAgainAt, $reason));
        $this->clearMark($failed, 'look_again_at = ?, boot_failure = ?', [[$lookAgainAt, self::UTC_INSTANT], [$reason, Types::TEXT]]);
    }

    // Postpones only while no look has marked the entry's CI since it was read and nothing moved its due time, so an older pending look never hides a head a newer look found finished or red, nor one a turn chose after this one read it.
    public function lookAgainAtWhileUnmarked(ReviewLaneHead $read, DateTimeImmutable $at): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET look_again_at = ? WHERE id = ? AND look_again_at = ? AND '.$this->markUnchanged($read),
            [$at, $read->id, $read->lookAgainAt, ...$this->markParameters($read)],
            [self::UTC_INSTANT, UuidType::NAME, self::UTC_INSTANT, ...$this->markTypes($read)],
        );
    }

    /**
     * @param list<ReviewLaneHead> $read
     */
    public function lookAgainAtAllWhileUnmarked(array $read, DateTimeImmutable $at): void
    {
        foreach ($read as $head) {
            $this->lookAgainAtWhileUnmarked($head, $at);
        }
    }

    // Guarded like a choice, so a head a push replaced, another turn handed over or a newer look marked since this turn looked at it is not handed over from this turn's old read.
    public function handOverInsteadOfChoosing(LookedHead $looked, DateTimeImmutable $at): bool
    {
        return $this->handOverWhile($this->eligibility($looked->head, $looked->look, $looked->head->lookAgainAt), $at);
    }

    // Guarded like the take, at the due time the choice wrote, so an admission for an entry a push replaced, a newer look changed or a later turn chose again hands nothing over.
    public function handOverInsteadOfTaking(AdmittedHead $admitted, DateTimeImmutable $at): bool
    {
        return $this->handOverWhile($this->eligibility($admitted->head, $admitted->look, $admitted->dueAt), $at);
    }

    // Chosen heads stay queued and due, so a deferred or failed round start leaves the head for the next turn; takeAdmitted() removes it in the round start's transaction. A head whose CI a newer look changed since it was looked at is left out, checked by the very write that chooses it: a finished head must still be finished, a pending one must still be unmarked. Each such head leaves a slot that the next candidates fill, in order. The write also requires the due time the turn read, so a second choice from an old read, or one from a read a postponement already moved, is refused like any stale choice. A chosen head moves its due time one second back, still due, so a turn that read it earlier cannot postpone it; only the pending heads not chosen are postponed, all or none in one transaction. The CI mark is left alone, so a look in flight still records its result.
    /**
     * @return list<AdmittedHead>
     */
    public function chooseAllForReview(ReviewLaneChoice $choice, DateTimeImmutable $lookAgainAt): array
    {
        return $this->connection()->transactional(function () use ($choice, $lookAgainAt): array {
            $admitted = [];
            foreach ([...$choice->chosen, ...$choice->backups] as $looked) {
                if (count($admitted) === count($choice->chosen)) {
                    break;
                }

                $chosen = $this->choose($looked);
                if ($chosen instanceof AdmittedHead) {
                    $admitted[] = $chosen;
                }
            }

            $heads = array_map(static fn (AdmittedHead $head): ReviewLaneHead => $head->head, $admitted);
            $this->lookAgainAtAllWhileUnmarked(array_values(array_filter($choice->pending, static fn (ReviewLaneHead $head): bool => !in_array($head, $heads, true))), $lookAgainAt);

            return $admitted;
        });
    }

    // Called inside the round start's transaction on the same connection, so the head leaves the queue only when its round commits and a deferred or failed start leaves it due. Guarded like the choice, at the due time the choice wrote, so an admission for an entry a push replaced, a hand-over holds, a newer look changed or a later turn chose again takes nothing.
    #[NoDiscard]
    public function takeAdmitted(AdmittedHead $admitted): bool
    {
        if (!$this->isInTransaction()) {
            throw AdmittedHeadTakenOutsideRoundTransaction::of($admitted->head);
        }

        [$eligible, $parameters, $types] = $this->eligibility($admitted->head, $admitted->look, $admitted->dueAt);

        return 1 === $this->connection()->executeStatement('DELETE FROM review_lane_head WHERE '.$eligible, $parameters, $types);
    }

    private function choose(LookedHead $looked): ?AdmittedHead
    {
        $head = $looked->head;
        // One second back keeps the head due and only changes its order among due heads.
        $dueAt = $head->lookAgainAt->modify('-1 second');
        [$eligible, $parameters, $types] = $this->eligibility($head, $looked->look, $head->lookAgainAt);

        $chosen = 1 === $this->connection()->executeStatement(
            'UPDATE review_lane_head SET look_again_at = ? WHERE '.$eligible,
            [$dueAt, ...$parameters],
            [self::UTC_INSTANT, ...$types],
        );

        return $chosen ? new AdmittedHead($head, $looked->look, $dueAt) : null;
    }

    // DBAL counts only the transactions it began and ended, so a commit or rollback past it is seen only on the driver's own connection (PDO, or the native pgsql driver's); a driver that cannot say confirms nothing, because a take in autocommit would remove the head even when its round start fails.
    private function isInTransaction(): bool
    {
        $connection = $this->connection();
        $native = $connection->getNativeConnection();

        return $connection->isTransactionActive() && match (true) {
            $native instanceof PDO => $native->inTransaction(),
            $native instanceof PgSqlConnection => PGSQL_TRANSACTION_INTRANS === pg_transaction_status($native),
            default => false,
        };
    }

    // One home for what keeps a head eligible, shared by the choice, the hand-over and the take: the same entry, at the due time last written for it, not handed over, and the CI it was chosen on.
    /**
     * @return array{string, list<mixed>, list<string>}
     */
    private function eligibility(ReviewLaneHead $head, HeadLook $look, DateTimeImmutable $dueAt): array
    {
        [$ci, $ciParameters, $ciTypes] = HeadLook::Finished === $look
            ? ['ci_finished_at IS NOT NULL', [], []]
            : [$this->markUnchanged($head), $this->markParameters($head), $this->markTypes($head)];

        return [
            'id = ? AND look_again_at = ? AND handed_over_at IS NULL AND '.$ci,
            [$head->id, $dueAt, ...$ciParameters],
            [UuidType::NAME, self::UTC_INSTANT, ...$ciTypes],
        ];
    }

    /**
     * @param array{string, list<mixed>, list<string>} $eligibility
     */
    private function handOverWhile(array $eligibility, DateTimeImmutable $at): bool
    {
        [$eligible, $parameters, $types] = $eligibility;

        return 1 === $this->connection()->executeStatement(
            'UPDATE review_lane_head SET handed_over_at = ? WHERE '.$eligible,
            [$at, ...$parameters],
            [self::UTC_INSTANT, ...$types],
        );
    }

    /**
     * @param list<array{DateTimeImmutable|string, string}> $bound
     */
    private function clearMark(PushedHead $head, string $assignments, array $bound): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET ci_finished_at = NULL, ci_mark_look = looks, '.$assignments.' WHERE project = ? AND change_id = ? AND head = ? AND handed_over_at IS NULL',
            [...array_column($bound, 0), $head->project, $head->change->value, $head->head->hash],
            [...array_column($bound, 1), Types::STRING, Types::STRING, Types::STRING],
        );
    }

    private function markUnchanged(ReviewLaneHead $read): string
    {
        return null === $read->ciMarkLook ? 'ci_mark_look IS NULL' : 'ci_mark_look = ?';
    }

    /**
     * @return list<int>
     */
    private function markParameters(ReviewLaneHead $read): array
    {
        return null === $read->ciMarkLook ? [] : [$read->ciMarkLook];
    }

    /**
     * @return list<string>
     */
    private function markTypes(ReviewLaneHead $read): array
    {
        return null === $read->ciMarkLook ? [] : [Types::INTEGER];
    }

    private function tryToQueue(PushedHead $pushed, DateTimeImmutable $at, int $attempt): bool
    {
        if ($this->replace($pushed, $at) || $this->holds($pushed)) {
            return true;
        }

        try {
            $this->insert($pushed, $at);

            return true;
        } catch (UniqueConstraintViolationException $lost) {
            // Another turn inserted a head for the change after the update, and a review may take that row before the next attempt, so the attempt starts over.
            return self::QUEUE_ATTEMPTS === $attempt ? throw $lost : false;
        }
    }

    // A new id marks the replacement as a new entry; the same head queued again matches no row here and is held already, so it keeps its times: nothing about its CI changed.
    private function replace(PushedHead $pushed, DateTimeImmutable $at): bool
    {
        $entry = new StartingEntry($pushed, $at);
        $identity = ['project', 'change_id'];
        [$expressions, $params, $types] = $entry->expressions($identity);
        $assignments = array_map(static fn (string $column, string $expression): string => $column.' = '.$expression, $entry->columns($identity), $expressions);

        return 0 < $this->connection()->executeStatement(
            'UPDATE review_lane_head SET '.implode(', ', $assignments).' WHERE project = ? AND change_id = ? AND head <> ?',
            [...$params, $pushed->project, $pushed->change->value, $pushed->head->hash],
            [...$types, Types::STRING, Types::STRING, Types::STRING],
        );
    }

    private function holds(PushedHead $pushed): bool
    {
        return false !== $this->connection()->fetchOne(
            'SELECT 1 FROM review_lane_head WHERE project = ? AND change_id = ? AND head = ?',
            [$pushed->project, $pushed->change->value, $pushed->head->hash],
        );
    }

    private function insert(PushedHead $pushed, DateTimeImmutable $at): void
    {
        $entry = new StartingEntry($pushed, $at);
        // A savepoint, because landing queues a push inside its slot lock's transaction and a duplicate would abort it, and the retry with it, on PostgreSQL.
        $this->connection()->transactional(fn (): int|string => $this->connection()->insert('review_lane_head', $entry->values, $entry->types()));
    }

    private function connection(): Connection
    {
        return $this->manager->getConnection();
    }

    // Conditional in the same statement, so an entry of any commit already queued for the change is never replaced.
    private function insertUnlessQueued(StartingEntry $entry): void
    {
        [$expressions, $params, $types] = $entry->expressions();

        $this->connection()->executeStatement(
            'INSERT INTO review_lane_head ('.implode(', ', $entry->columns()).') SELECT '.implode(', ', $expressions).' FROM (SELECT 1 AS one) AS fresh WHERE NOT EXISTS (SELECT 1 FROM review_lane_head WHERE project = ? AND change_id = ?)',
            [...$params, $entry->values['project'], $entry->values['change_id']],
            [...$types, Types::STRING, Types::STRING],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function headOf(array $row): ReviewLaneHead
    {
        $connection = $this->connection();
        $id = $connection->convertToPHPValue($row['id'], UuidType::NAME);
        $lookAgainAt = $connection->convertToPHPValue($row['look_again_at'], self::UTC_INSTANT);
        $pendingSince = $connection->convertToPHPValue($row['pending_since'], self::UTC_INSTANT);
        $ciFinishedAt = $connection->convertToPHPValue($row['ci_finished_at'], self::UTC_INSTANT);
        assert($id instanceof Uuid && $lookAgainAt instanceof DateTimeImmutable && (null === $pendingSince || $pendingSince instanceof DateTimeImmutable));
        assert((null === $ciFinishedAt || $ciFinishedAt instanceof DateTimeImmutable) && is_numeric($row['looks']) && (null === $row['ci_mark_look'] || is_numeric($row['ci_mark_look'])));
        assert(is_string($row['project']) && is_string($row['change_id']) && is_string($row['head']) && is_numeric($row['run_seen_look']));
        $blocker = $connection->convertToPHPValue($row['blocker'], Types::BOOLEAN);
        assert(is_bool($blocker));
        /** @var ?string $bootFailure */
        $bootFailure = $row['boot_failure'];
        /** @var ?string $heldBy */
        $heldBy = $row['held_by'];
        $waitsForMain = $connection->convertToPHPValue($row['waits_for_main'], Types::BOOLEAN);
        assert(is_bool($waitsForMain));

        return new ReviewLaneHead($id, $row['project'], $row['change_id'], $row['head'], $lookAgainAt, $pendingSince, $ciFinishedAt, (int) $row['looks'], null === $row['ci_mark_look'] ? null : (int) $row['ci_mark_look'], $this->instantOrNull($row['no_runs_since']), $this->instantOrNull($row['ci_read_at']), $this->instantOrNull($row['ci_nudged_at']), $this->instantOrNull($row['handed_over_at']), (int) $row['run_seen_look'], $blocker, $bootFailure, $heldBy, $waitsForMain);
    }

    private function instantOrNull(mixed $stored): ?DateTimeImmutable
    {
        $instant = $this->connection()->convertToPHPValue($stored, self::UTC_INSTANT);
        assert(null === $instant || $instant instanceof DateTimeImmutable);

        return $instant;
    }
}
