<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

// A step of a probe run before it starts: its command, the snapshot it starts in, its whole environment and its limit, so CommitSnapshots::finished() runs it with a reader that holds one chunk of its output at a time.
final readonly class SandboxStep
{
    /**
     * @param list<string>          $command
     * @param array<string, string> $environment
     */
    public function __construct(
        public array $command,
        public string $directory,
        public array $environment,
        public int $seconds,
    ) {
    }
}
