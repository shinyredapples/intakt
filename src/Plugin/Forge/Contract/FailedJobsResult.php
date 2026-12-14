<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// The excerpt is optional, because the count alone goes back whenever the forge cannot prove that the workflows behind the log stay inside the envelope.
final readonly class FailedJobsResult
{
    public function __construct(
        public int $count,
        public ?RedactedCiExcerpt $excerpt,
    ) {
    }
}
