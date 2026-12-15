<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Contract\SharedHold;
use Symfony\Component\Filesystem\Filesystem;

// The mark names the exact owner drain the deploy found idle under, so lifting that drain or its lapse reopens review admission, and a later manual drain (a new placement) keeps admitting rounds although an old mark is still on disk.
final readonly class DeployReviewAdmissionMark implements DeployReviewAdmission
{
    private const string FILE = 'review-admission-closed';

    public function __construct(
        private string $directory,
        private OwnerHolds $holds,
    ) {
    }

    public function closedByADeploy(): bool
    {
        $mark = $this->read();

        return null !== $mark && $mark === $this->holds->placementOf(SharedHold::Drain);
    }

    // Called with the round-start lock held, so a round start that comes after it reads the mark.
    public function close(): void
    {
        $drain = $this->holds->placementOf(SharedHold::Drain) ?? throw DeployMarkUnusable::withoutADrain($this->file());

        new Filesystem()->dumpFile($this->file(), $drain);
    }

    private function read(): ?string
    {
        if (!file_exists($this->file())) {
            return null;
        }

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

    private function file(): string
    {
        return $this->directory.'/'.self::FILE;
    }
}
