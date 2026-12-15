<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

// A null failure stands for success, so a caller tests one field to tell a visible folder from every kind of failure.
final readonly class JobMountProbeResult
{
    public function __construct(
        public string $folder,
        public ?string $failure,
    ) {
    }
}
