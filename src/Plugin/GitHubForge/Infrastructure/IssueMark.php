<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

// The label is for people who filter the issues and the marker names the one issue, because GitHub can file an issue without its label.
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

    public function by(string $author): OwnMark
    {
        return new OwnMark($author, $this->marker);
    }
}
