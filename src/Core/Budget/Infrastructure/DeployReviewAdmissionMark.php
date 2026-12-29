<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception;
use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Contract\ReviewAdmissionClosed;
use Intakt\Core\Budget\Contract\ReviewAdmissionUnknown;
use Intakt\Core\Budget\Contract\SharedHold;
use JsonException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

// The mark names the deploy's own drain by a token it draws when it places that drain, and every other change of the drain rewrites or removes the mark under the round-start lock, so after the deploy ends only the deploy's own drain, still in effect, holds rounds back; while the deploy owns its lock, a closed mark holds them back whatever happens to the drain.
final class DeployReviewAdmissionMark implements DeployReviewAdmission, ResetInterface
{
    private const string FILE = 'review-admission-closed';

    // The depth of this process's starts inside one hold of the round-start lock, because starts nest (the dashboard's press, the escalation's re-review and the watcher's slot count each dispatch the local review that opens the round), and a second try of the lock from the same process would find it busy.
    private int $heldHere = 0;

    public function __construct(
        private readonly string $directory,
        private readonly OwnerHolds $holds,
        private readonly DeployOwnership $deploys,
        private readonly LockFactory $locks,
    ) {
    }

    public function reset(): void
    {
        $this->heldHere = 0;
    }

    // Read under the round-start lock, so the stale mark it removes is never one a deploy or a drain change writes at the same moment.
    public function closedByADeploy(): bool
    {
        try {
            $mark = $this->read();

            if (!$mark instanceof DeployMark || !$mark->closed) {
                return false;
            }

            if ($this->deploys->isTaken() || (null !== $mark->drain && $this->holds->inEffect(SharedHold::Drain))) {
                return true;
            }

            $this->remove();

            return false;
        } catch (DeployMarkUnusable|DeployLockUnreadable|Exception $fault) {
            throw ReviewAdmissionUnknown::because($fault);
        }
    }

    // A nested start reads no mark again, because the outer start read it under the hold and nothing changes it until that hold ends.
    public function startWhileOpen(Closure $start): mixed
    {
        if ($this->heldHere > 0) {
            return $this->startUnderAHeldRoundStartLock($start);
        }

        $lock = $this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK);

        if (!$lock->acquire(false)) {
            throw ReviewAdmissionClosed::whileAnotherStartCounts();
        }

        try {
            $this->refuseWhileClosed();

            return $this->startUnderAHeldRoundStartLock($start);
        } finally {
            $lock->release();
        }
    }

    public function startUnderAHeldRoundStartLock(Closure $start): mixed
    {
        ++$this->heldHere;

        try {
            return $start();
        } finally {
            --$this->heldHere;
        }
    }

    // The look at the earlier mark, the deploy's drain and the mark that names it share one hold of the round-start lock, so no owner change can come between them.
    /**
     * @throws DeployInProgress
     * @throws DeployMarkUnusable
     */
    public function placeTheDeploysDrain(DateTimeImmutable $until): string
    {
        $drain = bin2hex(random_bytes(16));

        $this->underTheRoundStartLock(function () use ($until, $drain): void {
            $earlier = $this->read();

            if ($this->mayStillRunItsCommand($earlier)) {
                throw DeployInProgress::ofAnEarlierDeploysCommand();
            }

            $this->placeWithTheMark($until, $earlier, new DeployMark($drain, false));
        });

        return $drain;
    }

    // A closed mark stays closed, as the deploy that wrote it may still run; only its token goes, because the drain is the owner's from now on.
    /**
     * @throws DeployMarkUnusable
     */
    public function placeAnOwnersDrain(DateTimeImmutable $until): void
    {
        $this->underTheRoundStartLock(function () use ($until): void {
            $mark = $this->read();
            $this->placeWithTheMark($until, $mark, $mark instanceof DeployMark ? new DeployMark(null, $mark->closed) : null);
        });
    }

    // Called while the deploy lock is held, so no deploy runs; the mark is read first, so whatever else stands at its path is reported and kept with the drain still in effect, and it goes only after the lift, so a lift that fails keeps admission closed.
    /**
     * @throws DeployMarkUnusable
     */
    public function liftTheDrain(): bool
    {
        return $this->underTheRoundStartLock(function (): bool {
            $this->read();

            return $this->liftAndRemoveTheMark();
        });
    }

    // Compared under the lock every change of the drain takes, so a deploy lifts only the drain it placed; false also when that drain had already ended, because builds may then have started during the deploy.
    /**
     * @throws DeployMarkUnusable
     */
    public function liftTheDeploysDrain(string $deploysDrain): bool
    {
        return $this->underTheRoundStartLock(fn (): bool => $deploysDrain === $this->read()?->drain && $this->liftAndRemoveTheMark());
    }

    // Called with the round-start lock held, so a round start that comes after it reads the mark; a drain the owner changed during the wait no longer carries the deploy's token, so the mark then holds rounds back only while the deploy runs.
    /**
     * @throws DeployMarkUnusable
     */
    public function close(string $deploysDrain): void
    {
        $this->write(new DeployMark($deploysDrain === $this->read()?->drain ? $deploysDrain : null, true));
    }

    // Keeps the token, because the deploy whose stop or deadline came after its mark still owns its drain, and only its own lift or an owner's change may end that.
    /**
     * @throws DeployMarkUnusable
     */
    public function reopen(): void
    {
        $mark = $this->read();

        if ($mark instanceof DeployMark) {
            $this->write(new DeployMark($mark->drain, false));
        }
    }

    // A mark that cannot be read closes admission, because a round start must not guess whether a deploy holds rounds back.
    private function refuseWhileClosed(): void
    {
        try {
            $closed = $this->closedByADeploy();
        } catch (ReviewAdmissionUnknown $unknown) {
            throw ReviewAdmissionClosed::unknown($unknown);
        }

        if ($closed) {
            throw ReviewAdmissionClosed::byADeploy();
        }
    }

    private function liftAndRemoveTheMark(): bool
    {
        $lifted = $this->holds->lift(SharedHold::Drain);
        $this->remove();

        return $lifted;
    }

    // Asked by a deploy that owns the deploy lock, so the mark's deploy has ended: a closed mark whose drain still holds means that it ended after its command could start and without its own lift. An open mark is no such sign, because the command starts only after the mark closes.
    private function mayStillRunItsCommand(?DeployMark $earlier): bool
    {
        return $earlier instanceof DeployMark && $earlier->closed && null !== $earlier->drain && $this->holds->inEffect(SharedHold::Drain);
    }

    // An earlier mark is written again unchanged before the drain moves, so a mark that cannot be written refuses the change while nothing has moved yet, and its new state lands only after the drain: a process that stops between the two leaves the earlier mark, which holds rounds back while a drain is in effect instead of letting them through. With no earlier mark, the new one is written first, as it is never closed, and removed again when the placement fails.
    /**
     * @throws DeployMarkUnusable
     */
    private function placeWithTheMark(DateTimeImmutable $until, ?DeployMark $before, ?DeployMark $after): void
    {
        $first = $before ?? $after;

        if ($first instanceof DeployMark) {
            $this->write($first);
        }

        try {
            $this->holds->place(SharedHold::Drain, $until);
            // Boundary: removes the mark this change wrote first and rethrows, because whatever failed the placement must leave no mark that names a drain never placed.
        } catch (Throwable $failure) {
            if (!$before instanceof DeployMark && $after instanceof DeployMark) {
                $this->remove();
            }

            throw $failure;
        }

        if ($before instanceof DeployMark && $after instanceof DeployMark) {
            $this->write($after);
        }
    }

    private function read(): ?DeployMark
    {
        $this->assertSearchable();

        if (!file_exists($this->file()) && !is_link($this->file())) {
            return null;
        }

        // A link is refused, because writing the mark through it would replace the file it points to.
        if (is_link($this->file())) {
            throw DeployMarkUnusable::unreadable($this->file(), 'it is a symbolic link');
        }

        // Checked first, because reading a folder or a FIFO would answer an empty string or block instead of failing.
        if (!is_file($this->file())) {
            throw DeployMarkUnusable::unreadable($this->file(), 'it is not a regular file');
        }

        $raw = @file_get_contents($this->file());

        if (false === $raw) {
            throw DeployMarkUnusable::unreadable($this->file(), error_get_last()['message'] ?? 'unknown reason');
        }

        return $this->decode($raw);
    }

    // A folder this user may not search, the mark's own or one above it, answers every mark as absent, so it is reported instead of read as open admission; the nearest folder that exists decides, because a missing folder below a searchable one is a mark no deploy wrote.
    private function assertSearchable(): void
    {
        $folder = $this->directory;

        while (!is_dir($folder) && dirname($folder) !== $folder) {
            $folder = dirname($folder);
        }

        if (!is_executable($folder)) {
            throw DeployMarkUnusable::unreadable($this->file(), sprintf('the folder %s cannot be searched by this user', $folder));
        }
    }

    private function file(): string
    {
        return $this->directory.'/'.self::FILE;
    }

    // Anything else at the path is refused instead of read as some state, because a round start must not guess whether a deploy holds rounds back.
    private function decode(string $raw): DeployMark
    {
        try {
            $mark = json_decode($raw, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $mark = null;
        }

        if (!is_array($mark) || !array_key_exists('drain', $mark) || !is_string($mark['drain']) && null !== $mark['drain'] || !is_bool($mark['closed'] ?? null)) {
            throw DeployMarkUnusable::unreadable($this->file(), 'it is not a mark Intakt wrote');
        }

        return new DeployMark($mark['drain'], $mark['closed']);
    }

    // Called only after a read found a mark Intakt wrote or nothing; a folder or a link that came since is reported instead of cleared.
    private function remove(): void
    {
        $this->assertSearchable();

        if (!file_exists($this->file()) && !is_link($this->file())) {
            return;
        }

        if (is_link($this->file()) || !is_file($this->file())) {
            throw DeployMarkUnusable::unremovable($this->file(), 'it is not a regular file');
        }

        if (!@unlink($this->file())) {
            throw DeployMarkUnusable::unremovable($this->file(), error_get_last()['message'] ?? 'unknown reason');
        }
    }

    private function write(DeployMark $mark): void
    {
        try {
            new Filesystem()->dumpFile($this->file(), json_encode(['drain' => $mark->drain, 'closed' => $mark->closed], JSON_THROW_ON_ERROR));
        } catch (IOException $failure) {
            throw DeployMarkUnusable::unwritable($this->file(), $failure->getMessage());
        }
    }

    // Waited for, because an owner's command may wait the moment a round start or a deploy's final idle read holds the lock, and neither holds it long.
    /**
     * @template T
     *
     * @param Closure(): T $change
     *
     * @return T
     */
    private function underTheRoundStartLock(Closure $change): mixed
    {
        $lock = $this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK);
        $lock->acquire(true);

        try {
            return $change();
        } finally {
            $lock->release();
        }
    }
}
