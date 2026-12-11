<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Redacted by the forge before it leaves it, but still text a job printed, so a prompt takes it only fenced as untrusted (docs/design/05-architecture/14-threat-model.md#ci-log-excerpts).
final readonly class CiExcerpt
{
    public function __construct(
        public string $step,
        public string $text,
    ) {
    }
}
