<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Fingerprints only, because a tool call's input and its result hold what the session read and must never leave the job.
#[Exclude]
final readonly class ToolStep
{
    public function __construct(
        public string $call,
        public string $result,
        public bool $failed,
    ) {
    }

    public function sameAs(self $other): bool
    {
        return $this->call === $other->call && $this->result === $other->result && $this->failed === $other->failed;
    }
}
