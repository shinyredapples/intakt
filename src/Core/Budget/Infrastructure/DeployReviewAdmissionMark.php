<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Contract\SharedHold;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

// The mark names the exact owner drain the deploy found idle under, so after the deploy ends, lifting that drain or its lapse reopens review admission, and a later manual drain (a new placement) keeps admitting rounds; while the deploy still owns its lock, the mark holds admission closed whatever happens to the drain.
final readonly class DeployReviewAdmissionMark implements DeployReviewAdmission
{
    private const string FILE = 'review-admission-closed';

    public function __construct(
        private string $directory,
        private OwnerHolds $holds,
        private DeployOwnership $deploys,
    ) {
    }

    // Read under the round-start lock, so the stale mark it removes is never one a deploy writes at the same moment; the deploy lock is probed only for a mark that no longer names the drain, so the probe stays rare.
    public function closedByADeploy(): bool
    {
        if (!file_exists($this->file())) {
            return false;
        }

        $drain = $this->holds->placementOf(SharedHold::Drain);

        if (null !== $drain && $drain === $this->read()) {
            return true;
        }

        if ($this->deploys->isTaken()) {
            return true;
        }

        $this->reopen();

        return false;
    }

    // Called with the round-start lock held, so a round start that comes after it reads the mark.
    public function close(): void
    {
        $drain = $this->holds->placementOf(SharedHold::Drain) ?? throw DeployMarkUnusable::withoutADrain($this->file());

        new Filesystem()->dumpFile($this->file(), $drain);
    }

    // Removes whatever stands at the mark's path, also a folder or a FIFO, so lifting the drain recovers from an unusable mark too.
    /**
     * @throws DeployMarkUnusable
     */
    public function reopen(): void
    {
        try {
            new Filesystem()->remove($this->file());
        } catch (IOException $failure) {
            throw DeployMarkUnusable::unremovable($this->file(), $failure->getMessage());
        }
    }

    private function file(): string
    {
        return $this->directory.'/'.self::FILE;
    }

    private function read(): string
    {
        // Checked first, because reading a folder or a FIFO would answer an empty string or block instead of failing.
        if (!is_file($this->file())) {
            throw DeployMarkUnusable::unreadable($this->file(), 'it is not a regular file');
        }

        $mark = @file_get_contents($this->file());

        if (false === $mark) {
            throw DeployMarkUnusable::unreadable($this->file(), error_get_last()['message'] ?? 'unknown reason');
        }

        return $mark;
    }
}
