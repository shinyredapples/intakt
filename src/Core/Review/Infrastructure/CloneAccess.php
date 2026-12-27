<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Closure;
use Symfony\Component\Filesystem\Exception\IOException;

// Whether a catch-up's clone may still be read, held by the running worker as a file lock beside the clone: the kernel ends it with the worker, so neither a killed run nor a clone that could not be removed stays readable by a credential that never expires.
final readonly class CloneAccess
{
    private const string LOCK = '.lock';

    /**
     * @template T
     *
     * @param Closure(): T $run
     *
     * @return T
     *
     * @throws IOException
     */
    public function whileGranted(string $clone, Closure $run): mixed
    {
        $lock = $this->grantedOn($clone.self::LOCK);

        try {
            return $run();
        } finally {
            // Closed first, because that alone ends the access when the file cannot be removed.
            fclose($lock);
            @unlink($clone.self::LOCK);
        }
    }

    // Asked with a shared lock, because two tool calls that ask at once must not take each other for the run. Any other failure of the lock refuses, because only the run's own hold proves that it lives.
    public function isGranted(string $clone): bool
    {
        $lock = @fopen($clone.self::LOCK, 're');

        if (false === $lock) {
            return false;
        }

        $heldElsewhere = 0;
        $free = flock($lock, LOCK_SH | LOCK_NB, $heldElsewhere);
        fclose($lock);

        return !$free && 1 === $heldElsewhere;
    }

    // Close-on-exec (mode e) and not Symfony Lock's store, because a reviewer CLI the worker started would inherit that lock and keep the access of a killed worker alive.
    /**
     * @return resource
     *
     * @throws IOException
     */
    private function grantedOn(string $file): mixed
    {
        $lock = @fopen($file, 'ce');

        if (false === $lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new IOException('The access to a catch-up review\'s checkout could not be granted.', path: $file);
        }

        return $lock;
    }
}
