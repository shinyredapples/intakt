<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

// No failure means a container saw the marker Intakt wrote into the folder; otherwise it holds the engine's error or `marker not found`.
final readonly class JobMountProbeResult
{
    public function __construct(
        public string $folder,
        public ?string $failure,
    ) {
    }
}
