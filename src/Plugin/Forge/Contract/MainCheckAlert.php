<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// The text of the issue that reports a slow check on main or on a pull request, written by the watcher, so the forge only finds and writes the one issue.
final readonly class MainCheckAlert
{
    public function __construct(
        public string $title,
        public string $body,
    ) {
    }
}
