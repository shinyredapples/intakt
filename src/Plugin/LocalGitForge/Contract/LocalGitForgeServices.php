<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Contract;

// The container parameter names of this module, so config and code never spell one twice.
final readonly class LocalGitForgeServices
{
    public const string KEPT_SNAPSHOTS_DIRECTORY = 'intakt.local_git_forge.kept_snapshots_directory';
}
