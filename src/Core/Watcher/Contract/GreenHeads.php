<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use DateTimeImmutable;

// The heads the newest listing holds whose CI the watcher read green, so a reader can tell a green head from one admitted while its CI was still pending.
interface GreenHeads
{
    // Ordered by project and change, so the status lists a project's heads in the same order on every read.
    /**
     * @return list<GreenHead>
     */
    public function since(DateTimeImmutable $moment): array;
}
