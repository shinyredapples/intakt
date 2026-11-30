<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

// A process's parent, start time and state letter (T when stopped) taken from one read of its /proc entry, so all three belong to the same process even when its PID is reused right after.
final readonly class ProcessEntry
{
    public function __construct(
        public int $parent,
        public int $start,
        public string $state = '',
    ) {
    }
}
