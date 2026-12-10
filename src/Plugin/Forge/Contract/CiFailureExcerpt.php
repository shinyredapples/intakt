<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Already redacted, but still what a job printed, so it reaches a prompt only fenced as untrusted.
final readonly class CiFailureExcerpt
{
    public function __construct(public string $text)
    {
    }
}
