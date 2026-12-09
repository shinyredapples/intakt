<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

// The deploy lock a process holds; the kernel releases it too when the process ends, so a killed holder needs no release.
final readonly class DeployLock
{
    /**
     * @param resource $handle
     */
    public function __construct(
        private mixed $handle,
    ) {
    }

    public function release(): void
    {
        if (!is_resource($this->handle)) {
            return;
        }

        flock($this->handle, LOCK_UN);
        fclose($this->handle);
    }
}
