<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Platform\Contract\RefusedCommit;
use Intakt\Core\Platform\Contract\SqliteWriteLock;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use NoDiscard;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use Throwable;

// Every decision about a reviewer is made on its locked row, because the same message can reach two workers: once more after a restart, or again while the first worker is still reviewing.
final readonly class ReviewerLeases
{
    private const string WORKER_STOPPED = 'the worker stopped twice before the reviewer had a verdict';
    private const string SESSION_LOST = 'the agent session was gone on resume after the reviewer had already started over';
    public const string MESSAGE_FAILED = 'the review message failed for good';
    private const string CEILING_PASSED = 'the reviewer had no result within the review ceiling';
    private const int STORE_ATTEMPTS = 3;

    public function __construct(
        private EntityManagerInterface $entities,
        private ReviewerMoves $moves,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws ReviewerNotFound
     * @throws ReviewerStillHeld
     */
    public function take(string $reviewerId, ?string $deliveryId = null): RoundReviewer
    {
        $row = Uuid::fromString($reviewerId);

        $take = function () use ($row, $deliveryId): RoundReviewer {
            $reviewer = $this->lockedRow($row);
            // Read after the lock, because the wait for another writer can outlast a hold.
            $this->decide($reviewer, $this->clock->now());
            // Running after the decision means this delivery holds the attempt now, so the hold is tied to it under the same row lock.
            $reviewer->recordHolder($deliveryId);

            // Loaded here, because a resume writes no ledger row that would load the round, and the reads after this one clear the entity manager, after which the unloaded round can no longer load.
            $this->entities->initializeObject($reviewer->round());

            return $reviewer;
        };

        // A finished reviewer is only read, so its delivery never waits for another worker's write; only SQLite needs the answer, since other engines take no lock first.
        return $this->inOneTransaction($this->onSqlite() && $this->isFinished($row) ? $take : $this->afterTheWriteLock($take), $row);
    }

    // Says whether the stored verdict answered a stop request, because the stop may be shown only once this transaction has committed; a failed or blocked end answers none. A lock goes back to the queue at once rather than through the local retries, because another writer's lock can outlast them and the outcome is kept on the message.
    /**
     * @throws VerdictStoreLocked
     */
    #[NoDiscard]
    public function recordVerdict(RoundReviewer $reviewer, PendingVerdict $pending): bool
    {
        return $this->recordPending($reviewer, $pending);
    }

    // Stored like a verdict, because the reviewer finished too and a retry of its message would review, and pay, again.
    /**
     * @throws VerdictStoreLocked
     */
    public function recordFailure(RoundReviewer $reviewer, string $failure, ?string $cause = null): void
    {
        $this->recordEnd($reviewer, PendingReviewerEnd::failed($failure, $cause));
    }

    // Neither a failure nor a restart, because an outage is a wait and only a real failure may use up a limit.
    public function recordInterrupted(RoundReviewer $reviewer): void
    {
        $now = $this->clock->now();
        $interrupt = fn (RoundReviewer $stored) => $this->moves->interrupt($stored, $now);
        $this->record($reviewer, $interrupt, afterTheCeiling: $interrupt);
    }

    // Only an interrupted reviewer, whose resume the start gate refused: no worker holds it, and the resume poll sends one resume per interruption, so the refusal counts as a new one; true when it was interrupted, so the caller leaves the next delivery to that poll.
    public function recordInterruptedAgain(string $reviewerId): bool
    {
        $now = $this->clock->now();
        $row = Uuid::fromString($reviewerId);

        return $this->inOneTransaction(function () use ($row, $now): bool {
            $reviewer = $this->lockedRow($row);

            if (ReviewerState::Interrupted !== $reviewer->state()) {
                return false;
            }

            $this->moves->interruptAgain($reviewer, $now);

            return true;
        }, $row);
    }

    // Blocked with the reason, because no provider is left to review and a retry would only wait for one the owner named a way around, or because the head under review was replaced.
    /**
     * @throws VerdictStoreLocked
     */
    public function recordOutage(RoundReviewer $reviewer, string $reason): void
    {
        $this->recordEnd($reviewer, PendingReviewerEnd::blocked($reason));
    }

    // Decided on the locked row, so a finished reviewer keeps its verdict and one another worker runs inside its hold keeps running; true when the reviewer ended with its replaced head, now or on an earlier delivery.
    public function endWithReplacedHead(string $reviewerId): bool
    {
        $row = Uuid::fromString($reviewerId);

        return $this->inOneTransaction(function () use ($row): bool {
            $this->takeTheWriteLockFirstOnSqlite();
            $reviewer = $this->lockedRow($row);

            if ($reviewer->awaitsAWorkerAt($this->clock->now())) {
                $this->moves->block($reviewer, RoundReviewer::HEAD_REPLACED);
            }

            return $reviewer->endedWithReplacedHead();
        }, $row);
    }

    // Called for a message that will not be tried again, so the reviewer is neither left waiting in the queue nor running for a worker that is gone.
    public function recordBlocked(string $reviewerId, string $reason = self::MESSAGE_FAILED, ?PendingVerdict $answered = null): Uuid
    {
        return $this->blockWhen($reviewerId, $reason, static fn (RoundReviewer $stored): bool => PendingVerdict::leavesBlockable($stored, $answered));
    }

    // Apart from any other failed message, because its reviewer was handed back before the retries were counted, so another delivery may have started a new attempt by now.
    public function recordBriefStayedLocked(string $reviewerId, BriefStayedLocked $locked): Uuid
    {
        return $this->blockWhen($reviewerId, BriefStayedLocked::REASON, $locked->mayBlock(...));
    }

    // Stored while the agent runs, so a call that an outage ends still leaves the id its resume needs, with the account whose CLI holds it; only on this worker's own attempt, because a later attempt stores its own session. Retried like a result, because another reviewer's commit can make this worker's snapshot stale.
    public function recordAgentSession(RoundReviewer $reviewer, string $id, ?string $account): void
    {
        $this->retried(fn () => $this->inOneTransaction(function () use ($reviewer, $id, $account): void {
            $stored = $this->lockedRow($reviewer->id());

            if ($this->isStillHeldBy($reviewer, $stored)) {
                $stored->recordAgentSession($id, $account);
            }
        }, $reviewer->id()));
    }

    // Null when the attempt is no longer this worker's; after the write lock, because another reviewer of the round may store its answer right now and no model was asked yet. The round is loaded here for the same reason as in take().
    public function recordSubstituteNeeded(RoundReviewer $reviewer): ?RoundReviewer
    {
        return $this->onItsOwnAttempt($reviewer, function (RoundReviewer $stored): void {
            $stored->recordSubstituteNeeded();
            $this->entities->initializeObject($stored->round());
        });
    }

    // The one retry a stopped worker may use, because a session that is gone cannot be continued and the reviewer must start over; a second start over blocks it as a second stopped worker does. Returns the new attempt, or null when there is none for this worker.
    public function restartAfterLostSession(RoundReviewer $reviewer): ?RoundReviewer
    {
        // After the write lock, because the restart records the reviewer's start in the ledger within this transaction.
        return $this->retried(fn (): ?RoundReviewer => $this->inOneTransaction(function () use ($reviewer): ?RoundReviewer {
            $this->takeTheWriteLockFirstOnSqlite();
            $stored = $this->lockedRow($reviewer->id());
            $now = $this->clock->now();

            if (!$this->isStillHeldBy($reviewer, $stored)) {
                return null;
            }

            if ($stored->hasRestarted()) {
                $this->moves->block($stored, self::SESSION_LOST);

                return null;
            }

            // The same delivery runs the new attempt, so its hold moves along under this row lock and a recovery of that delivery still ends it.
            $holder = $stored->holdingDelivery();
            $this->moves->restart($stored, $now);
            $stored->recordHolder($holder);

            return $stored;
        }, $reviewer->id()));
    }

    // Not counted as a restart, because only a stopped worker may use the one retry. After the write lock, because a locked brief hands its reviewer back while another writer may still hold the database, and a hand-back refused at once would leave the reviewer held for the rest of its hour.
    public function handBack(RoundReviewer $reviewer): void
    {
        $this->onItsOwnAttempt($reviewer, $this->moves->requeue(...));
    }

    // Null when the row is no longer this worker's own attempt, because whatever moved it since then stands.
    /**
     * @param Closure(RoundReviewer): void $change
     */
    private function onItsOwnAttempt(RoundReviewer $reviewer, Closure $change): ?RoundReviewer
    {
        return $this->inOneTransaction(function () use ($reviewer, $change): ?RoundReviewer {
            $this->takeTheWriteLockFirstOnSqlite();
            $stored = $this->lockedRow($reviewer->id());

            if (!$this->isStillHeldBy($reviewer, $stored)) {
                return null;
            }

            $change($stored);

            return $stored;
        }, $reviewer->id());
    }

    // Asked on the locked row, because another delivery can start a new attempt until then. After the write lock, because the lock that used up the retries may still be held, and a block refused at once would leave the round waiting for good.
    /**
     * @param Closure(RoundReviewer): bool $mayBlock
     */
    private function blockWhen(string $reviewerId, string $reason, Closure $mayBlock): Uuid
    {
        $row = Uuid::fromString($reviewerId);

        return $this->inOneTransaction(function () use ($row, $reason, $mayBlock): Uuid {
            $this->takeTheWriteLockFirstOnSqlite();
            $reviewer = $this->lockedRow($row);

            if ($mayBlock($reviewer)) {
                $this->moves->block($reviewer, $reason);
            }

            return $reviewer->round()->id();
        }, $row);
    }

    /**
     * @template T
     *
     * @param Closure(RoundReviewer): T        $move
     * @param (Closure(RoundReviewer): T)|null $afterTheCeiling
     *
     * @return T|null
     */
    private function record(RoundReviewer $reviewer, Closure $move, ?Closure $afterTheCeiling = null): mixed
    {
        return $this->retried(fn (): mixed => $this->recordOnce($reviewer, $move, $afterTheCeiling ?? $this->failAtTheCeiling(...)));
    }

    /**
     * @throws VerdictStoreLocked
     */
    private function recordEnd(RoundReviewer $reviewer, PendingReviewerEnd $end): void
    {
        $this->recordPending($reviewer, PendingVerdict::of($reviewer, $end));
    }

    /**
     * @throws VerdictStoreLocked
     */
    private function recordPending(RoundReviewer $reviewer, PendingVerdict $pending): bool
    {
        $move = fn (RoundReviewer $stored): bool => $this->moves->finish($stored, $pending->review);

        return true === $this->retried(fn (): mixed => VerdictStoreLocked::raisedBy($pending, fn (): mixed => $this->recordOnce($reviewer, $move, $this->failAtTheCeiling(...))));
    }

    // Failed rather than recorded, because a result after the ceiling lands on a reviewer a redelivery may already treat as stopped; an outage passes its own move instead, since it stays a wait.
    private function failAtTheCeiling(RoundReviewer $stored): null
    {
        $this->moves->fail($stored, self::CEILING_PASSED);

        return null;
    }

    /**
     * @template T
     *
     * @param Closure(RoundReviewer): T        $move
     * @param Closure(RoundReviewer): (T|null) $afterTheCeiling
     *
     * @return T|null
     */
    private function recordOnce(RoundReviewer $reviewer, Closure $move, Closure $afterTheCeiling): mixed
    {
        $now = $this->clock->now();

        return $this->inOneTransaction(function () use ($reviewer, $move, $afterTheCeiling, $now): mixed {
            $stored = $this->lockedRow($reviewer->id());

            // Left alone unless it is this worker's own attempt, because anything else was decided while the vendor call ran and stands.
            if (!$this->isStillHeldBy($reviewer, $stored)) {
                return null;
            }

            return $stored->isHeldAt($now) ? $move($stored) : $afterTheCeiling($stored);
        }, $reviewer->id());
    }

    // The attempt too, because after the hold another worker may have started the reviewer again, and the row is then running for that worker.
    private function isStillHeldBy(RoundReviewer $taken, RoundReviewer $stored): bool
    {
        return ReviewerState::Running === $stored->state() && $stored->isSameAttemptAs($taken);
    }

    /**
     * @template T
     *
     * @param Closure(): T $once
     *
     * @return T
     */
    private function retried(Closure $once): mixed
    {
        $attempts = 0;

        while (true) {
            try {
                return $once();
            } catch (ReviewEventNotRecorded|RetryableException $refused) {
                // A new transaction, because the result is already in hand and only a fresh snapshot can write after another reviewer committed.
                if (++$attempts < self::STORE_ATTEMPTS && $this->entities->isOpen()) {
                    continue;
                }

                // Left running rather than handed back, because a retry of a queued reviewer would call the vendor, and pay, again.
                throw ResultNotStored::after($attempts, $refused);
            }
        }
    }

    // Loaded fresh under the lock, because another worker may have changed the row since this worker loaded it; cleared first, since refreshing a loaded row would set its readonly columns again.
    private function lockedRow(Uuid $reviewerId): RoundReviewer
    {
        $this->entities->clear();
        $reviewer = $this->entities->find(RoundReviewer::class, $reviewerId, LockMode::PESSIMISTIC_WRITE);

        return $reviewer ?? throw ReviewerNotFound::for($reviewerId->toRfc4122());
    }

    private function decide(RoundReviewer $reviewer, DateTimeImmutable $now): void
    {
        if ($reviewer->isFinished()) {
            return;
        }

        if (ReviewerState::Queued === $reviewer->state()) {
            $this->moves->start($reviewer, $now);

            return;
        }

        if (ReviewerState::Interrupted === $reviewer->state()) {
            $this->moves->resume($reviewer, $now);

            return;
        }

        $heldUntil = $reviewer->heldUntil();

        // Inside the hold the first worker is still reviewing, so the message comes back when the hold ends; after it, the worker counts as stopped.
        if ($heldUntil instanceof DateTimeImmutable && $reviewer->isHeldAt($now)) {
            throw ReviewerStillHeld::until($heldUntil, $now);
        }

        // The worker counts as stopped, so its reviewer is started once more, because one stop may be a deploy; a second stop blocks it.
        $reviewer->hasRestarted() ? $this->moves->block($reviewer, self::WORKER_STOPPED) : $this->moves->restart($reviewer, $now);
    }

    private function onSqlite(): bool
    {
        return $this->entities->getConnection()->getDatabasePlatform() instanceof SQLitePlatform;
    }

    // Read outside the transaction, so the answer only chooses whether the start waits for the write lock; the decision itself is made again on the locked row.
    private function isFinished(Uuid $reviewerId): bool
    {
        $this->entities->clear();

        return true === $this->entities->find(RoundReviewer::class, $reviewerId)?->isFinished();
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return Closure(): T
     */
    private function afterTheWriteLock(Closure $work): Closure
    {
        return function () use ($work): mixed {
            $this->takeTheWriteLockFirstOnSqlite();

            return $work();
        };
    }

    private function takeTheWriteLockFirstOnSqlite(): void
    {
        SqliteWriteLock::takeFirst($this->entities->getConnection(), 'round_reviewer', 'interruptions');
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    private function inOneTransaction(Closure $work, Uuid $row): mixed
    {
        // The connection's transaction rather than wrapInTransaction, because that closes the entity manager when the ledger refuses an event, and the hand-back and the next message still need it.
        $connection = $this->entities->getConnection();
        $outer = $connection->getTransactionNestingLevel();

        try {
            return $connection->transactional(function () use ($work, $row): mixed {
                $result = $work();
                $this->claimForWriting($row);
                $this->entities->flush();

                return $result;
            });
            // Boundary: clears the entity manager and rethrows because rolled-back entities and their database ids would collide with the next transaction.
        } catch (Throwable $failure) {
            $this->entities->clear();
            RefusedCommit::rollBackWhatItLeftOpen($connection, $outer);

            throw $failure;
        }
    }

    // An empty write right before the flush on SQLite, which ignores the row lock: a snapshot another worker made stale is refused here, while the entity manager is still open and the record can start over, and not at the flush, which would close it. Only with a change to flush, so reading a finished reviewer never meets that refusal.
    private function claimForWriting(Uuid $reviewerId): void
    {
        $connection = $this->entities->getConnection();

        if ($connection->getDatabasePlatform() instanceof SQLitePlatform && $this->hasAChangeToFlush()) {
            $connection->executeStatement('UPDATE round_reviewer SET interruptions = interruptions WHERE id = ?', [$reviewerId], [UuidType::NAME]);
        }
    }

    private function hasAChangeToFlush(): bool
    {
        $changes = $this->entities->getUnitOfWork();
        $changes->computeChangeSets();

        return [] !== $changes->getScheduledEntityUpdates();
    }
}
