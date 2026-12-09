<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

enum InstallEnd: string
{
    case Installed = 'installed';
    case TimedOut = 'timed_out';
    case CouldNotRun = 'could_not_run';
    case Failed = 'failed';
}
