<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

// The deploy lock a process holds; the kernel releases it too when the process ends, so a killed holder needs no release.
final class DeployLock
{
    /** @var resource|null */
    private $handle;

    /**
     * @param resource $handle
     */
    public function __construct($handle)
    {
        $this->handle = $handle;
    }

    public function release(): void
    {
        if (null === $this->handle) {
            return;
        }

        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }
}
