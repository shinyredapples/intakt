<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

// The workflow revision a run of the reworked pull request ran, so the scan clears exactly what ran: a push runs the head's own workflows, a pull request run the head merged into the base commit it names.
final readonly class RunRevision
{
    private function __construct(
        public ?string $base,
    ) {
    }

    public static function pushed(): self
    {
        return new self(null);
    }

    public static function mergedInto(string $base): self
    {
        return new self($base);
    }
}
