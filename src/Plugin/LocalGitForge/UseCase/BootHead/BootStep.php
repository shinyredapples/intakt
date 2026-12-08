<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\BootHead;

// Exit codes of docker/job/boot.sh, because no process of the commit can set the exit code of the container's first process, while it can write the output directory.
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
    case StartCheckFailed = 89;
}
