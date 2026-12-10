<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

// Whether an earlier step can have printed in the failed step's start second, because then only the second's last echo can be the step's own.
enum StartSecond: string
{
    case Own = 'own';
    case Shared = 'shared';
}
