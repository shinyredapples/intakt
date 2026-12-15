<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Contract\ReviewAdmissionUnknown;
use Intakt\Core\Budget\Contract\SharedHold;
use JsonException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

// The mark names the deploy's own drain by a token it draws when it places that drain, and every other change of the drain rewrites or removes the mark under the round-start lock, so after the deploy ends only the deploy's own drain, still in effect, holds rounds back; while the deploy owns its lock, a closed mark holds them back whatever happens to the drain.
final readonly class DeployReviewAdmissionMark implements DeployReviewAdmission
{
    private const string FILE = 'review-admission-closed';

    public function __construct(
        private string $directory,
        private OwnerHolds $holds,
        private DeployOwnership $deploys,
        private LockFactory $locks,
    ) {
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
        } catch (DeployMarkUnusable|DeployLockUnreadable $fault) {
            throw ReviewAdmissionUnknown::because($fault);
        }
    }

    // The deploy's drain and the mark that names it land in one hold of the round-start lock, so a mark an earlier deploy left is replaced in the same step and no owner change can come between the two.
    /**
     * @throws DeployMarkUnusable
     */
    public function placeTheDeploysDrain(DateTimeImmutable $until): string
    {
        $drain = bin2hex(random_bytes(16));

        $this->underTheRoundStartLock(function () use ($until, $drain): void {
            $this->holds->place(SharedHold::Drain, $until);
            $this->write(new DeployMark($drain, false));
        });

        return $drain;
    }

    // The drain lands before the mark is rewritten, so a placement that fails leaves the deploy's drain and its mark as they were; a closed mark stays closed, as the deploy that wrote it may still run.
    /**
     * @throws DeployMarkUnusable
     */
    public function placeAnOwnersDrain(DateTimeImmutable $until): void
    {
        $this->underTheRoundStartLock(function () use ($until): void {
            $this->holds->place(SharedHold::Drain, $until);
            $mark = $this->read();

            if ($mark instanceof DeployMark) {
                $this->write(new DeployMark(null, $mark->closed));
            }
        });
    }

    // Called while the deploy lock is held, so no deploy runs; the mark goes only after the lift, so a lift that fails keeps admission closed.
    /**
     * @throws DeployMarkUnusable
     */
    public function liftTheDrain(): bool
    {
        return $this->underTheRoundStartLock(function (): bool {
            $lifted = $this->holds->lift(SharedHold::Drain);
            $this->remove();

            return $lifted;
        });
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

    private function read(): ?DeployMark
    {
        $this->assertSearchable();

        if (!file_exists($this->file()) && !is_link($this->file())) {
            return null;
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

    // A folder this user may not search answers every mark as absent, so it is reported instead of read as open admission.
    private function assertSearchable(): void
    {
        if (is_dir($this->directory) && !is_executable($this->directory)) {
            throw DeployMarkUnusable::unreadable($this->file(), 'its folder cannot be searched by this user');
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

        if (!is_array($mark) || !array_key_exists('drain', $mark) || !(is_string($mark['drain']) || null === $mark['drain']) || !is_bool($mark['closed'] ?? null)) {
            throw DeployMarkUnusable::unreadable($this->file(), 'it is not a mark Intakt wrote');
        }

        return new DeployMark($mark['drain'], $mark['closed']);
    }

    // Removes only a file or a link at the mark's path, never a folder and what it holds, so a mark path the owner put something else at is reported instead of cleared.
    private function remove(): void
    {
        $this->assertSearchable();

        if (!file_exists($this->file()) && !is_link($this->file())) {
            return;
        }

        if (!is_file($this->file()) && !is_link($this->file())) {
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
