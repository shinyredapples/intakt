<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

// The label narrows the search and the marker names the one issue, because a person can add the same label to an issue of their own.
final readonly class IssueMark
{
    public function __construct(
        public string $label,
        public string $marker,
    ) {
    }

    public function under(string $body): string
    {
        return $body."\n\n".$this->marker;
    }
}
