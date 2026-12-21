<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use DateTimeImmutable;

// The heads the newest listing holds whose CI the watcher read green, so a reader can tell a green head from one admitted while its CI was still pending.
interface GreenHeads
{
    /**
     * @return list<GreenHead> those first read green at or before the moment, by project and change
     */
    public function since(DateTimeImmutable $moment): array;
}
