<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Infrastructure;

use Symfony\Component\Lock\SharedLockInterface;

// Holds the entry's shared pin, so no save removes the folder while a check mounts it; the commit and the age tell the reader of the check's log how far behind main the cache is.
final readonly class GatesCacheLease
{
    public function __construct(
        public string $folder,
        public string $commit,
        public int $ageInMinutes,
        private SharedLockInterface $pin,
    ) {
    }

    public function release(): void
    {
        $this->pin->release();
    }
}
