<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

enum InstallEnd
{
    case Installed;
    case TimedOut;
    case CouldNotRun;
    case Failed;
}
