<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

// As the forge reports them, unchecked, so a reader proves each one against the mirror and an unproven one refuses there.
final readonly class CiRunRevisions
{
    public function __construct(
        public string $head,
        public string $base,
        public string $merge,
    ) {
    }
}
