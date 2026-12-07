<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\BootHead;

// The exit codes of docker/job/boot.sh, the container's first process, whose exit code no process of the commit can set, unlike the output directory it can write.
enum BootStep: int
{
    case NotPrepared = 80;
    case InstallTimedOut = 81;
    case InstallCouldNotRun = 82;
    case InstallFailed = 83;
    case BinNotPlain = 84;
    case BootTimedOut = 85;
    case HarnessExitedZero = 86;
    case HarnessExitedNonZero = 87;
    case OutputNotCleared = 88;
}
