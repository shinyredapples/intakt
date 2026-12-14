<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Still untrusted after redaction, because a job prints what the head's code wants, so a prompt takes it only fenced.
final readonly class RedactedCiExcerpt
{
    public function __construct(
        public string $step,
        public string $lines,
    ) {
    }
}
