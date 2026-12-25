<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use DateTimeImmutable;

final readonly class HandedBackBoot
{
    public function __construct(
        // Holds text the head's own code can word (an install log, a server log), so whoever shows it treats it as untrusted.
        public string $reason,
        public DateTimeImmutable $at,
    ) {
    }
}
