<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

final readonly class ComposerInstall
{
    public function __construct(
        public InstallEnd $end,
        public string $errorOutput,
    ) {
    }
}
