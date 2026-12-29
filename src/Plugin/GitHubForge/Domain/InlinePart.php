<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

final readonly class InlinePart
{
    public function __construct(
        public InlinePartKind $kind,
        public string $text,
        public int $start,
    ) {
    }

    public function end(): int
    {
        return $this->start + strlen($this->text);
    }
}
