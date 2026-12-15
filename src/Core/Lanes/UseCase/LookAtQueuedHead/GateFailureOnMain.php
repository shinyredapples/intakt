<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;

// Carries which route found the failure, because the mark's log line must say what the decision stood on.
final readonly class GateFailureOnMain
{
    public function __construct(
        public DateTimeImmutable $failedAt,
        public string $seenIn,
    ) {
    }
}
